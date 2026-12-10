#!/usr/bin/env python3
"""Historical backfill of Cursor chat transcripts into FreeSaaS timetrack (/agent/timetrack/ingest).

Idempotent: uses deterministic event_uid (`hist-<cid8>-<turn>-start/end`), never sends prompt/code text,
and never prints the device token.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import urllib.error
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any

PLUGIN_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(PLUGIN_DIR))

from titles import read_titles_from_db  # noqa: E402

_TS_RE = re.compile(r"<timestamp>([^<]+)</timestamp>")
_TZ_RE = re.compile(r"\(UTC([+-]\d+(?::\d+)?)\)\s*$")


def _parse_timestamp(raw: str) -> int | None:
    s = raw.strip()
    tz = timezone.utc
    m = _TZ_RE.search(s)
    if m:
        off = m.group(1)
        s = s[: m.start()].strip()
        sign = 1 if off.startswith("+") else -1
        parts = off[1:].split(":")
        hours = int(parts[0])
        mins = int(parts[1]) if len(parts) > 1 else 0
        tz = timezone(timedelta(minutes=sign * (hours * 60 + mins)))
    for fmt in (
        "%A, %b %d, %Y, %I:%M %p",
        "%A, %B %d, %Y, %I:%M %p",
        "%Y-%m-%d %H:%M:%S",
        "%Y-%m-%d %H:%M",
    ):
        try:
            dt = datetime.strptime(s, fmt).replace(tzinfo=tz)
            return int(dt.astimezone(timezone.utc).timestamp())
        except ValueError:
            continue
    return None


def find_transcript(chat_id: str) -> Path | None:
    root = Path.home() / ".cursor" / "projects"
    if not root.is_dir():
        return None
    for p in root.glob(f"*/agent-transcripts/{chat_id}/{chat_id}.jsonl"):
        if p.is_file():
            return p
    return None


def find_recent_transcripts(since_date: str) -> list[tuple[str, Path]]:
    cutoff = datetime.strptime(since_date, "%Y-%m-%d").replace(tzinfo=timezone.utc).timestamp()
    root = Path.home() / ".cursor" / "projects"
    out: list[tuple[str, Path]] = []
    if not root.is_dir():
        return out
    for p in sorted(root.glob("*/agent-transcripts/*/*.jsonl")):
        try:
            if p.stat().st_mtime >= cutoff:
                out.append((p.stem, p))
        except OSError:
            continue
    return out


def infer_workspace_from_transcript(transcript_path: Path) -> str:
    # ~/.cursor/projects/Users-foo-Sites-bar/agent-transcripts/<cid>/<cid>.jsonl
    try:
        proj_slug = transcript_path.parents[2].name
        candidate = "/" + proj_slug.replace("-", "/")
        if Path(candidate).is_dir():
            return candidate
    except Exception:
        pass
    return ""


def build_events_for_chat(
    chat_id: str,
    transcript_path: Path,
    title: str,
    workspace: str,
    source: str = "cursor",
) -> list[dict[str, Any]]:
    lines = transcript_path.read_text(encoding="utf-8", errors="ignore").splitlines()
    turns: list[dict[str, Any]] = []
    for idx, line in enumerate(lines):
        m = _TS_RE.search(line)
        if not m:
            continue
        try:
            obj = json.loads(line)
        except json.JSONDecodeError:
            continue
        if obj.get("role") != "user":
            continue
        ts = _parse_timestamp(m.group(1))
        if ts is None:
            continue
        turns.append({"idx": idx, "ts": ts, "asst_msgs": 0})

    if not turns:
        return []

    for i, t in enumerate(turns):
        end_idx = turns[i + 1]["idx"] if i + 1 < len(turns) else len(lines)
        asst = 0
        for j in range(t["idx"] + 1, end_idx):
            try:
                if json.loads(lines[j]).get("role") == "assistant":
                    asst += 1
            except json.JSONDecodeError:
                continue
        t["asst_msgs"] = asst

    events: list[dict[str, Any]] = []
    for i, t in enumerate(turns):
        start_ts = t["ts"]
        next_ts = turns[i + 1]["ts"] if i + 1 < len(turns) else start_ts + 300
        est_agent = max(20, min(720, t["asst_msgs"] * 25))
        if next_ts > start_ts:
            est_agent = min(est_agent, max(10, (next_ts - start_ts) - 20))
        end_ts = start_ts + est_agent
        gen = f"hist-{chat_id[:8]}-{i + 1:02d}"
        base_ev: dict[str, Any] = {
            "source": source,
            "chat_id": chat_id,
            "generation_id": gen,
        }
        if workspace:
            base_ev["workspace_path"] = workspace
        if title:
            base_ev["title"] = title
        events.append({**base_ev, "event_uid": f"{gen}-start", "event_type": "prompt_start", "event_ts": start_ts})
        events.append({**base_ev, "event_uid": f"{gen}-end", "event_type": "turn_end", "event_ts": end_ts})
    return events


def post_events(base_url: str, token: str, events: list[dict[str, Any]], batch_size: int = 100) -> dict[str, Any]:
    total_acc = 0
    total_dup = 0
    total_rej = 0
    touched = 0
    for off in range(0, len(events), batch_size):
        chunk = events[off : off + batch_size]
        req = urllib.request.Request(
            base_url.rstrip("/") + "/agent/timetrack/ingest",
            data=json.dumps({"events": chunk}, ensure_ascii=False).encode("utf-8"),
            headers={
                "Content-Type": "application/json",
                "Authorization": f"Bearer {token}",
            },
            method="POST",
        )
        with urllib.request.urlopen(req, timeout=30) as r:
            res = json.loads(r.read().decode("utf-8"))
        total_acc += len(res.get("accepted_ids") or [])
        total_dup += len(res.get("duplicate_ids") or [])
        total_rej += len(res.get("rejected") or [])
        touched = max(touched, int(res.get("touched_chats") or 0))
    return {
        "ok": True,
        "sent": len(events),
        "accepted": total_acc,
        "duplicates": total_dup,
        "rejected": total_rej,
        "touched_chats": touched,
    }


def main() -> int:
    ap = argparse.ArgumentParser(description="Backfill Cursor chat transcripts into FreeSaaS timetrack.")
    ap.add_argument("--chat-id", help="Single Cursor chat UUID to backfill")
    ap.add_argument("--since", help="Backfill all chats modified on/after YYYY-MM-DD (UTC)")
    ap.add_argument("--title", default="", help="Optional title override (e.g. 'Project: Work')")
    ap.add_argument("--workspace", default="", help="Optional workspace path override")
    ap.add_argument("--dry-run", action="store_true", help="Parse and print summary without sending")
    args = ap.parse_args()

    if not args.chat_id and not args.since:
        ap.error("Provide --chat-id <uuid> or --since YYYY-MM-DD")

    cfg_path = PLUGIN_DIR / "configs" / "local.json"
    if not cfg_path.is_file():
        print(json.dumps({"ok": False, "error": f"missing config: {cfg_path}"}), file=sys.stderr)
        return 1
    cfg = json.loads(cfg_path.read_text(encoding="utf-8"))
    base_url = str(cfg.get("base_url") or "").rstrip("/")
    token = str(cfg.get("token") or "").strip()
    source = str(cfg.get("source") or "cursor")
    db_path = Path(
        os.path.expanduser(
            str(cfg.get("cursor_global_db") or "~/Library/Application Support/Cursor/User/globalStorage/state.vscdb")
        )
    )

    targets: list[tuple[str, Path]] = []
    if args.chat_id:
        tp = find_transcript(args.chat_id.strip())
        if not tp:
            print(json.dumps({"ok": False, "error": f"transcript not found for {args.chat_id}"}), file=sys.stderr)
            return 1
        targets.append((args.chat_id.strip(), tp))
    else:
        targets = find_recent_transcripts(args.since.strip())

    titles = read_titles_from_db(db_path, [cid for cid, _ in targets]) if targets else {}
    all_events: list[dict[str, Any]] = []
    chat_summaries: list[dict[str, Any]] = []
    for cid, tp in targets:
        title = args.title.strip() or titles.get(cid, "")
        ws = args.workspace.strip() or infer_workspace_from_transcript(tp)
        evs = build_events_for_chat(cid, tp, title=title, workspace=ws, source=source)
        all_events.extend(evs)
        chat_summaries.append({"chat_id": cid, "title": title, "turns": len(evs) // 2})

    if args.dry_run or not all_events:
        print(json.dumps({"ok": True, "dry_run": args.dry_run, "chats": chat_summaries, "events": len(all_events)}, ensure_ascii=False, indent=2))
        return 0

    if not base_url or not token or token == "fstt_REPLACE_ME":
        print(json.dumps({"ok": False, "error": "missing base_url or token in configs/local.json"}), file=sys.stderr)
        return 1

    try:
        res = post_events(base_url, token, all_events)
    except urllib.error.HTTPError as e:
        print(json.dumps({"ok": False, "error": f"http_{e.code}"}), file=sys.stderr)
        return 1
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e)}), file=sys.stderr)
        return 1

    print(json.dumps({**res, "chats": chat_summaries}, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
