#!/usr/bin/env bash
# Publish the latest Fox Valley Daily Digest PDF into this splash site.
#
# Run this after the daily pipeline finishes building the PDF, e.g.:
#   /workspace/fox-valley-site/publish.sh
#
# Optional environment:
#   PIPELINE  Path to the digest pipeline (default: /workspace/fox-valley-digest)
#   SITE      Path to this site (default: the directory containing this script)
set -euo pipefail

SITE="${SITE:-$(cd "$(dirname "$0")" && pwd)}"
PIPELINE="${PIPELINE:-/workspace/fox-valley-digest}"
REPORTS="${REPORTS:-$PIPELINE/reports}"

if [[ ! -d "$REPORTS" ]]; then
  echo "publish.sh: reports directory not found: $REPORTS" >&2
  exit 1
fi

# Prefer the pipeline's Python if present; otherwise the system interpreter.
if [[ -x "$PIPELINE/venv/bin/python" ]]; then
  PYTHON="$PIPELINE/venv/bin/python"
else
  PYTHON="${PYTHON:-python3}"
fi

export SITE PIPELINE REPORTS
exec "$PYTHON" - "$SITE" "$REPORTS" << 'PY'
from __future__ import annotations

import json
import re
import shutil
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path

PIPELINE_DIR = Path(__import__("os").environ.get("PIPELINE", "/workspace/fox-valley-digest")).resolve()
if str(PIPELINE_DIR) not in sys.path:
    sys.path.insert(0, str(PIPELINE_DIR))

try:
    from section_pages import extract_section_map
except ImportError:
    extract_section_map = None

try:
    from build_web import build_site_pages
except ImportError as e:
    build_site_pages = None
    BUILD_WEB_ERROR = str(e)

try:
    from zoneinfo import ZoneInfo
    NOW_ZONE = ZoneInfo("America/Chicago")
except Exception:
    NOW_ZONE = timezone(datetime.now().astimezone().utcoffset() or timezone.utc.utcoffset)

SITE = Path(sys.argv[1]).resolve()
REPORTS = Path(sys.argv[2]).resolve()
ARCHIVE = SITE / "archive"
IMAGES = SITE / "images"
LATEST = SITE / "latest.pdf"
MANIFEST = SITE / "manifest.json"

PATTERN = re.compile(r"^fox-valley-digest-(\d{4}-\d{2}-\d{2})(?:-v(\d+))?\.pdf$", re.I)


def page_count(path: Path) -> int:
    try:
        out = subprocess.check_output(["pdfinfo", str(path)], text=True, stderr=subprocess.DEVNULL)
    except (OSError, subprocess.CalledProcessError):
        out = ""
    for line in out.splitlines():
        if line.lower().startswith("pages:"):
            try:
                return int(line.split(":", 1)[1].strip())
            except ValueError:
                break
    # Lightweight PDF page-count fallback
    data = path.read_bytes()
    return max(data.count(b"/Type /Page") - data.count(b"/Type /Pages"), 1)


def size_label(n: int) -> str:
    if n < 1024:
        return f"{n} B"
    kb = n / 1024
    if kb < 1024:
        value = f"{kb:.0f}" if kb >= 10 else f"{kb:.1f}".rstrip("0").rstrip(".")
        return f"{value} KB"
    mb = n / (1024 * 1024)
    value = f"{mb:.1f}".rstrip("0").rstrip(".") if mb < 10 else f"{mb:.1f}"
    if mb >= 10:
        value = f"{mb:.0f}"
    return f"{value} MB"


def display_date(iso: str) -> str:
    d = datetime.strptime(iso, "%Y-%m-%d")
    return d.strftime("%A, %B %-d, %Y")


def optimize_cover(src: Path) -> None:
    try:
        from PIL import Image
    except ImportError:
        print("publish.sh: Pillow not available; leaving existing cover thumbnail")
        return
    IMAGES.mkdir(parents=True, exist_ok=True)
    im = Image.open(src).convert("RGB")
    if im.width > 720:
        h = int(im.height * (720 / im.width))
        im = im.resize((720, h), Image.Resampling.LANCZOS)
    im.save(IMAGES / "edition-cover.jpg", "JPEG", quality=86, optimize=True, progressive=True)
    im.save(IMAGES / "edition-cover.webp", "WEBP", quality=82, method=6)
    print(f"Updated edition cover thumbnail from {src}")


def main() -> None:
    ARCHIVE.mkdir(parents=True, exist_ok=True)
    # Only PDFs in the reports root (not reports/superseded/ or other subfolders).
    candidates = []
    for path in sorted(REPORTS.glob("fox-valley-digest-*.pdf")):
        if not path.is_file():
            continue
        m = PATTERN.match(path.name)
        if not m:
            continue
        candidates.append({
            "date": m.group(1),
            "version": int(m.group(2) or 1),
            "filename": path.name,
            "src": path,
        })

    # One edition per date: the highest version wins (unversioned is v1, so -v2 beats it).
    newest_by_date = {}
    for rec in candidates:
        prev = newest_by_date.get(rec["date"])
        if prev is None or rec["version"] > prev["version"]:
            newest_by_date[rec["date"]] = rec
    skipped = [c["filename"] for c in candidates if newest_by_date.get(c["date"]) is not c]
    for name in skipped:
        print(f"publish.sh: skipping older edition for the same date: {name}")

    found = []
    for rec in newest_by_date.values():
        dest = ARCHIVE / rec["filename"]
        shutil.copy2(rec["src"], dest)
        found.append({
            "date": rec["date"],
            "version": rec["version"],
            "filename": rec["filename"],
            "path": dest,
        })

    if not found:
        sys.exit(f"publish.sh: no digest PDFs found in {REPORTS}")

    keep = {rec["filename"] for rec in found}
    for existing in ARCHIVE.glob("fox-valley-digest-*.pdf"):
        if existing.name not in keep:
            existing.unlink()
            print(f"publish.sh: removed superseded archive copy: {existing.name}")

    found.sort(key=lambda r: (r["date"], r["version"]), reverse=True)
    latest = found[0]
    shutil.copy2(latest["path"], LATEST)

    editions = []
    for i, rec in enumerate(found):
        path = rec["path"]
        pages = page_count(path)
        nbytes = path.stat().st_size
        editions.append({
            "date": rec["date"],
            "dateLabel": display_date(rec["date"]),
            "filename": rec["filename"],
            "url": f"archive/{rec['filename']}",
            "pages": pages,
            "bytes": nbytes,
            "sizeLabel": size_label(nbytes),
            "edition": f"v{rec['version']}",
            "isLatest": i == 0,
        })

    sections = {}
    if extract_section_map is None:
        print("publish.sh: section_pages.py not found; homepage section links will fall back to the PDF start")
    else:
        try:
            sections = extract_section_map(latest["path"])
            missing = [hid for hid, rec in sections.items() if not rec.get("page")]
            if missing:
                print(f"publish.sh: warning: no start page for {', '.join(missing)}")
            else:
                print("publish.sh: recorded start pages for all 9 sections")
        except Exception as e:
            print(f"publish.sh: could not read section start pages from {latest['path'].name}: {e}")
            sections = {}

    # Static HTML pages for the nine sections (sections/*.html), built from the
    # same data/collected.json + data/live.json the PDF uses.
    pages = {}
    if build_site_pages is None:
        print(f"publish.sh: build_web.py not importable ({BUILD_WEB_ERROR}); section pages not rebuilt")
    else:
        info = build_site_pages(SITE, editions[0]["url"])
        pages = info["sections"]
        if info["report_date"] != latest["date"]:
            print(f"publish.sh: warning: section pages use data for {info['report_date']} but the newest PDF is {latest['date']}")
        print("publish.sh: section pages: " + ", ".join(f"{r['url']} ({r['items']})" for r in pages.values()))

    now = datetime.now(NOW_ZONE)
    manifest = {
        "generated": now.isoformat(timespec="seconds"),
        "timezone": "America/Chicago",
        "latest": {
            **{k: editions[0][k] for k in (
                "date", "dateLabel", "filename", "url", "pages",
                "bytes", "sizeLabel", "edition",
            )},
            "downloadUrl": "latest.pdf",
            **({"sections": sections} if sections else {}),
            **({"webPages": pages} if pages else {}),
        },
        "editions": editions,
    }
    # Keep manifest.json byte-identical when only the timestamp would change,
    # so a re-run with nothing new leaves deploy.sh with nothing to commit.
    try:
        old = json.loads(MANIFEST.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        old = None
    if isinstance(old, dict) and {k: v for k, v in old.items() if k != "generated"} == {
        k: v for k, v in manifest.items() if k != "generated"
    }:
        print("publish.sh: manifest unchanged")
    else:
        MANIFEST.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")

    cover = REPORTS / "preview" / "cover.png"
    if cover.exists():
        optimize_cover(cover)

    print(f"Latest: {latest['filename']} → {LATEST}")
    print(f"Archive: {len(editions)} edition(s) in {ARCHIVE}")
    print(f"Manifest: {MANIFEST}")


if __name__ == "__main__":
    main()
PY
