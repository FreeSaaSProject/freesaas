"""Hermes CLI output parsers + probe degradation (no real Hermes needed)."""
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
REPO = PLUGIN.parent.parent.parent
sys.path.insert(0, str(PLUGIN))
sys.path.insert(0, str(REPO))

import worker  # noqa: E402

STATUS_OUT = """
┌─────────────────────────────────────────────────────────┐
│                 ☤ Hermes Agent Status                  │
└─────────────────────────────────────────────────────────┘

  Model:        kimi-for-coding
  Provider:     Kimi / Kimi Coding Plan
  Providers:    Kimi / Kimi Coding Plan
  Gateway:      ✓ running
  Platforms:    none configured
  Jobs:         0
"""

MCP_LIST_OUT = """
  MCP Servers:

  Name             Transport                      Tools        Status
  ──────────────── ────────────────────────────── ──────────── ──────────
  freesaas         https://freesaas.example.tld   all          ✓ enabled
  other-mcp        https://example.invalid/mcp    all          ✗ disabled
"""

MCP_TEST_OK = """
  Testing 'freesaas'...
  Transport: HTTP → https://freesaas.example.tld/llm/mcp
    Authorization: ***
  ✓ Connected (2310ms)
  ✓ Tools discovered: 80
"""


class ParseTests(unittest.TestCase):
    def test_version(self) -> None:
        self.assertEqual(
            worker.parse_version("Hermes Agent v0.23.5 (2026.9.24) · stable · local a428f5344f77"),
            "v0.23.5",
        )
        self.assertEqual(worker.parse_version("garbage"), "")

    def test_status_running(self) -> None:
        st = worker.parse_status(STATUS_OUT)
        self.assertEqual(st["model"], "kimi-for-coding")
        self.assertEqual(st["provider"], "Kimi / Kimi Coding Plan")
        self.assertTrue(st["gateway_running"])
        self.assertEqual(st["jobs"], "0")

    def test_status_stopped(self) -> None:
        st = worker.parse_status(STATUS_OUT.replace("✓ running", "✗ stopped"))
        self.assertFalse(st["gateway_running"])

    def test_mcp_list(self) -> None:
        self.assertIs(worker.parse_mcp_list(MCP_LIST_OUT, "freesaas"), True)
        self.assertIs(worker.parse_mcp_list(MCP_LIST_OUT, "other-mcp"), False)
        self.assertIsNone(worker.parse_mcp_list(MCP_LIST_OUT, "missing"))

    def test_mcp_test(self) -> None:
        r = worker.parse_mcp_test(MCP_TEST_OK)
        self.assertEqual(r, {"connected": True, "latency_ms": 2310, "tools": 80})
        bad = worker.parse_mcp_test("  ✗ Connection refused")
        self.assertEqual(bad, {"connected": False, "latency_ms": None, "tools": 0})

    def test_redact_masks_tokens(self) -> None:
        text = "Authorization: Bearer fsae_0123456789abcdef and key sk-example-abcdefghijklmnop"
        out = worker.redact(text)
        self.assertNotIn("fsae_0123456789abcdef", out)
        self.assertNotIn("sk-example-abcdefghijklmnop", out)


class ProbeTests(unittest.TestCase):
    def test_missing_binary_degrades_without_exception(self) -> None:
        cfg = {"hermes_bin": "/nonexistent/hermes", "hermes_home": "/tmp", "mcp_server": "freesaas"}
        res = worker.probe(cfg)
        self.assertFalse(res["ok"])
        self.assertFalse(res["hermes_found"])
        self.assertIn("/nonexistent/hermes", res["error"])


if __name__ == "__main__":
    unittest.main()
