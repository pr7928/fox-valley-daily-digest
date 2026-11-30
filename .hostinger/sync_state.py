#!/usr/bin/env python3
"""Track uploads of generated files that are NOT committed to git.

images/stories/ and images/og/ change every day and are pruned after two
weeks, so they are kept out of the GitHub repo (it only redirects to the
domain) and uploaded straight to Hostinger. This keeps a sha1 per uploaded
file in .hostinger/uploaded-state.json.

  sync_state.py changed <dir> [dir...]   print files new/changed since last upload
  sync_state.py record <file> [file...]  mark files as uploaded
"""
from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
STATE = Path(__file__).resolve().parent / "uploaded-state.json"


def load() -> dict:
    try:
        return json.loads(STATE.read_text())
    except Exception:
        return {}


def sha(p: Path) -> str:
    return hashlib.sha1(p.read_bytes()).hexdigest()


def main(argv: list[str]) -> int:
    if len(argv) < 2 or argv[1] not in ("changed", "record"):
        print(__doc__, file=sys.stderr)
        return 2
    state = load()
    if argv[1] == "changed":
        for d in argv[2:]:
            base = ROOT / d
            if not base.is_dir():
                continue
            for f in sorted(base.rglob("*")):
                if f.is_file():
                    rel = f.relative_to(ROOT).as_posix()
                    if state.get(rel) != sha(f):
                        print(rel)
        return 0
    for rel in argv[2:]:
        f = ROOT / rel
        if f.is_file():
            state[rel] = sha(f)
    # forget files that no longer exist locally (pruned)
    state = {k: v for k, v in state.items() if (ROOT / k).is_file()}
    STATE.write_text(json.dumps(state, indent=0, sort_keys=True) + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
