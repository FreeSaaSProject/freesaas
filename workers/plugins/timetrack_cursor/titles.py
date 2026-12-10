"""Read-only Cursor chat title reader for macOS state.vscdb (Cursor 3.33.38+ composerHeaders)."""

from __future__ import annotations

import json
import os
import sqlite3
from pathlib import Path
from urllib.parse import quote


def read_titles_from_db(db_path: Path, chat_ids: list[str] | None = None) -> dict[str, str]:
    """Return {composer_id: title} from Cursor global state.vscdb in read-only mode."""
    p = Path(os.path.expanduser(str(db_path)))
    if not p.is_file():
        return {}

    uri = f"file:{quote(str(p))}?mode=ro"
    titles: dict[str, str] = {}
    conn: sqlite3.Connection | None = None
    try:
        conn = sqlite3.connect(uri, uri=True, timeout=1.0)
        cur = conn.cursor()

        # Primary: Cursor 3.33.38+ composerHeaders table
        cur.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='composerHeaders'")
        if cur.fetchone():
            if chat_ids:
                placeholders = ",".join("?" for _ in chat_ids)
                cur.execute(
                    f"SELECT composerId, value FROM composerHeaders WHERE composerId IN ({placeholders})",
                    chat_ids,
                )
            else:
                cur.execute("SELECT composerId, value FROM composerHeaders ORDER BY lastUpdatedAt DESC LIMIT 500")
            for cid, raw_val in cur.fetchall():
                if not cid or not raw_val:
                    continue
                try:
                    obj = json.loads(raw_val)
                    name = str(obj.get("name") or "").strip()
                    if name:
                        titles[str(cid)] = name
                except Exception:
                    continue

        # Fallback: cursorDiskKV composerData:{id}
        missing = [cid for cid in (chat_ids or []) if cid not in titles]
        if missing:
            cur.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='cursorDiskKV'")
            if cur.fetchone():
                for cid in missing:
                    cur.execute("SELECT value FROM cursorDiskKV WHERE key = ? LIMIT 1", (f"composerData:{cid}",))
                    row = cur.fetchone()
                    if row and row[0]:
                        try:
                            obj = json.loads(row[0])
                            name = str(obj.get("name") or obj.get("title") or "").strip()
                            if name:
                                titles[cid] = name
                        except Exception:
                            continue
    except Exception:
        return titles
    finally:
        if conn is not None:
            try:
                conn.close()
            except Exception:
                pass

    return titles
