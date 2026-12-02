"""Ephemeral HERMES_HOME for QA."""
from __future__ import annotations

import sys
import tempfile
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN))

import qa_ephemeral_home as qe  # noqa: E402


class EphemeralHomeTest(unittest.TestCase):
    def test_prepare_and_cleanup(self) -> None:
        with tempfile.TemporaryDirectory() as base:
            bp = Path(base)
            (bp / "config.yaml").write_text("model:\n  default: x\n", encoding="utf-8")
            (bp / ".env").write_text("OPENROUTER_API_KEY=sk-test\n", encoding="utf-8")
            home, td = qe.prepare_ephemeral_home(str(bp), {"allow_fallback": False, "temperature": 0.1})
            self.assertTrue(Path(home).is_dir())
            self.assertTrue((Path(home) / "config.yaml").is_file())
            cfg = (Path(home) / "config.yaml").read_text(encoding="utf-8")
            self.assertIn("FreeSaaS QA overlay", cfg)
            self.assertIn("providers: []", cfg)
            self.assertFalse((Path(home) / "state.db").exists())
            qe.cleanup_ephemeral_home(td)
            self.assertFalse(Path(td).exists())


if __name__ == "__main__":
    unittest.main()