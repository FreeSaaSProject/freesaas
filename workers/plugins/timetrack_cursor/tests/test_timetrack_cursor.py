#!/usr/bin/env python3
"""Unit tests for workers/plugins/timetrack_cursor."""

from __future__ import annotations

import json
import sqlite3
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

PLUGIN_DIR = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN_DIR))

import hook  # noqa: E402
import install_hooks  # noqa: E402
import titles  # noqa: E402
import worker  # noqa: E402


class TimetrackCursorTest(unittest.TestCase):
    def test_hook_privacy_and_spool_write(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            spool = Path(td) / "spool"
            payload = {
                "hook_event_name": "beforeSubmitPrompt",
                "conversation_id": "chat-uuid-1",
                "generation_id": "gen-1",
                "workspace_roots": ["/Users/dev/project-a"],
                "prompt": "SECRET PROMPT TEXT MUST NOT BE STORED",
                "attachments": [{"content": "SECRET CODE"}],
            }
            ev = hook.build_event(payload, {"source": "cursor"}, now_ts=1700000000)
            self.assertIsNotNone(ev)
            assert ev is not None
            self.assertEqual(ev["event_type"], "prompt_start")
            self.assertEqual(ev["chat_id"], "chat-uuid-1")
            raw_json = json.dumps(ev)
            self.assertNotIn("SECRET PROMPT", raw_json)
            self.assertNotIn("SECRET CODE", raw_json)

            written = hook.write_spool_event(ev, spool)
            self.assertTrue(written.is_file())

    def test_hook_respects_paused_and_excluded_dirs(self) -> None:
        payload = {
            "hook_event_name": "beforeSubmitPrompt",
            "conversation_id": "c1",
            "workspace_roots": ["/Users/dev/private/secret"],
        }
        self.assertIsNone(hook.build_event(payload, {"paused": True}))
        self.assertIsNone(hook.build_event(payload, {"excluded_dirs": ["/Users/dev/private"]}))

    def test_titles_reads_composer_headers_ro(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            db = Path(td) / "state.vscdb"
            conn = sqlite3.connect(str(db))
            conn.execute(
                "CREATE TABLE composerHeaders (composerId TEXT PRIMARY KEY, lastUpdatedAt INTEGER, value TEXT)"
            )
            conn.execute(
                "INSERT INTO composerHeaders VALUES (?, ?, ?)",
                ("cid-1", 100, json.dumps({"name": "FreeSaaS: Timetrack v1"})),
            )
            conn.commit()
            conn.close()

            found = titles.read_titles_from_db(db, ["cid-1"])
            self.assertEqual(found.get("cid-1"), "FreeSaaS: Timetrack v1")

    def test_titles_missing_db_degrades_gracefully(self) -> None:
        self.assertEqual(titles.read_titles_from_db(Path("/nonexistent/state.vscdb")), {})

    def test_flusher_deletes_only_acked_spool_files(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            spool = Path(td) / "spool"
            spool.mkdir()
            ev1 = {"event_uid": "u1", "event_type": "prompt_start", "event_ts": 1700000001, "chat_id": "c1"}
            ev2 = {"event_uid": "u2", "event_type": "turn_end", "event_ts": 1700000010, "chat_id": "c1"}
            f1 = hook.write_spool_event(ev1, spool)
            f2 = hook.write_spool_event(ev2, spool)

            class FakeResp:
                def __enter__(self):
                    return self

                def __exit__(self, *args):
                    return False

                def read(self):
                    return json.dumps({"ok": True, "accepted_ids": ["u1"], "duplicate_ids": []}).encode("utf-8")

            cfg = {
                "base_url": "https://example.test",
                "token": "fstt_testtoken",
                "spool_dir": str(spool),
                "send_titles": False,
            }
            with mock.patch("urllib.request.urlopen", return_value=FakeResp()):
                res = worker.flush_once(cfg, {})

            self.assertTrue(res["ok"])
            self.assertFalse(f1.is_file())
            self.assertTrue(f2.is_file())

    def test_install_hooks_merges_and_backs_up(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            hooks_path = Path(td) / "hooks.json"
            hooks_path.write_text(json.dumps({"version": 1, "hooks": {"stop": [{"command": "echo keep"}]}}), encoding="utf-8")
            res = install_hooks.install_cursor_hooks(hooks_path)
            self.assertTrue(res["ok"])
            self.assertIsNotNone(res["backup"])
            data = json.loads(hooks_path.read_text(encoding="utf-8"))
            stop_cmds = [e["command"] for e in data["hooks"]["stop"]]
            self.assertIn("echo keep", stop_cmds)
            self.assertTrue(any("timetrack_cursor/hook.py" in c for c in stop_cmds))


if __name__ == "__main__":
    unittest.main()
