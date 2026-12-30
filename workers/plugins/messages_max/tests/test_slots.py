#!/usr/bin/env python3
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PLUGIN))

from slots import clean_slot, slots_from_config  # noqa: E402


class SlotsTest(unittest.TestCase):
    def test_legacy_config_becomes_default_slot(self) -> None:
        rows = slots_from_config({"token": "fsmg_x", "allow_send": True}, PLUGIN)
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]["id"], "default")
        self.assertTrue(rows[0]["allow_send"])
        self.assertEqual(rows[0]["profile"], PLUGIN / "logs" / "max-profile")

    def test_two_slots_keep_separate_profiles(self) -> None:
        rows = slots_from_config(
            {
                "slots": [
                    {"id": "Owner", "token": "fsmg_a", "allow_send": True},
                    {"id": "manager-2", "token": "fsmg_b"},
                    {"id": "bad id", "token": "fsmg_c"},
                ]
            },
            PLUGIN,
        )
        self.assertEqual([row["id"] for row in rows], ["owner", "manager-2"])
        self.assertEqual(rows[0]["profile"], PLUGIN / "logs" / "slots" / "owner" / "max-profile")
        self.assertEqual(rows[1]["profile"], PLUGIN / "logs" / "slots" / "manager-2" / "max-profile")
        self.assertEqual(clean_slot("Nope!"), "")


if __name__ == "__main__":
    unittest.main()
