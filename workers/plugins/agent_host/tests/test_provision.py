"""Unit tests for employee_provision and POST /employees/provision."""
from __future__ import annotations

import os
import stat
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from agent_push import AgentApi, StateStore  # noqa: E402
from employee_provision import load_auto_employees, provision_employee, validate_provision  # noqa: E402


class ProvisionTest(unittest.TestCase):
    def test_validate_rejects_bad_inputs(self) -> None:
        self.assertEqual(validate_provision({"v": 2, "uid": "ai-1"})[1], "bad_version")
        self.assertEqual(validate_provision({"v": 1, "uid": "../evil"})[1], "bad_uid")
        self.assertEqual(validate_provision({"v": 1, "uid": "ai-1", "runtime_token": "plain"})[1], "bad_runtime_token")
        self.assertEqual(validate_provision({"v": 1, "uid": "ai-1", "mcp_url": "ftp://x"})[1], "bad_mcp_url")
        self.assertEqual(
            validate_provision({"v": 1, "uid": "ai-1", "llm_env": {"bad-key": "1"}})[1],
            "bad_llm_env_key",
        )
        req, err = validate_provision(
            {
                "v": 1,
                "uid": "ai-mikhail01",
                "name": "Mikhail",
                "runtime_token": "fsae_1234567890abcdef",
                "mcp_url": "https://admin.freesaas.ru/llm/mcp",
                "llm_env": {"OPENROUTER_API_KEY": "sk-or-v1-test1234"},
            }
        )
        self.assertEqual(err, "")
        self.assertIsNotNone(req)

    def test_provision_clones_template_patches_env_and_hot_reloads(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            base = Path(td)
            tpl = base / "tpl"
            tpl.mkdir()
            (tpl / "hermes-agent").mkdir()
            (tpl / ".env").write_text("KEEP_ME=1\nFREESAAS_EMPLOYEE_TOKEN=fsae_oldtoken0000\n", encoding="utf-8")
            (tpl / "config.yaml").write_text(
                "mcp_servers:\n  freesaas:\n    url: \"https://old.example/llm/mcp\"\n",
                encoding="utf-8",
            )
            emp_root = base / "employees"
            state_path = base / "push" / "state.json"
            store = StateStore(state_path)

            cfg = {
                "hermes_home": str(tpl),
                "mcp_server": "freesaas",
                "push": {
                    "enabled": True,
                    "transport": "cli",
                    "template_home": str(tpl),
                    "employees_root": str(emp_root),
                    "employees": {},
                },
            }
            api = AgentApi(cfg, store, version="0.2.1", log=lambda *a, **k: None)
            self.assertEqual(api.status()["employees"], [])

            res = api.provision(
                {
                    "v": 1,
                    "uid": "ai-mikhail01",
                    "name": "Mikhail Volkov",
                    "runtime_token": "fsae_abcdef1234567890",
                    "mcp_url": "https://admin.freesaas.ru/llm/mcp",
                    "llm_env": {"OPENROUTER_API_KEY": "sk-or-v1-secret999"},
                }
            )
            self.assertTrue(res["ok"])
            self.assertTrue(res["created"])
            self.assertTrue(res["mcp_url_updated"])
            self.assertNotIn("fsae_abcdef1234567890", str(res))
            self.assertNotIn("sk-or-v1-secret999", str(res))

            target = Path(res["hermes_home"])
            self.assertTrue((target / "hermes-agent").is_symlink())
            env_text = (target / ".env").read_text(encoding="utf-8")
            self.assertIn("KEEP_ME=1", env_text)
            self.assertIn("FREESAAS_EMPLOYEE_TOKEN=fsae_abcdef1234567890", env_text)
            self.assertIn("OPENROUTER_API_KEY=sk-or-v1-secret999", env_text)
            mode = stat.S_IMODE(os.stat(target / ".env").st_mode)
            self.assertEqual(mode, 0o600)

            cfg_text = (target / "config.yaml").read_text(encoding="utf-8")
            self.assertIn('url: "https://admin.freesaas.ru/llm/mcp"', cfg_text)

            # Hot-reloaded without restart:
            self.assertIn("ai-mikhail01", api.status()["employees"])
            auto = load_auto_employees(api.auto_map_path)
            self.assertEqual(auto["ai-mikhail01"]["hermes_home"], str(target))


if __name__ == "__main__":
    unittest.main()
