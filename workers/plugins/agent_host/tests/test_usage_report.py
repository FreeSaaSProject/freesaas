"""usage_report helpers: outcome mapping and usage-file parse."""
from __future__ import annotations

import json
import sys
import tempfile
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN))

import usage_report as ur  # noqa: E402


class UsageReportTest(unittest.TestCase):
    def test_outcome_from_exit(self) -> None:
        self.assertEqual(ur.outcome_from_exit(0)[0], "completed")
        self.assertEqual(ur.outcome_from_exit(124)[0], "timeout")
        self.assertEqual(ur.outcome_from_exit(2, "HTTP 429 exceeded_current_quota")[0], "quota_exhausted")
        self.assertEqual(ur.outcome_from_exit(1, "boom")[0], "process_exit")

    def test_parse_usage_file(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            p = Path(td) / "u.json"
            p.write_text(
                json.dumps(
                    {
                        "session_id": "local-abc",
                        "provider": "kimi-coding",
                        "model": "kimi-for-coding",
                        "api_calls": 7,
                        "api_calls_error": 3,
                        "input_tokens": 100,
                        "output_tokens": 20,
                        "cache_read_tokens": 500,
                        "reasoning_tokens": 9,
                    }
                ),
                encoding="utf-8",
            )
            u = ur.parse_usage_file(p)
            self.assertEqual(u["api_calls"], 7)
            self.assertEqual(u["api_calls_error"], 3)
            self.assertEqual(u["input_tokens"], 100)
            self.assertEqual(u["cache_read_tokens"], 500)
            self.assertIn("local-abc", u["idempotency_key"])


if __name__ == "__main__":
    unittest.main()
