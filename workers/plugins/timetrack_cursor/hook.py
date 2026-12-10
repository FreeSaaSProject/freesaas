#!/usr/bin/env python3
"""
Fast synchronous Cursor hook handler for FreeSaaS timetrack.
Pure Python 3 stdlib, no network calls, never captures prompt/response/code content.
Reads JSON from stdin, writes one atomic event file to local spool, prints {} and exits 0.
"""

from __future__ import annotations

import json
import os
import sys
import tempfile
import time
import uuid
from pathlib import Path

EVENT_MAP = {
    "beforeSubmitPrompt": "prompt_start",
    "stop": "turn_end",
    "subagentStart": "subagent_start",
    "subagentStop": "subagent_end",
    "sessionEnd": "session_end",
}


def _load_config() -> dict:
    cfg_path = Path(__file__).resolve().parent / "configs" / "local.json"
    if not cfg_path.is_file():
        return {}
    try:
        return json.loads(cfg_path.read_text(encoding="utf-8"))
    except Exception:
        return {}


def _is_excluded(workspace: str, excluded_dirs: list[str]) -> bool:
    if not workspace or not excluded_dirs:
        return False
    ws = os.path.normpath(os.path.expanduser(workspace)).lower()
    for d in excluded_dirs:
        ex = os.path.normpath(os.path.expanduser(str(d))).lower()
        if ex and (ws == ex or ws.startswith(ex + os.sep)):
            return True
    return False


def build_event(payload: dict, cfg: dict, now_ts: float | None = None) -> dict | None:
    if cfg.get("paused"):
        return None
    hook_name = str(payload.get("hook_event_name") or payload.get("event") or "").strip()
    event_type = EVENT_MAP.get(hook_name)
    if not event_type:
        return None

    chat_id = str(
        payload.get("conversation_id")
        or payload.get("composer_id")
        or payload.get("session_id")
        or ""
    ).strip()
    if not chat_id:
        return None

    workspace = ""
    roots = payload.get("workspace_roots")
    if isinstance(roots, list) and roots:
        workspace = str(roots[0] or "").strip()
    elif payload.get("workspace_path"):
        workspace = str(payload.get("workspace_path") or "").strip()

    excluded = cfg.get("excluded_dirs") if isinstance(cfg.get("excluded_dirs"), list) else []
    if _is_excluded(workspace, excluded):
        return None

    ts = int(now_ts if now_ts is not None else time.time())
    return {
        "event_uid": f"{ts}-{uuid.uuid4().hex[:12]}",
        "event_type": event_type,
        "event_ts": ts,
        "source": str(cfg.get("source") or "cursor"),
        "chat_id": chat_id,
        "workspace_path": workspace,
        "generation_id": str(payload.get("generation_id") or "").strip(),
        "subagent_id": str(payload.get("subagent_id") or payload.get("task_id") or "").strip(),
        "parent_generation_id": str(payload.get("parent_generation_id") or "").strip(),
        "meta": {
            "hook_event_name": hook_name,
            "status": str(payload.get("status") or ""),
        },
    }


def write_spool_event(event: dict, spool_dir: Path) -> Path:
    spool_dir.mkdir(parents=True, exist_ok=True)
    name = f"{event['event_ts']}_{event['event_uid']}.json"
    target = spool_dir / name
    fd, tmp_path = tempfile.mkstemp(prefix=".tmp_", suffix=".json", dir=str(spool_dir))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(event, fh, ensure_ascii=False)
        os.replace(tmp_path, target)
    except Exception:
        try:
            os.unlink(tmp_path)
        except OSError:
            pass
        raise
    return target


def main() -> int:
    try:
        raw = sys.stdin.read()
        payload = json.loads(raw) if raw.strip() else {}
        if isinstance(payload, dict):
            cfg = _load_config()
            ev = build_event(payload, cfg)
            if ev is not None:
                spool = Path(os.path.expanduser(str(cfg.get("spool_dir") or "~/.freesaas/timetrack/spool")))
                write_spool_event(ev, spool)
    except Exception:
        # Fail-open: never block Cursor.
        pass
    sys.stdout.write("{}\n")
    sys.stdout.flush()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
