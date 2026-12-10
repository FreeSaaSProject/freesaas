#!/usr/bin/env python3
"""Safely register timetrack_cursor hook.py into ~/.cursor/hooks.json (with backup)."""

from __future__ import annotations

import json
import os
import shutil
import stat
import time
from pathlib import Path

HOOK_EVENTS = [
    "beforeSubmitPrompt",
    "stop",
    "subagentStart",
    "subagentStop",
    "sessionEnd",
]


def install_cursor_hooks(hooks_json_path: Path | None = None) -> dict:
    hook_script = Path(__file__).resolve().parent / "hook.py"
    try:
        mode = hook_script.stat().st_mode
        os.chmod(hook_script, mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
    except OSError:
        pass

    target = hooks_json_path or (Path.home() / ".cursor" / "hooks.json")
    target.parent.mkdir(parents=True, exist_ok=True)

    backup_path = None
    data: dict = {"version": 1, "hooks": {}}
    if target.is_file():
        backup_path = target.with_suffix(f".json.bak.{int(time.time())}")
        shutil.copy2(target, backup_path)
        try:
            loaded = json.loads(target.read_text(encoding="utf-8"))
            if isinstance(loaded, dict):
                data = loaded
        except Exception:
            data = {"version": 1, "hooks": {}}

    data.setdefault("version", 1)
    hooks = data.setdefault("hooks", {})
    if not isinstance(hooks, dict):
        hooks = {}
        data["hooks"] = hooks

    cmd = f"python3 {hook_script}"
    for ev_name in HOOK_EVENTS:
        entries = hooks.get(ev_name)
        if not isinstance(entries, list):
            entries = []
        already = any(isinstance(e, dict) and str(e.get("command", "")).strip() == cmd for e in entries)
        if not already:
            entries.append({"command": cmd})
        hooks[ev_name] = entries

    target.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    return {
        "ok": True,
        "hooks_json": str(target),
        "backup": str(backup_path) if backup_path else None,
        "command": cmd,
    }


if __name__ == "__main__":
    print(json.dumps(install_cursor_hooks(), ensure_ascii=False, indent=2))
