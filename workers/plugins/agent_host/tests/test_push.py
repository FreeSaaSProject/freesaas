"""agent_host push API: validation, signing, dedupe, transports (no real Hermes, no network)."""
from __future__ import annotations

import hashlib
import hmac
import json
import shutil
import sys
import tempfile
import unittest
from pathlib import Path
from typing import Any, Dict, List, Tuple

PLUGIN = Path(__file__).resolve().parent.parent
REPO = PLUGIN.parent.parent.parent
sys.path.insert(0, str(PLUGIN))
sys.path.insert(0, str(REPO))

import agent_push as ap  # noqa: E402
from workers.core.gateway.local_api import LocalRequest  # noqa: E402


def _body(uid: str = "ai-abc123", task_id: int = 7, lease: str = "a1b2c3d4e5f6a1b2") -> Dict[str, Any]:
    return {
        "v": 1,
        "employee": {"id": 3, "uid": uid, "name": "Анна"},
        "task": {"id": task_id, "title": "Ответ", "source": "event", "priority": 60, "lease_id": lease, "lease_expires_at": 1},
        "prompt": "Do the thing",
    }


def _req(method: str, path: str, payload: Any = None) -> LocalRequest:
    raw = json.dumps(payload).encode() if payload is not None else b""
    return LocalRequest(method=method, path=path, query={}, body=raw, scopes=["owner"])


class ValidateTest(unittest.TestCase):
    def test_ok_and_rejects(self) -> None:
        t, why = ap.validate_task(_body())
        self.assertEqual(why, "")
        self.assertEqual((t or {})["task_id"], 7)
        self.assertEqual(ap.validate_task({**_body(), "v": 2})[1], "bad_version")
        self.assertEqual(ap.validate_task(_body(uid="../x"))[1], "bad_employee")
        self.assertEqual(ap.validate_task(_body(lease="short"))[1], "bad_task")
        self.assertEqual(ap.validate_task({**_body(), "prompt": "  "})[1], "prompt_required")
        self.assertEqual(ap.validate_task({**_body(), "prompt": "x" * (ap.MAX_PROMPT_BYTES + 1)})[1], "prompt_too_large")

    def test_signature_matches_hermes_v2(self) -> None:
        body = b'{"a":1}'
        want = hmac.new(b"s3", b"1700000000." + body, hashlib.sha256).hexdigest()
        self.assertEqual(ap.webhook_signature("s3", "1700000000", body), want)

    def test_resolve_employee_and_secret(self) -> None:
        emps = {"ai-1": {"route": "r1"}, "*": {"route": "any"}}
        self.assertEqual(ap.resolve_employee(emps, "ai-1")["route"], "r1")  # type: ignore[index]
        self.assertEqual(ap.resolve_employee(emps, "ai-2")["route"], "any")  # type: ignore[index]
        self.assertIsNone(ap.resolve_employee({"ai-1": {}}, "ai-2"))
        self.assertEqual(ap.resolve_secret({"secret": " lit "}), "lit")
        self.assertEqual(ap.resolve_secret({"secret_env": "NOPE_X", "secret": "fb"}), "fb")

    def test_webhook_url_must_be_local(self) -> None:
        ap.WebhookTransport("http://127.0.0.1:8644")
        ap.WebhookTransport("http://localhost:8644/")
        with self.assertRaises(ValueError):
            ap.WebhookTransport("http://example.com:8644")
        with self.assertRaises(ValueError):
            ap.WebhookTransport("https://127.0.0.1:8644")


class ApiTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp())
        self.calls: List[Tuple[str, bytes, Dict[str, str]]] = []
        self.code = 202

        def post(url: str, body: bytes, headers: Dict[str, str], timeout: float) -> Tuple[int, str]:
            self.calls.append((url, body, headers))
            return self.code, ""

        self.post = post

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp, ignore_errors=True)

    def _api(self, employees: Any = None, enabled: bool = True) -> ap.AgentApi:
        cfg = {"push": {"enabled": enabled, "transport": "webhook",
                        "employees": employees if employees is not None else {"*": {"route": "freesaas-task", "secret": "sec"}}}}
        tr = ap.WebhookTransport("http://127.0.0.1:8644", post=self.post, now=lambda: 1700000000)
        return ap.AgentApi(cfg, ap.StateStore(self.tmp / "s.json"), version="t", transport_override=tr, log=lambda *a, **k: None)

    def test_accept_signs_and_dedupes(self) -> None:
        api = self._api()
        r = api.handle(_req("POST", "/tasks", _body()))
        self.assertEqual(r, (200, {"ok": True, "accepted": True}))
        url, raw, hdr = self.calls[0]
        self.assertEqual(url, "http://127.0.0.1:8644/webhooks/freesaas-task")
        self.assertEqual(hdr["X-Webhook-Timestamp"], "1700000000")
        self.assertEqual(hdr["X-Webhook-Signature-V2"], ap.webhook_signature("sec", "1700000000", raw))
        self.assertEqual(json.loads(raw)["prompt"], "Do the thing")
        # same lease again (FreeSaaS retry after a lost response) -> not delivered twice
        again = api.handle(_req("POST", "/tasks", _body()))[1]
        self.assertEqual((again["accepted"], again["reason"]), (False, "duplicate"))
        self.assertEqual(len(self.calls), 1)
        # new lease for the same task (after expiry) is a fresh delivery
        self.assertTrue(api.handle(_req("POST", "/tasks", _body(lease="ffffffffffffffff")))[1]["accepted"])
        self.assertEqual(len(self.calls), 2)

    def test_refusals(self) -> None:
        api = self._api(employees={"ai-other": {"route": "r", "secret": "s"}})
        self.assertEqual(api.handle(_req("POST", "/tasks", _body()))[1]["reason"], "employee_unknown")
        self.assertEqual(self._api(enabled=False).handle(_req("POST", "/tasks", _body()))[1]["reason"], "disabled")
        self.assertEqual(self._api().handle(_req("POST", "/tasks", {"v": 1}))[1]["reason"], "bad_request")
        self.assertEqual(self.calls, [])

    def test_hermes_errors_are_not_accepted(self) -> None:
        api = self._api()
        self.code = 404
        self.assertEqual(api.handle(_req("POST", "/tasks", _body()))[1]["reason"], "route_unknown")
        self.code = 0
        self.assertEqual(api.handle(_req("POST", "/tasks", _body()))[1]["reason"], "hermes_unreachable")
        self.code = 202  # a rejected delivery must not poison the dedupe: the retry goes through
        self.assertTrue(api.handle(_req("POST", "/tasks", _body()))[1]["accepted"])

    def test_missing_secret_or_route(self) -> None:
        api = self._api(employees={"*": {"route": "r"}})
        self.assertEqual(api.handle(_req("POST", "/tasks", _body()))[1]["reason"], "secret_missing")
        api = self._api(employees={"*": {"secret": "s"}})
        self.assertEqual(api.handle(_req("POST", "/tasks", _body()))[1]["reason"], "route_missing")

    def test_status_and_unknown_path(self) -> None:
        api = self._api()
        api.handle(_req("POST", "/tasks", _body()))
        st = api.handle(_req("GET", "/status"))[1]
        self.assertTrue(st["accepting"])
        self.assertEqual(st["counts"], {"delivered": 1})
        self.assertTrue(st["any_employee"])
        self.assertEqual(api.handle(_req("GET", "/nope"))[0], 404)

    def test_state_survives_restart_and_marks_running_lost(self) -> None:
        store = ap.StateStore(self.tmp / "s.json")
        store.put("u:1", {"state": "running", "accepted_at": 1, "lease_id": "x"})
        store.put("u:2", {"state": "delivered", "accepted_at": 2, "lease_id": "y"})
        again = ap.StateStore(self.tmp / "s.json")
        self.assertEqual((again.get("u:1") or {})["state"], "lost")
        self.assertEqual((again.get("u:2") or {})["state"], "delivered")


class CliTest(unittest.TestCase):
    def test_cli_spawns_with_home_and_reports_exit(self) -> None:
        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        fake_bin = tmp / "hermes"
        fake_bin.write_text("#!/bin/sh\necho done\n")
        seen: Dict[str, Any] = {}

        class P:
            returncode = 0

            def poll(self) -> Any:
                return None if not seen.get("exited") else 0

            def communicate(self, timeout: Any = None) -> Tuple[str, str]:
                seen["exited"] = True
                return "ok fsae_deadbeef", ""

        def popen(argv: List[str], **kw: Any) -> Any:
            seen["argv"], seen["env"] = argv, kw["env"]
            return P()

        tr = ap.CliTransport(str(fake_bin), ["--oneshot", "{prompt}"], "~/.hermes", 100, popen=popen)
        cfg = {"push": {"enabled": True, "transport": "cli", "employees": {"*": {"hermes_home": str(tmp / "home")}}}}
        api = ap.AgentApi(cfg, ap.StateStore(tmp / "s.json"), version="t", transport_override=tr, log=lambda *a, **k: None)
        self.assertTrue(api.accept(_body())["accepted"])
        for _ in range(100):  # the watcher thread is quick; wait for it
            rec = ap.StateStore(tmp / "s.json").get("ai-abc123:7") or {}
            if rec.get("state") == "done":
                break
            import time
            time.sleep(0.02)
        argv = seen["argv"]
        self.assertEqual(argv[0], str(fake_bin))
        self.assertIn("--oneshot", argv)
        self.assertEqual(argv[argv.index("--oneshot") + 1], "Do the thing")
        self.assertIn("--usage-file", argv)
        self.assertEqual(seen["env"]["HERMES_HOME"], str(tmp / "home"))
        self.assertEqual(rec.get("state"), "done")

    def test_cli_missing_binary_is_refused(self) -> None:
        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        tr = ap.CliTransport(str(tmp / "nope"), [], "~/.hermes", 100)
        cfg = {"push": {"enabled": True, "transport": "cli", "employees": {"*": {}}}}
        api = ap.AgentApi(cfg, ap.StateStore(tmp / "s.json"), version="t", transport_override=tr, log=lambda *a, **k: None)
        self.assertEqual(api.accept(_body())["reason"], "hermes_missing")

    def test_cli_stall_kills_hung_oneshot(self) -> None:
        """Zombie oneshot: alive, no usage progress → stall kill (exit 124)."""
        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        fake_bin = tmp / "hermes"
        fake_bin.write_text("#!/bin/sh\necho never\n")
        seen: Dict[str, Any] = {"kills": 0}

        class Hung:
            returncode = None
            # Non-existent pid so _proc_tree_busy cannot see real CPU and reset the stall clock.
            pid = 2_000_000_001

            def communicate(self, timeout: Any = None) -> Tuple[str, str]:
                import subprocess
                import time as _t

                if seen.get("killed"):
                    self.returncode = -9
                    return "stall_out", ""
                _t.sleep(min(float(timeout or 1), 0.05))
                raise subprocess.TimeoutExpired(cmd="hermes", timeout=timeout)

            def kill(self) -> None:
                seen["kills"] += 1
                seen["killed"] = True

        def popen(argv: List[str], **kw: Any) -> Any:
            seen["argv"] = argv
            return Hung()

        tr = ap.CliTransport(
            str(fake_bin),
            ["--oneshot", "{prompt}"],
            "~/.hermes",
            30,
            popen=popen,
            stall_sec=1,
        )
        exited: Dict[str, Any] = {}

        def on_exit(key: str, code: int, out: str) -> None:
            exited["code"] = code
            exited["out"] = out

        install = str(tmp / "home")
        ok, _ = tr.gate.acquire(install, timeout_sec=1.0)
        self.assertTrue(ok)
        key = "ai-abc:7"
        proc = Hung()
        with tr._lock:
            tr._procs[key] = proc
            tr._meta[key] = {
                "task_id": 7,
                "usage_path": "",
                "launch_at": __import__("time").time(),
                "infra_attempt": 0,
                "hermes_home": install,
            }
        tr._watch(key, proc, on_exit, install)
        self.assertEqual(exited.get("code"), 124)
        self.assertGreaterEqual(seen["kills"], 1)
        self.assertIn("stall_timeout", str(exited.get("out") or ""))

    def test_cli_home_activity_keeps_gateway_run_alive(self) -> None:
        """Oneshot is a thin client of the gateway: 0% CPU, empty usage-file, but agent.log keeps growing.

        Such a run must not be stall-killed (regression: every run longer than stall_sec died)."""
        import threading
        import time as _t

        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        home = tmp / "home"
        (home / "logs").mkdir(parents=True)
        log = home / "logs" / "agent.log"
        log.write_text("start\n")
        seen: Dict[str, Any] = {"kills": 0}
        started = _t.monotonic()

        class Client:
            returncode = None
            pid = 2_000_000_001

            def communicate(self, timeout: Any = None) -> Tuple[str, str]:
                import subprocess

                if seen.get("killed"):
                    self.returncode = -9
                    return "killed", ""
                if _t.monotonic() - started > 4.0:  # the agent finishes by itself after ~4s
                    self.returncode = 0
                    return "done", ""
                _t.sleep(min(float(timeout or 1), 0.05))
                raise subprocess.TimeoutExpired(cmd="hermes", timeout=timeout)

            def kill(self) -> None:
                seen["kills"] += 1
                seen["killed"] = True

        stop = threading.Event()

        def writer() -> None:
            while not stop.is_set():
                with log.open("a") as fh:
                    fh.write("API call\n")
                _t.sleep(0.3)

        th = threading.Thread(target=writer, daemon=True)
        th.start()
        self.addCleanup(stop.set)
        tr = ap.CliTransport(str(tmp / "hermes"), ["--oneshot", "{prompt}"], "~/.hermes", 30,
                             popen=lambda a, **k: Client(), stall_sec=1)
        exited: Dict[str, Any] = {}
        key = "ai-abc:8"
        proc = Client()
        install = str(home)
        ok, _ = tr.gate.acquire(install, timeout_sec=1.0)
        self.assertTrue(ok)
        with tr._lock:
            tr._procs[key] = proc
            tr._meta[key] = {"task_id": 8, "usage_path": "", "launch_at": _t.time(),
                             "infra_attempt": 0, "hermes_home": install, "home_run": install}
        tr._watch(key, proc, lambda k, c, o: exited.update(code=c, out=o), install)
        stop.set()
        self.assertEqual(seen["kills"], 0)
        self.assertEqual(exited.get("code"), 0)

if __name__ == "__main__":
    unittest.main()
