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
    def test_search_finds_person(self) -> None:
        sim = ChannelSimulator("ig", "Нина", "")
        found = sim.search("nina")
        self.assertEqual(found["people"][0]["name"], "Нина")


if __name__ == "__main__":
    unittest.main()
