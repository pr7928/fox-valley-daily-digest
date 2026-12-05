#!/usr/bin/env bash
# Deploy published digest files to Hostinger (foxvalleydailydigest.com) and
# keep the GitHub copy in sync. Safe to run unattended after publish.sh.
# Exits 0 when nothing changed. Never prints tokens, auth keys, or upload URLs.
#
# Two kinds of generated files:
#   * committed to git + uploaded:  pages, manifest, css/js, robots.txt,
#     sitemap.xml, search/ (search page), data/ (including search-index.json
#     and search-manifest.json), images/city, images/maps, images/brand,
#     images/watch-learn/ (live Words to Live By thumbnails only),
#     words-to-live-by/, around-the-valley/, around-town/ (301), icons, photo/ and images/reader/
#     (approved Reader Photos of the Day only)
#   * never staged or uploaded: data/river.json, images/where/, reverts/
#   * uploaded only (gitignored, change daily, pruned after ~14 days):
#     images/stories/ and images/og/  - tracked in .hostinger/uploaded-state.json
#
# Dry run (no index change, no commit, no push, no upload):
#   deploy.sh --dry-run
#   DEPLOY_DRY_RUN=1 DEPLOY_SITE=/path/to/site-copy deploy.sh
set -euo pipefail

if [[ "${1:-}" == "--dry-run" ]]; then
  DEPLOY_DRY_RUN=1
  shift
fi
DRY_RUN="${DEPLOY_DRY_RUN:-0}"

if [[ -n "${DEPLOY_SITE:-}" ]]; then
  cd "$DEPLOY_SITE"
else
  cd "$(dirname "$(readlink -f "$0")")"
fi

export GIT_TERMINAL_PROMPT=0
export GIT_OPTIONAL_LOCKS=0

in_git=0
if git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  in_git=1
fi

if [[ "$in_git" -eq 1 ]]; then
  branch="$(git rev-parse --abbrev-ref HEAD)"
  if [[ "$branch" != "main" ]]; then
    echo "deploy.sh: expected branch main, found ${branch}" >&2
    exit 1
  fi
fi

# Files publish.sh / build_web.py are expected to update.
paths=()
# PDFs are no longer published (Paul, Nov 30 2026); latest.pdf / archive/ are not uploaded.
# Exception: files/test/ holds unlisted test PDFs and must stay in this list so an archive redeploy cannot delete them.
# Feature pages (submit, games, jobs, ...) must stay in this list. If they
# are omitted, a later archive redeploy can wipe them and the page returns 403.
# search/ and sitemap.xml are the public search page and sitemap; the search
# index lives at data/search-index.json (under data/). words-to-live-by/ and
# images/watch-learn/ hold only live speeches (queued thumbs stay off the site).
for p in manifest.json sections index.html newsletter.html newsletter sitemap.xml robots.txt \
         site.webmanifest manifest.webmanifest sw.js alerts favicon.ico data css js api polls photo \
         submit games trivia jobs real-estate for-sale ask building connect correspondents community sponsor motivation deals visit web-design paid-services fonts vendor .htaccess files \
         about contractors legal newsletters photos welcome spotlight quiz-bowl passport \
         images/city images/maps images/brand images/reader images/for-sale search \
         images/watch-learn words-to-live-by around-the-valley around-town \
         news events feed.xml events.ics llms.txt \
         images/edition-cover.jpg images/edition-cover.webp images/equal-housing.svg \
         images/favicon.svg images/favicon-32.png images/favicon-48.png \
         images/apple-touch-icon.png images/icon-192.png images/icon-512.png images/push-badge-96.png; do
  if [[ -e "$p" ]]; then
    paths+=("$p")
  fi
done
untracked_dirs=(images/stories images/og)

# Never stage these, even when they sit under an otherwise-included path (data/).
exclude=(
  ':!data/river.json'
  ':!images/where'
  ':!reverts'
  ':(exclude,glob)**/*.bak-*'
)

excluded_path() {
  case "$1" in
    data/river.json|images/where|images/where/*|reverts|reverts/*|*.bak-*) return 0 ;;
    *) return 1 ;;
  esac
}

changed=()
if [[ "$in_git" -eq 1 && "$DRY_RUN" == "1" ]]; then
  # Do not touch the index on a dry run (safe even if aimed at a real checkout).
  mapfile -t changed < <(
    {
      git diff --name-only HEAD -- "${paths[@]}" || true
      git ls-files -o --exclude-standard -- "${paths[@]}" || true
    } | sed '/^$/d' | sort -u | while IFS= read -r f; do
      excluded_path "$f" || printf '%s\n' "$f"
    done
  )
elif [[ "$in_git" -eq 1 ]]; then
  git add -A -- "${paths[@]}" "${exclude[@]}"
  git reset -q -- data/river.json images/where reverts 2>/dev/null || true
  if ! git diff --cached --quiet; then
    # Deleted files are committed but not uploaded (upload needs a local file).
    mapfile -t changed < <(git diff --cached --name-only --diff-filter=d -- "${paths[@]}" | while IFS= read -r f; do
      excluded_path "$f" || printf '%s\n' "$f"
    done)
  fi
else
  for p in "${paths[@]}"; do
    if [[ -f "$p" ]]; then
      if ! excluded_path "$p"; then
        changed+=("$p")
      fi
    elif [[ -d "$p" ]]; then
      while IFS= read -r -d '' f; do
        if ! excluded_path "$f"; then
          changed+=("$f")
        fi
      done < <(find "$p" -type f -print0 | sort -z)
    fi
  done
fi
mapfile -t extra < <(python3 .hostinger/sync_state.py changed "${untracked_dirs[@]}" 2>/dev/null || true)

if [[ "$in_git" -eq 1 && "$DRY_RUN" != "1" ]] && git diff --cached --quiet && [[ ${#extra[@]} -eq 0 ]]; then
  echo "deploy.sh: nothing to deploy."
  exit 0
fi

filename=""
if [[ -f manifest.json ]]; then
  filename="$(python3 -c "import json; print(json.load(open('manifest.json')).get('latest',{}).get('filename',''))" 2>/dev/null || true)"
fi

# Upload images and data first and pages last, so a page never points at a missing file.
mapfile -t upload < <(printf '%s\n' "${changed[@]}" "${extra[@]}" | awk 'NF' \
  | while IFS= read -r f; do excluded_path "$f" || printf '%s\n' "$f"; done \
  | awk '{print (/\.html$|manifest\.json$/ ? "2 " : "1 ") $0}' | sort -s -k1,1 | cut -d" " -f2-)

if [[ "$DRY_RUN" == "1" ]]; then
  echo "deploy.sh: dry run; would upload ${#upload[@]} file(s). No commit, push, or upload."
  printf '%s\n' "${upload[@]}"
  exit 0
fi

committed=0
if [[ "$in_git" -eq 1 ]] && ! git diff --cached --quiet; then
  git commit -q -m "Publish ${filename:-latest Fox Valley Daily Digest}"
  committed=1
fi

hostinger_ok=0
if [[ ${#upload[@]} -gt 0 && -f .hostinger/site.json && -f .hostinger/upload_changed.py ]]; then
  echo "deploy.sh: uploading ${#upload[@]} file(s) to Hostinger"
  if python3 .hostinger/upload_changed.py "${upload[@]}"; then
    hostinger_ok=1
  else
    echo "deploy.sh: Hostinger changed-file upload failed; trying a full archive redeploy." >&2
    stage="$(mktemp -d /tmp/fvdd-hostinger-XXXXXX)"
    cleanup_stage() { rm -rf "$stage"; }
    trap cleanup_stage EXIT
    python3 - "$stage" << 'ENDSTAGE'
import os, shutil, sys
from pathlib import Path
dest = Path(sys.argv[1])
src = Path(".").resolve()
skip_dirs = {".git", "screenshots", ".hostinger", "__pycache__", "reverts"}
skip_files = {"deploy.sh", "publish.sh", "README.md", ".gitignore"}
skip_file_rels = {Path("data/river.json")}
for dirpath, dirnames, filenames in os.walk(src):
    rel_dir = Path(dirpath).resolve().relative_to(src)
    dirnames[:] = [d for d in dirnames if d not in skip_dirs and not (rel_dir == Path("images") and d == "where")]
    for name in filenames:
        if name in skip_files or name.endswith(".log"):
            continue
        rel = rel_dir / name if rel_dir != Path(".") else Path(name)
        if any(part in skip_dirs for part in rel.parts):
            continue
        if rel in skip_file_rels or rel.parts[:2] == ("images", "where"):
            continue
        target = dest / rel
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(src / rel, target)
ENDSTAGE
    params="$(python3 -c "import json,sys; s=json.load(open('.hostinger/site.json')); print(json.dumps({'domain': s['domain'], 'path': sys.argv[1], 'type': 'static', 'message': 'Daily Fox Valley Daily Digest publish'}))" "$stage")"
    if [[ -x /workspace/hmcp.sh ]]; then
      if /workspace/hmcp.sh hostinger-hosting-mcp hosting_deploy "$params" 90 | grep -q 'deployed'; then
        echo "deploy.sh: Hostinger full archive redeploy complete."
        hostinger_ok=1
        mapfile -t extra < <(find "${untracked_dirs[@]}" -type f 2>/dev/null | sort)
      fi
    fi
    cleanup_stage
    trap - EXIT
    if [[ "$hostinger_ok" -ne 1 ]]; then
      echo "deploy.sh: Hostinger deploy failed." >&2
      exit 1
    fi
  fi
elif [[ ! -f .hostinger/site.json ]]; then
  echo "deploy.sh: no .hostinger/site.json; skipping Hostinger upload."
fi

if [[ "$hostinger_ok" -eq 1 ]]; then
  python3 .hostinger/sync_state.py record "${extra[@]}"
  # Purge Hostinger's page cache so visitors get today's files right away.
  if [[ -x /workspace/hmcp.sh ]]; then
    cparams="$(python3 -c "import json; s=json.load(open('.hostinger/site.json')); print(json.dumps({'username': s['username'], 'domain': s['domain']}))")"
    if /workspace/hmcp.sh hostinger-hosting-mcp hosting_cache_clear "$cparams" 20 >/dev/null 2>&1; then
      echo "deploy.sh: Hostinger cache cleared."
    else
      echo "deploy.sh: warning: Hostinger cache clear did not confirm (pages still revalidate via no-cache headers)." >&2
    fi
  fi
  # Fail the deploy if any page still points at a file that 404s on the live site.
  if python3 .hostinger/upload_changed.py --verify-refs; then
    echo "deploy.sh: referenced assets verified on the live site."
  else
    echo "deploy.sh: referenced-asset verification failed." >&2
    exit 1
  fi
fi

# Keep the GitHub copy in sync (it redirects to the domain). Never force-push.
if [[ "$in_git" -eq 1 && "$committed" -eq 1 ]]; then
  if ! git push -q origin HEAD:main; then
    git pull --rebase --autostash origin main
    git push -q origin HEAD:main
  fi
  echo "deploy.sh: pushed to origin/main."
fi
