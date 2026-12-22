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
        self.assertEqual(
            ur.outcome_from_exit(1, "Error: Gateway draining: update_paused")[1],
            "infra_update_paused",
        )
        long_out = ("install noise\n" * 40) + "Your task is complete.\n"
        _o, _c, summary = ur.outcome_from_exit(2, long_out)
        self.assertIn("Your task is complete", summary)
        self.assertTrue(summary.endswith("Your task is complete.\n") or "Your task is complete" in summary[-40:])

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
                        "estimated_cost_usd": 0.0123,
                        "cost_status": "estimated",
                        "cost_source": "pricing-table",
                    }
                ),
                encoding="utf-8",
            )
            u = ur.parse_usage_file(p)
            self.assertEqual(u["api_calls"], 7)
            self.assertEqual(u["api_calls_error"], 3)
            self.assertEqual(u["input_tokens"], 100)
            self.assertEqual(u["cache_read_tokens"], 500)
            self.assertAlmostEqual(float(u["cost_usd"]), 0.0123)
            self.assertEqual(u["cost_status"], "estimated")
            self.assertIn("local-abc", u["idempotency_key"])

    def test_parse_usage_file_splits_cached_prompt(self) -> None:
        """Real Hermes oneshot file: total == input + output, cache_read ⊂ input → store uncached input."""
        with tempfile.TemporaryDirectory() as td:
            p = Path(td) / "u.json"
            p.write_text(
                json.dumps(
                    {
                        "input_tokens": 82523,
                        "output_tokens": 983,
                        "cache_read_tokens": 65966,
                        "cache_write_tokens": 0,
                        "total_tokens": 83506,
                        "api_calls": 5,
                    }
                ),
                encoding="utf-8",
            )
            u = ur.parse_usage_file(p)
            self.assertEqual(u["input_tokens"], 16557)  # == state.db session_model_usage.input_tokens
            self.assertEqual(u["cache_read_tokens"], 65966)

    def test_usage_from_hermes_home_since(self) -> None:
        import sqlite3

        with tempfile.TemporaryDirectory() as td:
            con = sqlite3.connect(str(Path(td) / "state.db"))
            con.execute(
                "CREATE TABLE session_model_usage (session_id, model, billing_provider, api_call_count,"
                " input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, reasoning_tokens,"
                " estimated_cost_usd, actual_cost_usd, cost_status, cost_source, first_seen, last_seen)"
            )
            con.execute("INSERT INTO session_model_usage VALUES ('old','m','p',1,10,1,0,0,0,0,0,'','',100,100)")
            con.execute("INSERT INTO session_model_usage VALUES ('new','m','p',5,16557,983,65966,0,658,0,0,'','',1000,1050)")
            con.commit()
            con.close()
            self.assertEqual(ur.usage_from_hermes_home(td, since=900)["session_id"], "new")
            self.assertEqual(ur.usage_from_hermes_home(td, since=900)["input_tokens"], 16557)
            self.assertEqual(ur.usage_from_hermes_home(td, since=2000), {})  # run wrote nothing


class ValidateTaskInferenceTest(unittest.TestCase):
    def test_validate_passes_inference(self) -> None:
        import agent_push as ap  # noqa: WPS433

        body = {
            "v": 1,
            "employee": {"id": 1, "uid": "ai-testuid0001", "name": "T"},
            "task": {
                "id": 42,
                "title": "t",
                "source": "qa_sandbox",
                "lease_id": "abcdef12",
                "lease_expires_at": 1,
                "attempts": 1,
            },
            "prompt": "hello",
            "inference": {"provider": "openrouter", "model": "x/y", "reasoning_effort": "low"},
            "qa": {"session_id": 9, "ephemeral_home": True},
        }
        task, why = ap.validate_task(body)
        self.assertEqual(why, "")
        assert task is not None
        self.assertEqual(task["inference"]["model"], "x/y")
        self.assertTrue(task["qa"]["ephemeral_home"])


class ModelMatchTest(unittest.TestCase):
    def test_enforce_mismatch_when_fallback_forbidden(self) -> None:
        u = ur.enforce_model_match(
            {
                "requested_provider": "openrouter",
                "requested_model": "openai/gpt-oss-20b",
                "provider": "kimi-coding",
                "model": "kimi-for-coding",
                "allow_fallback": False,
                "outcome": "completed",
                "api_calls": 12,
            }
        )
        self.assertEqual(u["outcome"], "error")
        self.assertEqual(u["error_class"], "model_mismatch")
        self.assertTrue(u.get("model_mismatch"))

    def test_enforce_ok_when_matches(self) -> None:
        u = ur.enforce_model_match(
            {
                "requested_provider": "openrouter",
                "requested_model": "openai/gpt-oss-20b",
                "provider": "openrouter",
                "model": "openai/gpt-oss-20b",
                "allow_fallback": False,
                "outcome": "completed",
            }
        )
        self.assertEqual(u["outcome"], "completed")
        self.assertNotEqual(u.get("error_class"), "model_mismatch")

    def test_no_enforce_when_fallback_allowed(self) -> None:
        u = ur.enforce_model_match(
            {
                "requested_provider": "openrouter",
                "requested_model": "openai/gpt-oss-20b",
                "provider": "kimi-coding",
                "model": "kimi-for-coding",
                "allow_fallback": True,
                "outcome": "completed",
            }
        )
        self.assertEqual(u["outcome"], "completed")


if __name__ == "__main__":
    unittest.main()
