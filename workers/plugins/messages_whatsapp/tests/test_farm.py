#!/usr/bin/env python3
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parents[1]
REPO = PLUGIN.parents[2]
sys.path.insert(0, str(REPO))

from workers.core.channel_sim import ChannelSimulator  # noqa: E402


class FarmTest(unittest.TestCase):
    def test_open_keeps_phone(self) -> None:
        sim = ChannelSimulator("wa", "Нина", "70001112233")
        opened = sim.open_dialog("wa-nina")
        self.assertEqual(opened["phone"], "70001112233")
        self.assertEqual(opened["chat_ext"], "wa-nina-chat")

    def test_send_stays_in_simulator(self) -> None:
        sim = ChannelSimulator("wa", "Нина", "70001112233")
        ack = sim.send("wa-anna", "ok", "", "op1")
        self.assertTrue(ack["provider_msg_id"])


if __name__ == "__main__":
    unittest.main()
