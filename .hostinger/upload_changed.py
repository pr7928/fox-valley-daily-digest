#!/usr/bin/env python3
"""Upload changed site files to Hostinger over TUS.

Reads domain and username from .hostinger/site.json. Talks to the local
Hostinger MCP server for a short-lived upload URL. Never prints tokens,
auth keys, or full upload URLs. Exit 0 on success, 1 on failure.

After each TUS upload, verifies the public URL with a cache-busted HEAD/GET
and retries the upload on failure, then fails loudly if the file is still
unreachable. When HTML or CSS is uploaded, local image/font/css/js files
they reference that 404 on the live site are added to the upload list
automatically so a page is never deployed pointing at a missing asset.

  upload_changed.py <file> [file...]   upload and verify
  upload_changed.py --verify-refs      HEAD-check every local asset
                                       referenced by local HTML/CSS/JS
                                       and exit 1 if any 404
"""
from __future__ import annotations

import json
import os
import re
import ssl
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path
from urllib.parse import urljoin, urlparse, unquote

SITE_ROOT = Path(__file__).resolve().parent.parent
SITE_JSON = Path(__file__).resolve().parent / "site.json"
MCP_WAIT_SECONDS = 45
UPLOAD_ATTEMPTS = 3
VERIFY_TRIES = 3
VERIFY_SSL = ssl.create_default_context()
BROWSER_UA = (
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36"
)
AUTO_INCLUDE_PREFIXES = ("images/", "fonts/", "css/", "js/", "vendor/")
REF_ATTR = re.compile(
    r"""(?ix)
    (?:src|href|poster|data-src|data-href)\s*=\s*["']([^"']+)["']
    | srcset\s*=\s*["']([^"']+)["']
    | url\(\s*["']?([^"')]+)["']?\s*\)
    """
)


def log(msg: str) -> None:
    print(f"deploy.sh: {msg}", flush=True)


def fail(msg: str) -> None:
    print(f"deploy.sh: {msg}", file=sys.stderr, flush=True)
    raise SystemExit(1)


class UploadError(Exception):
    pass


def load_site() -> dict:
    if not SITE_JSON.is_file():
        fail(f"missing {SITE_JSON}")
    try:
        data = json.loads(SITE_JSON.read_text())
    except json.JSONDecodeError as e:
        fail(f"invalid site.json: {e}")
    if not data.get("domain") or not data.get("username"):
        fail("site.json must include domain and username")
    return data


def public_bases(site: dict) -> list[str]:
    bases = []
    for key in ("public_domain", "custom_domain", "domain"):
        host = (site.get(key) or "").strip().rstrip("/")
        if not host:
            continue
        if not host.startswith("http"):
            host = "https://" + host
        if host not in bases:
            bases.append(host)
    return bases or ["https://foxvalleydailydigest.com"]


def find_mcp_bin() -> Path:
    env = os.environ.get("HOSTINGER_MCP_BIN")
    if env:
        p = Path(env)
        if p.is_file():
            return p
    candidates = sorted(
        Path.home().glob(".npm/_npx/*/node_modules/.bin/hostinger-hosting-mcp")
    )
    if candidates:
        return candidates[-1]
    fail("could not find hostinger-hosting-mcp; set HOSTINGER_MCP_BIN")


def _iter_json_objects(buf: str):
    dec = json.JSONDecoder()
    i = 0
    n = len(buf)
    while i < n:
        while i < n and buf[i].isspace():
            i += 1
        if i >= n:
            break
        if buf.startswith("Content-Length:", i):
            nl = buf.find("\n", i)
            if nl == -1:
                break
            i = nl + 1
            continue
        try:
            obj, end = dec.raw_decode(buf, i)
        except json.JSONDecodeError:
            nl = buf.find("\n", i)
            i = n if nl == -1 else nl + 1
            continue
        yield obj
        i = end



def _mcp_list_tools(wait: int = 15) -> list[str]:
    """Ask the local Hostinger MCP server which tool names it exposes (tools/list)."""
    import subprocess
    init = [
        {"jsonrpc": "2.0", "id": 1, "method": "initialize",
         "params": {"protocolVersion": "2024-11-05", "capabilities": {},
                    "clientInfo": {"name": "fox-valley-deploy", "version": "1"}}},
        {"jsonrpc": "2.0", "method": "notifications/initialized"},
        {"jsonrpc": "2.0", "id": 3, "method": "tools/list"},
    ]
    payload = "".join(json.dumps(m) + "\n" for m in init)
    try:
        proc = subprocess.run([str(find_mcp_bin())], input=payload, capture_output=True, text=True, timeout=wait)
        out = proc.stdout or ""
    except subprocess.TimeoutExpired as exc:
        out = exc.stdout.decode() if isinstance(exc.stdout, bytes) else (exc.stdout or "")
    except OSError:
        return []
    for obj in _iter_json_objects(out):
        if obj.get("id") == 3:
            return [str(t.get("name")) for t in ((obj.get("result") or {}).get("tools") or []) if isinstance(t, dict)]
    return []


def mcp_tool_candidates(operation: str) -> list[str]:
    """Dec 9, 2026 (5:40 PM): the Hostinger connector went back to a single 'execute' tool after the 8.14.1
    execute-read/execute-write/execute-destructive split. Detect what the local server actually lists:
    prefer execute-write when it is listed, then the other tiered names, then plain 'execute'.
    If tools/list gives nothing, try execute-write then execute."""
    listed = _mcp_list_tools()
    order = ["execute-write", "execute-destructive", "execute-read", "execute"]
    if not listed:
        return ["execute-write", "execute"]
    cands = [t for t in order if t in listed]
    return cands or ["execute-write", "execute"]


def mcp_execute(operation: str, params: dict, wait: int = MCP_WAIT_SECONDS) -> dict:
    cands = mcp_tool_candidates(operation)
    for i, tool in enumerate(cands):
        try:
            return _mcp_execute_once(operation, params, tool, wait)
        except _ToolNotFound:
            if i == len(cands) - 1:
                fail(f"{operation} failed: none of the MCP tools {cands} exists on the Hostinger MCP server")
            print(f"deploy.sh: MCP tool {tool} not found; trying {cands[i + 1]}", file=sys.stderr)
    raise AssertionError("unreachable")


class _ToolNotFound(Exception):
    pass


def _mcp_execute_once(operation: str, params: dict, tool: str, wait: int) -> dict:
    import subprocess
    import threading

    bin_path = find_mcp_bin()
    messages = [
        {
            "jsonrpc": "2.0",
            "id": 1,
            "method": "initialize",
            "params": {
                "protocolVersion": "2024-11-05",
                "capabilities": {},
                "clientInfo": {"name": "fox-valley-deploy", "version": "1"},
            },
        },
        {"jsonrpc": "2.0", "method": "notifications/initialized"},
        {
            "jsonrpc": "2.0",
            "id": 2,
            "method": "tools/call",
            "params": {
                "name": tool,
                "arguments": {"operation": operation, "params": params},
            },
        },
    ]
    payload = "".join(json.dumps(m) + "\n" for m in messages)
    try:
        proc = subprocess.Popen(
            [str(bin_path)],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            text=True,
        )
    except OSError as e:
        fail(f"failed to start Hostinger MCP: {e}")

    def _keep_stdin_open():
        try:
            proc.stdin.write(payload)
            proc.stdin.flush()
            time.sleep(wait)
        except BrokenPipeError:
            return
        finally:
            try:
                proc.stdin.close()
            except Exception:
                pass

    feeder = threading.Thread(target=_keep_stdin_open, daemon=True)
    feeder.start()
    # Dec 10, 2026: Python 3.13's communicate() closes stdin at once when no input is given, which made the MCP
    # server exit before answering. Read stdout ourselves and keep stdin open until the reply (id 2) arrives.
    chunks = []
    def _reader():
        for line in proc.stdout:
            chunks.append(line)
            if '"id":2' in line.replace(' ', ''):
                break
    rt = threading.Thread(target=_reader, daemon=True)
    rt.start()
    rt.join(timeout=wait + 5)
    try:
        proc.kill()
    except Exception:
        pass
    try:
        proc.wait(timeout=5)
    except Exception:
        pass
    buf = "".join(chunks)
    result = None
    for obj in _iter_json_objects(buf):
        if obj.get("id") == 2:
            result = obj

    if result is None:
        fail(f"Hostinger MCP timed out calling {operation}")
    if result.get("error"):
        msg = result["error"].get("message") if isinstance(result["error"], dict) else "MCP error"
        if "tool not found" in str(msg).lower():
            raise _ToolNotFound(str(msg))
        fail(f"{operation} failed: {msg}")
    inner = (result.get("result") or {}).get("content") or []
    text = ""
    for part in inner:
        if isinstance(part, dict) and part.get("type") == "text":
            text += part.get("text") or ""
    is_error = bool((result.get("result") or {}).get("isError"))
    if is_error:
        fail(f"{operation} failed: {text[:300]}")
    if not text:
        fail(f"{operation} returned an empty response")
    try:
        return json.loads(text)
    except json.JSONDecodeError:
        fail(f"{operation} returned a non-JSON response")


def tus_upload(url: str, auth_key: str, rest_auth_key: str, dest: str, file_path: Path) -> None:
    size = file_path.stat().st_size
    target = f"{url.rstrip('/')}/{dest}?override=true"
    headers = {
        "X-Auth": auth_key,
        "X-Auth-Rest": rest_auth_key,
        "Tus-Resumable": "1.0.0",
    }

    post = urllib.request.Request(
        target,
        method="POST",
        data=b"",
        headers={**headers, "Upload-Length": str(size), "Upload-Offset": "0"},
    )
    try:
        with urllib.request.urlopen(post, timeout=60) as resp:
            if resp.status not in (200, 201):
                raise UploadError(f"TUS create for {dest} returned HTTP {resp.status}")
    except urllib.error.HTTPError as e:
        raise UploadError(f"TUS create for {dest} returned HTTP {e.code}") from e
    except urllib.error.URLError as e:
        raise UploadError(f"TUS create for {dest} failed: {e.reason}") from e

    data = file_path.read_bytes()
    patch = urllib.request.Request(
        target,
        method="PATCH",
        data=data,
        headers={
            **headers,
            "Content-Type": "application/offset+octet-stream",
            "Upload-Offset": "0",
        },
    )
    try:
        with urllib.request.urlopen(patch, timeout=180) as resp:
            offset = resp.headers.get("Upload-Offset")
            if resp.status not in (200, 204):
                raise UploadError(f"TUS upload for {dest} returned HTTP {resp.status}")
            if offset is not None and offset != str(size):
                raise UploadError(f"TUS upload for {dest} incomplete ({offset}/{size})")
    except urllib.error.HTTPError as e:
        raise UploadError(f"TUS upload for {dest} returned HTTP {e.code}") from e
    except urllib.error.URLError as e:
        raise UploadError(f"TUS upload for {dest} failed: {e.reason}") from e


def php_intentionally_404(path: Path) -> bool:
    try:
        head = path.read_text(encoding="utf-8", errors="replace")[:800]
    except OSError:
        return False
    return "http_response_code(404)" in head and "defined(" in head


def should_http_verify(rel: str, path: Path) -> bool:
    name = Path(rel).name
    if name.startswith("."):
        return False
    if rel.endswith(".php") and php_intentionally_404(path):
        return False
    return True


def http_status(url: str) -> int:
    headers = {
        "User-Agent": BROWSER_UA,
        "Accept": "*/*",
        "Cache-Control": "no-cache",
        "Pragma": "no-cache",
    }
    for method in ("HEAD", "GET"):
        req = urllib.request.Request(url, method=method, headers=headers)
        try:
            with urllib.request.urlopen(req, timeout=25, context=VERIFY_SSL) as resp:
                if method == "GET":
                    resp.read(256)
                return int(resp.status)
        except urllib.error.HTTPError as e:
            if method == "HEAD" and e.code in (405, 501):
                continue
            return int(e.code)
        except Exception:
            if method == "HEAD":
                continue
            return 0
    return 0


def verify_public(rel: str, site: dict) -> tuple[bool, str]:
    """Return (ok, detail). 200/206/3xx/403/405 count as the file existing."""
    nonce = time.time_ns()
    details = []
    for base in public_bases(site):
        url = f"{base.rstrip('/')}/{rel}?cb={nonce}"
        status = http_status(url)
        details.append(f"{urlparse(base).netloc}:{status}")
        if status in (200, 206, 301, 302, 303, 307, 308, 403, 405):
            return True, ", ".join(details)
    return False, ", ".join(details) or "no public domain"


def extract_local_refs(rel: str, text: str) -> list[str]:
    base = "https://local.invalid/" + (rel if rel.endswith("/") or "." not in Path(rel).name else str(Path(rel).parent) + "/")
    found: list[str] = []
    for m in REF_ATTR.finditer(text):
        raws = [g for g in m.groups() if g]
        parts: list[str] = []
        for raw in raws:
            raw = raw.strip()
            if not raw or raw.startswith(("data:", "javascript:", "mailto:", "tel:", "#")):
                continue
            if "," in raw and re.search(r"\s+\d+[wx]\b", raw):
                parts.extend(p.strip().split()[0] for p in raw.split(",") if p.strip())
            else:
                parts.append(raw.split()[0])
        for p in parts:
            if not p or p.startswith(("http://", "https://", "//", "data:")):
                continue
            if any(x in p for x in ("${", "window.location")):
                continue
            path = unquote(urlparse(urljoin(base, p)).path).lstrip("/")
            if path:
                found.append(path)
    return found


def add_missing_refs(files: list[tuple[str, Path]], site: dict) -> list[tuple[str, Path]]:
    """If HTML/CSS references a local static asset that 404s live, upload it too."""
    known = {rel for rel, _ in files}
    added: list[tuple[str, Path]] = []
    for rel, path in list(files):
        if path.suffix.lower() not in {".html", ".css"}:
            continue
        try:
            text = path.read_text(encoding="utf-8", errors="replace")
        except OSError:
            continue
        for ref in extract_local_refs(rel, text):
            if ref in known:
                continue
            if not ref.startswith(AUTO_INCLUDE_PREFIXES):
                continue
            ref_path = SITE_ROOT / ref
            if not ref_path.is_file():
                continue
            ok, _ = verify_public(ref, site)
            if ok:
                known.add(ref)
                continue
            log(f"also uploading missing referenced asset {ref} (needed by {rel})")
            added.append((ref, ref_path))
            known.add(ref)
    return files + added


def resolve_files(rels: list[str]) -> list[tuple[str, Path]]:
    files: list[tuple[str, Path]] = []
    seen: set[str] = set()
    for rel in rels:
        rel = rel[2:] if rel.startswith("./") else rel
        path = (SITE_ROOT / rel).resolve()
        try:
            path.relative_to(SITE_ROOT)
        except ValueError:
            fail(f"refusing to upload path outside the site: {rel}")
        if not path.is_file():
            fail(f"missing file {rel}")
        if rel in seen:
            continue
        seen.add(rel)
        files.append((rel, path))
    return files


def upload_files(files: list[tuple[str, Path]], site: dict) -> None:
    if not files:
        fail("no files to upload")
    domain = site["domain"]
    username = site["username"]
    creds = mcp_execute(
        "hosting_files_generate-upload-url",
        {"username": username, "domain": domain},
    )
    url = creds.get("url")
    auth_key = creds.get("auth_key")
    rest_auth_key = creds.get("rest_auth_key")
    creds = None
    if not url or not auth_key or not rest_auth_key:
        fail("upload URL response was missing fields")

    for rel, path in files:
        last_err = "unknown error"
        verified = False
        for attempt in range(1, UPLOAD_ATTEMPTS + 1):
            try:
                tus_upload(url, auth_key, rest_auth_key, rel, path)
            except UploadError as e:
                last_err = str(e)
                log(f"upload failed for {rel} (attempt {attempt}/{UPLOAD_ATTEMPTS}): {last_err}")
                time.sleep(1.5 * attempt)
                continue
            log(f"uploaded {rel} ({path.stat().st_size} bytes) to Hostinger")
            if not should_http_verify(rel, path):
                verified = True
                break
            ok = False
            detail = ""
            for probe in range(1, VERIFY_TRIES + 1):
                time.sleep(0.6 * probe)
                ok, detail = verify_public(rel, site)
                if ok:
                    break
                log(f"verify {rel} not yet public ({detail}, try {probe}/{VERIFY_TRIES})")
            if ok:
                log(f"verified {rel} ({detail})")
                verified = True
                break
            last_err = f"uploaded {rel} but it is not reachable on the live site ({detail})"
            log(f"{last_err}; retrying upload (attempt {attempt}/{UPLOAD_ATTEMPTS})")
        if not verified:
            fail(f"failed to upload and verify {rel} after {UPLOAD_ATTEMPTS} attempts: {last_err}")

    log(f"Hostinger deploy complete for {domain}")


def collect_html_css_js_refs() -> list[str]:
    refs: set[str] = set()
    for f in SITE_ROOT.rglob("*"):
        if not f.is_file() or f.suffix.lower() not in {".html", ".css", ".js"}:
            continue
        if any(p in {".git", ".hostinger", "screenshots"} for p in f.parts):
            continue
        rel = f.relative_to(SITE_ROOT).as_posix()
        try:
            text = f.read_text(encoding="utf-8", errors="replace")
        except OSError:
            continue
        for ref in extract_local_refs(rel, text):
            if (SITE_ROOT / ref).is_file():
                refs.add(ref)
    return sorted(refs)


def verify_refs_mode(site: dict) -> None:
    refs = collect_html_css_js_refs()
    log(f"verifying {len(refs)} local assets referenced by HTML/CSS/JS")
    missing: list[str] = []
    for i, rel in enumerate(refs, 1):
        ok, detail = verify_public(rel, site)
        if not ok:
            missing.append(f"{rel} ({detail})")
        if i % 50 == 0:
            log(f"checked {i}/{len(refs)}")
        time.sleep(0.04)
    if missing:
        for line in missing:
            print(f"deploy.sh: MISSING {line}", file=sys.stderr, flush=True)
        fail(f"{len(missing)} referenced file(s) are not reachable on the live site")
    log(f"all {len(refs)} referenced assets are reachable")


def main(argv: list[str]) -> None:
    if len(argv) < 2:
        fail("usage: upload_changed.py <file> [file...] | --verify-refs")
    site = load_site()
    if argv[1] == "--verify-refs":
        verify_refs_mode(site)
        return
    files = resolve_files(argv[1:])
    files = add_missing_refs(files, site)
    upload_files(files, site)


if __name__ == "__main__":
    main(sys.argv)
