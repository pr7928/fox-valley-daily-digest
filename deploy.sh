#!/usr/bin/env bash
# Deploy published digest files to GitHub Pages and to Hostinger.
# Safe to run unattended after publish.sh. Exits 0 when nothing changed.
# Never prints tokens, auth keys, or upload credentials.
set -euo pipefail

cd "$(dirname "$(readlink -f "$0")")"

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

# Stage only the files publish.sh is expected to update
# (sections/ holds the nine static section pages from build_web.py).
paths=(latest.pdf archive manifest.json)
if [[ -d sections ]]; then
  paths+=(sections)
fi
for p in images/edition-cover.jpg images/edition-cover.webp; do
  if [[ -e "$p" ]]; then
    paths+=("$p")
  fi
done

changed=()
if [[ "$in_git" -eq 1 ]]; then
  git add -- "${paths[@]}"
  if git diff --cached --quiet; then
    echo "deploy.sh: nothing to commit."
    exit 0
  fi
  # Deleted files are committed but not uploaded (upload needs a local file).
  mapfile -t changed < <(git diff --cached --name-only --diff-filter=d -- "${paths[@]}")
  if [[ ${#changed[@]} -eq 0 ]]; then
    changed=(manifest.json)
  fi
else
  for p in "${paths[@]}"; do
    if [[ -f "$p" ]]; then
      changed+=("$p")
    elif [[ -d "$p" ]]; then
      while IFS= read -r -d '' f; do
        changed+=("$f")
      done < <(find "$p" -type f -print0 | sort -z)
    fi
  done
  if [[ ${#changed[@]} -eq 0 ]]; then
    echo "deploy.sh: nothing to deploy."
    exit 0
  fi
fi

filename=""
if [[ -f manifest.json ]]; then
  filename="$(python3 -c "import json; print(json.load(open('manifest.json')).get('latest',{}).get('filename',''))" 2>/dev/null || true)"
fi

if [[ "$in_git" -eq 1 ]]; then
  if [[ -n "$filename" ]]; then
    msg="Publish ${filename}"
  else
    msg="Publish latest Fox Valley Daily Digest"
  fi
  git commit -m "$msg"
fi

# Direct Hostinger upload of only the files that changed. This is the
# unattended path and does not require Git integration in hPanel.
hostinger_ok=0
if [[ -f .hostinger/site.json && -f .hostinger/upload_changed.py ]]; then
  if python3 .hostinger/upload_changed.py "${changed[@]}"; then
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
skip_dirs = {".git", "screenshots", ".hostinger"}
skip_files = {"deploy.sh", "publish.sh", "README.md", ".gitignore"}
for dirpath, dirnames, filenames in os.walk(src):
    rel_dir = Path(dirpath).resolve().relative_to(src)
    dirnames[:] = [d for d in dirnames if d not in skip_dirs]
    for name in filenames:
        if name in skip_files or name.endswith(".log"):
            continue
        rel = rel_dir / name if rel_dir != Path(".") else Path(name)
        if any(part in skip_dirs for part in rel.parts):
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
      fi
    fi
    cleanup_stage
    trap - EXIT
    if [[ "$hostinger_ok" -ne 1 ]]; then
      echo "deploy.sh: Hostinger deploy failed." >&2
      exit 1
    fi
  fi
else
  echo "deploy.sh: no .hostinger/site.json; skipping Hostinger upload."
fi

# Keep the GitHub Pages copy in sync. Never force-push.
if [[ "$in_git" -eq 1 ]]; then
  if ! git push origin HEAD:main; then
    git pull --rebase --autostash origin main
    git push origin HEAD:main
  fi
  echo "deploy.sh: pushed to origin/main."
fi
