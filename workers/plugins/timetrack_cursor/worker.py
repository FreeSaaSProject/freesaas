#!/usr/bin/env python3
"""FreeSaaS worker plugin: timetrack_cursor — flushes local spool and polls Cursor chat titles."""

from __future__ import annotations

import json
import os
import signal
import sys
import time
import urllib.error
import urllib.request
import uuid
from pathlib import Path

PLUGIN_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(PLUGIN_DIR))

from titles import read_titles_from_db  # noqa: E402

_STOP = False


def _on_signal(_signum, _frame):
    global _STOP
    _STOP = True


def load_config() -> dict:
    cfg_path = PLUGIN_DIR / "configs" / "local.json"
    if not cfg_path.is_file():
        return {}
    return json.loads(cfg_path.read_text(encoding="utf-8"))


def write_status(status: dict) -> None:
    logs_dir = PLUGIN_DIR / "logs"
    logs_dir.mkdir(parents=True, exist_ok=True)
    tmp = logs_dir / ".status.json.tmp"
    tmp.write_text(json.dumps(status, ensure_ascii=False, indent=2), encoding="utf-8")
    os.replace(tmp, logs_dir / "status.json")


def flush_once(cfg: dict, known_titles: dict[str, str]) -> dict:
    base_url = str(cfg.get("base_url") or "").rstrip("/")
    token = str(cfg.get("token") or "").strip()
    spool_dir = Path(os.path.expanduser(str(cfg.get("spool_dir") or "~/.freesaas/timetrack/spool")))
    spool_dir.mkdir(parents=True, exist_ok=True)
    batch_size = max(1, min(200, int(cfg.get("batch_size") or 100)))

    files = sorted(p for p in spool_dir.glob("*.json") if not p.name.startswith("."))
    events: list[dict] = []
    file_by_uid: dict[str, Path] = {}
    chat_ids: set[str] = set()

    for fp in files[:batch_size]:
        try:
            ev = json.loads(fp.read_text(encoding="utf-8"))
            if isinstance(ev, dict) and ev.get("event_uid"):
                events.append(ev)
                file_by_uid[str(ev["event_uid"])] = fp
                if ev.get("chat_id"):
                    chat_ids.add(str(ev["chat_id"]))
        except Exception:
            continue

    # Poll Cursor state.vscdb for titles (also detects renames without new turns).
    if cfg.get("send_titles", True):
        db_path = Path(
            os.path.expanduser(
                str(cfg.get("cursor_global_db") or "~/Library/Application Support/Cursor/User/globalStorage/state.vscdb")
            )
        )
        all_titles = read_titles_from_db(db_path, None)
        for ev in events:
            cid = str(ev.get("chat_id") or "")
            if cid and cid in all_titles:
                if not ev.get("title"):
                    ev["title"] = all_titles[cid]
                known_titles[cid] = all_titles[cid]

        now_ts = int(time.time())
        for cid, title in all_titles.items():
            # Emit chat_meta only when a previously known chat was renamed (avoids spamming ancient chats on startup).
            if title and cid in known_titles and known_titles[cid] != title:
                known_titles[cid] = title
                if len(events) < batch_size:
                    events.append(
                        {
                            "event_uid": f"meta-{now_ts}-{uuid.uuid4().hex[:10]}",
                            "event_type": "chat_meta",
                            "event_ts": now_ts,
                            "source": str(cfg.get("source") or "cursor"),
                            "chat_id": cid,
                            "title": title,
                        }
                    )
            elif title and cid not in known_titles:
                known_titles[cid] = title

    if not events:
        return {"ok": True, "spool_count": len(files), "accepted": 0, "error": None}

    if not base_url or not token or token == "fstt_REPLACE_ME":
        return {"ok": False, "spool_count": len(files), "accepted": 0, "error": "missing_base_url_or_token"}

    req = urllib.request.Request(
        f"{base_url}/agent/timetrack/ingest",
        data=json.dumps({"events": events}, ensure_ascii=False).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "Authorization": f"Bearer {token}",
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            body = json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        return {"ok": False, "spool_count": len(files), "accepted": 0, "error": f"http_{e.code}"}
    except Exception as e:
        return {"ok": False, "spool_count": len(files), "accepted": 0, "error": str(e)}

    ack_uids = set(body.get("accepted_ids") or []) | set(body.get("duplicate_ids") or [])
    for uid in ack_uids:
        fp = file_by_uid.get(str(uid))
        if fp and fp.is_file():
            try:
                fp.unlink()
            except OSError:
                pass

    remaining = len([p for p in spool_dir.glob("*.json") if not p.name.startswith(".")])
    return {
        "ok": bool(body.get("ok")),
        "spool_count": remaining,
        "accepted": len(body.get("accepted_ids") or []),
        "error": None if body.get("ok") else str(body.get("error") or "ingest_error"),
    }


def main() -> int:
    signal.signal(signal.SIGTERM, _on_signal)
    signal.signal(signal.SIGINT, _on_signal)

    known_titles: dict[str, str] = {}
    backoff = 0

    while not _STOP:
        try:
            cfg = load_config()
            interval = max(5, int(cfg.get("flush_interval_sec") or 30))
            res = flush_once(cfg, known_titles)
            hooks_file = Path.home() / ".cursor" / "hooks.json"
            now_ts = int(time.time())
            write_status(
                {
                    "plugin": "timetrack_cursor",
                    "ok": res["ok"],
                    "updated_at": now_ts,
                    "updated_at_iso": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(now_ts)),
                    "spool_count": res["spool_count"],
                    "last_accepted": res["accepted"],
                    "last_error": res["error"],
                    "hooks_installed": hooks_file.is_file() and "timetrack_cursor/hook.py" in hooks_file.read_text(encoding="utf-8", errors="ignore"),
                    "paused": bool(cfg.get("paused")),
                }
            )
            backoff = 0 if res["ok"] else min(300, max(10, backoff * 2 or 10))
            sleep_sec = backoff if backoff > 0 else interval
        except Exception as e:
            now_ts = int(time.time())
            write_status(
                {
                    "plugin": "timetrack_cursor",
                    "ok": False,
                    "updated_at": now_ts,
                    "updated_at_iso": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(now_ts)),
                    "last_error": str(e),
                }
            )
            sleep_sec = 30

        for _ in range(sleep_sec):
            if _STOP:
                break
            time.sleep(1)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
