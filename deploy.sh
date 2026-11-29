#!/usr/bin/env bash
# Deploy published digest files to GitHub Pages (main branch).
# Safe to run unattended after publish.sh. Exits 0 when nothing changed.
set -euo pipefail

cd "$(dirname "$(readlink -f "$0")")"

export GIT_TERMINAL_PROMPT=0
export GIT_OPTIONAL_LOCKS=0

if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  echo "deploy.sh: not a git repository" >&2
  exit 1
fi

branch="$(git rev-parse --abbrev-ref HEAD)"
if [[ "$branch" != "main" ]]; then
  echo "deploy.sh: expected branch main, found ${branch}" >&2
  exit 1
fi

# Stage only the files publish.sh is expected to update.
paths=(latest.pdf archive manifest.json)
for p in images/edition-cover.jpg images/edition-cover.webp; do
  if [[ -e "$p" ]]; then
    paths+=("$p")
  fi
done

git add -- "${paths[@]}"

if git diff --cached --quiet; then
  echo "deploy.sh: nothing to commit."
  exit 0
fi

filename=""
if [[ -f manifest.json ]]; then
  filename="$(python3 -c "import json,sys; print(json.load(open('manifest.json')).get('latest',{}).get('filename',''))" 2>/dev/null || true)"
fi

if [[ -n "$filename" ]]; then
  msg="Publish ${filename}"
else
  msg="Publish latest Fox Valley Daily Digest"
fi

git commit -m "$msg"

# If the remote moved, rebase then push once more. Never force-push.
if ! git push origin HEAD:main; then
  git pull --rebase --autostash origin main
  git push origin HEAD:main
fi

echo "deploy.sh: pushed to origin/main."
