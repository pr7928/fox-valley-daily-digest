#!/usr/bin/env python3
"""Upload changed site files to Hostinger over TUS.

Reads domain and username from .hostinger/site.json. Talks to the local
Hostinger MCP server for a short-lived upload URL. Never prints tokens,
auth keys, or full upload URLs. Exit 0 on success, 1 on failure.
"""
from __future__ import annotations

import json
import os
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

SITE_ROOT = Path(__file__).resolve().parent.parent
SITE_JSON = Path(__file__).resolve().parent / "site.json"
MCP_WAIT_SECONDS = 45


def log(msg: str) -> None:
    print(f"deploy.sh: {msg}", flush=True)


def fail(msg: str) -> None:
    print(f"deploy.sh: {msg}", file=sys.stderr, flush=True)
    raise SystemExit(1)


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


def find_mcp_bin() -> Path:
    env = os.environ.get("HOSTINGER_MCP_BIN")
    if env:
        p = Path(env)
        if p.is_file():
            return p
    # Prefer the current npx install, then any newer/other install.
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
        # Skip MCP Content-Length framing if present.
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


def mcp_execute(operation: str, params: dict, wait: int = MCP_WAIT_SECONDS) -> dict:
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
                "name": "execute",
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
            # The server reads requests while stdin stays open, same as hmcp.sh.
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
    try:
        stdout, _ = proc.communicate(timeout=wait + 5)
    except subprocess.TimeoutExpired:
        try:
            proc.kill()
        except Exception:
            pass
        stdout, _ = proc.communicate()
    buf = stdout or ""
    result = None
    for obj in _iter_json_objects(buf):
        if obj.get("id") == 2:
            result = obj

    if result is None:
        fail(f"Hostinger MCP timed out calling {operation}")
    if result.get("error"):
        # Do not dump raw error objects that might include headers.
        msg = result["error"].get("message") if isinstance(result["error"], dict) else "MCP error"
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
                fail(f"TUS create for {dest} returned HTTP {resp.status}")
    except urllib.error.HTTPError as e:
        fail(f"TUS create for {dest} returned HTTP {e.code}")
    except urllib.error.URLError as e:
        fail(f"TUS create for {dest} failed: {e.reason}")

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
                fail(f"TUS upload for {dest} returned HTTP {resp.status}")
            if offset is not None and offset != str(size):
                fail(f"TUS upload for {dest} incomplete ({offset}/{size})")
    except urllib.error.HTTPError as e:
        fail(f"TUS upload for {dest} returned HTTP {e.code}")
    except urllib.error.URLError as e:
        fail(f"TUS upload for {dest} failed: {e.reason}")


def main(argv: list[str]) -> None:
    if len(argv) < 2:
        fail("usage: upload_changed.py <file> [file...]")
    rels = argv[1:]
    site = load_site()
    domain = site["domain"]
    username = site["username"]

    files: list[tuple[str, Path]] = []
    for rel in rels:
        rel = rel[2:] if rel.startswith("./") else rel
        path = (SITE_ROOT / rel).resolve()
        try:
            path.relative_to(SITE_ROOT)
        except ValueError:
            fail(f"refusing to upload path outside the site: {rel}")
        if not path.is_file():
            fail(f"missing file {rel}")
        files.append((rel, path))

    creds = mcp_execute(
        "hosting_files_generate-upload-url",
        {"username": username, "domain": domain},
    )
    url = creds.get("url")
    auth_key = creds.get("auth_key")
    rest_auth_key = creds.get("rest_auth_key")
    # Drop the raw payload from locals as soon as we have the three fields.
    creds = None
    if not url or not auth_key or not rest_auth_key:
        fail("upload URL response was missing fields")

    for rel, path in files:
        tus_upload(url, auth_key, rest_auth_key, rel, path)
        log(f"uploaded {rel} ({path.stat().st_size} bytes) to Hostinger")

    log(f"Hostinger deploy complete for {domain}")


if __name__ == "__main__":
    main(sys.argv)
