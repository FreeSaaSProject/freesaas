#!/usr/bin/env python3
from __future__ import annotations

import sys
import tempfile
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PLUGIN))

from group_batch import FLUSH_SECONDS, GroupBatch  # noqa: E402


def chat(message_id: str, text: str = "hello") -> dict:
    return {
        "ext_id": "g1",
        "kind": "group",
        "title": "Смена",
        "messages": [{"ext_id": message_id, "text": text, "sender_name": "Борис"}],
    }


class GroupBatchTest(unittest.TestCase):
    def test_messages_wait_for_the_window(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            batch = GroupBatch(Path(tmp) / "group-buffer.json")
            batch.add(chat("m1"))
            batch.add(chat("m2"))
            batch.add(chat("m1", "again"))
            self.assertEqual(batch.pending(), 2)
            self.assertFalse(batch.due(batch.due_at - 1))
            self.assertTrue(batch.due(batch.due_at))
            self.assertGreaterEqual(batch.due_at, FLUSH_SECONDS - 1)
            rows = batch.take()
            self.assertEqual(len(rows), 1)
            self.assertEqual([item["ext_id"] for item in rows[0]["messages"]], ["m1", "m2"])
            self.assertEqual(batch.pending(), 0)
            self.assertFalse(batch.due())

    def test_failed_post_is_kept(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "group-buffer.json"
            batch = GroupBatch(path)
            batch.add(chat("m1"))
            rows = batch.take()
            batch.restore(rows)
            self.assertEqual(batch.pending(), 1)
            again = GroupBatch(path)
            self.assertEqual(again.pending(), 1)
            self.assertTrue(again.due())


if __name__ == "__main__":
    unittest.main()
