#!/usr/bin/env python3
from __future__ import annotations

import sys
import unittest
import urllib.request
from pathlib import Path

PLUGIN = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(PLUGIN))

from login_window import serve  # noqa: E402
from simulator import MaxSimulator  # noqa: E402


class SimulatorTest(unittest.TestCase):
    def test_snapshot_has_kinds_and_both_directions(self) -> None:
        sim = MaxSimulator()
        kinds = {chat["kind"] for chat in sim.snapshot()}
        self.assertEqual(kinds, {"direct", "group", "bot", "channel"})
        anna = sim.chats["max-anna"]["messages"]
        self.assertTrue(any(m["direction"] == "in" for m in anna))
        self.assertTrue(any(m["direction"] == "out" for m in anna))

    def test_channel_rejects_send(self) -> None:
        sim = MaxSimulator()
        with self.assertRaises(PermissionError):
            sim.send("max-news", "no", "", "op1")

    def test_lost_ack_still_stores_outgoing(self) -> None:
        sim = MaxSimulator()
        sim.fail_next_ack = True
        ack = sim.send("max-anna", "hello", "max-anna-1", "op-lost")
        self.assertTrue(ack.get("lost"))
        self.assertEqual(ack.get("provider_msg_id"), "")
        self.assertTrue(any(m.get("client_cid") == "op-lost" for m in sim.chats["max-anna"]["messages"]))

    def test_search_finds_a_person_without_a_chat(self) -> None:
        sim = MaxSimulator()
        found = sim.search("Нина")
        peers = [row["peer_ext"] for row in found["people"]]
        self.assertIn("nina", peers)
        self.assertNotIn("max-nina", sim.chats)
        opened = sim.open_dialog("nina")
        self.assertTrue(opened["ok"])
        self.assertFalse(opened["existed"])
        self.assertEqual(opened["chat_ext"], "max-nina")
        self.assertIn("max-nina", sim.chats)

    def test_reaction_and_older_page(self) -> None:
        sim = MaxSimulator()
        sim.react("max-anna", "max-anna-1", "+")
        self.assertEqual(sim.chats["max-anna"]["messages"][0]["reactions"][0]["emoji"], "+")
        older = sim.older_page("max-anna")
        self.assertEqual(older[0]["ext_id"], "max-anna-old")

    def test_local_login_page(self) -> None:
        httpd, url = serve()
        try:
            with urllib.request.urlopen(url, timeout=5) as resp:
                body = resp.read().decode("utf-8")
            self.assertIn("Test sign-in", body)
            self.assertNotIn("web.max.ru", body)
        finally:
            httpd.shutdown()
            httpd.server_close()


if __name__ == "__main__":
    unittest.main()
