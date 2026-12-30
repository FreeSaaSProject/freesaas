#!/usr/bin/env python3
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parents[1]
REPO = PLUGIN.parents[2]
sys.path.insert(0, str(PLUGIN))
sys.path.insert(0, str(REPO))

from worker import use_web  # noqa: E402
from workers.core.channel_farm import slots_from_config  # noqa: E402
from workers.core.channel_sim import ChannelSimulator  # noqa: E402


class FarmTest(unittest.TestCase):
    def test_legacy_token_becomes_default_slot(self) -> None:
        rows = slots_from_config({"token": "fsmg_x", "allow_send": False}, PLUGIN, "td-profile")
        self.assertEqual(rows[0]["id"], "default")
        self.assertTrue(str(rows[0]["profile"]).endswith("logs/td-profile"))

    def test_named_slot_has_own_profile(self) -> None:
        rows = slots_from_config(
            {"slots": [{"id": "owner", "token": "fsmg_x", "allow_send": False}]},
            PLUGIN,
            "td-profile",
        )
        self.assertEqual(rows[0]["id"], "owner")
        self.assertIn("logs/slots/owner/td-profile", str(rows[0]["profile"]))

    def test_search_and_open_do_not_send(self) -> None:
        sim = ChannelSimulator("tg", "Нина", "70001112233", "nina")
        found = sim.search("Нина")
        self.assertEqual(found["people"][0]["peer_ext"], "tg-nina")
        self.assertNotIn("tg-nina-chat", sim.chats)
        opened = sim.open_dialog("tg-nina")
        self.assertTrue(opened["ok"])
        self.assertEqual(opened["phone"], "70001112233")
        self.assertEqual(sim.chats["tg-nina-chat"]["messages"], [])

    def test_web_is_default_without_api_keys(self) -> None:
        self.assertTrue(use_web({}))
        self.assertTrue(use_web({"transport": "web", "api_id": 1, "api_hash": "x"}))
        self.assertFalse(use_web({"transport": "tdlib"}))
        self.assertFalse(use_web({"api_id": 12, "api_hash": "abc"}))

    def test_login_accepts_code(self) -> None:
        sim = ChannelSimulator("tg", "Нина", "70001112233", "nina")
        first = sim.login({"phone": "7000", "code": ""})
        self.assertTrue(first.get("need_code"))
        done = sim.login({"phone": "7000", "code": "12345"})
        self.assertTrue(done.get("session_ready"))


if __name__ == "__main__":
    unittest.main()
