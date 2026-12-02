"""Ephemeral HERMES_HOME: model rewrite + cleanup."""
from __future__ import annotations

import sys
import tempfile
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN))

import qa_ephemeral_home as qe  # noqa: E402


class QaEphemeralHomeTest(unittest.TestCase):
    def test_prepare_rewrites_model_and_max_turns(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            bp = Path(td) / "base"
            bp.mkdir()
            (bp / ".env").write_text("KIMI_API_KEY=x\nOPENROUTER_API_KEY=y\n", encoding="utf-8")
            (bp / "config.yaml").write_text(
                "model:\n  default: kimi-for-coding\n  provider: kimi-coding\n"
                "agent:\n  max_turns: 500\n"
                "tool_loop_guardrails:\n  hard_stop_enabled: false\n",
                encoding="utf-8",
            )
            home, eph = qe.prepare_ephemeral_home(
                str(bp),
                {
                    "provider": "openrouter",
                    "model": "openai/gpt-oss-20b",
                    "allow_fallback": False,
                    "max_tool_iterations": 8,
                    "temperature": 0.1,
                },
            )
            try:
                text = Path(home, "config.yaml").read_text(encoding="utf-8")
                self.assertIn("default: openai/gpt-oss-20b", text)
                self.assertIn("provider: openrouter", text)
                self.assertNotIn("default: kimi-for-coding", text)
                self.assertIn("max_turns: 8", text)
                self.assertIn("fallback:", text)
                self.assertIn("providers: []", text)
                self.assertIn("temperature: 0.1", text)
                self.assertEqual(text.count("\ntool_loop_guardrails:"), 1)
                self.assertEqual(text.count("\nfallback:"), 1)
                self.assertIn("hard_stop_enabled: true", text)
                self.assertNotIn("hard_stop_enabled: false", text)
            finally:
                ok, why = qe.verify_inference_config(
                    home, model="openai/gpt-oss-20b", provider="openrouter"
                )
                self.assertTrue(ok, why)
                qe.cleanup_ephemeral_home(eph)
            self.assertFalse(Path(eph).exists())

    def test_cleanup_ignores_foreign_dirs(self) -> None:
        with tempfile.TemporaryDirectory(prefix="not-hermes-") as td:
            qe.cleanup_ephemeral_home(td)
            self.assertTrue(Path(td).is_dir())


if __name__ == "__main__":
    unittest.main()
