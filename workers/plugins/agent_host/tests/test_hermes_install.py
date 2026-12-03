"""Install-root gate + update_paused detection."""
from __future__ import annotations

import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN))

import hermes_install as hi  # noqa: E402


class HermesInstallTest(unittest.TestCase):
    def test_resolve_follows_symlink(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            base = Path(td)
            real = base / "ivan" / "hermes-agent"
            real.mkdir(parents=True)
            anna = base / "anna"
            anna.mkdir()
            (anna / "hermes-agent").symlink_to(real)
            self.assertEqual(hi.resolve_install_root(str(anna)), str(real.resolve()))

    def test_gate_serializes_per_install(self) -> None:
        gate = hi.InstallSlotGate(max_per_install=1)
        order: list[str] = []

        def worker(name: str) -> None:
            ok, _ = gate.acquire("rootA", timeout_sec=2.0)
            self.assertTrue(ok)
            order.append(name + ":in")
            time.sleep(0.05)
            order.append(name + ":out")
            gate.release("rootA")

        t1 = threading.Thread(target=worker, args=("a",))
        t2 = threading.Thread(target=worker, args=("b",))
        t1.start()
        t2.start()
        t1.join(timeout=3)
        t2.join(timeout=3)
        self.assertEqual(len(order), 4)
        # Second cannot enter until first exits.
        self.assertTrue(order.index("a:out") < order.index("b:in") or order.index("b:out") < order.index("a:in"))

    def test_reclaim_dead_lock(self) -> None:
        with tempfile.TemporaryDirectory() as td:
            git = Path(td) / ".git"
            git.mkdir()
            lock = git / "hermes-update.lock"
            lock.write_text("999999\n1\nct:1.000\n", encoding="utf-8")
            cleared = hi.reclaim_dead_update_locks(td)
            self.assertTrue(cleared)
            self.assertFalse(lock.exists())

    def test_update_paused_detect(self) -> None:
        self.assertTrue(hi.is_update_paused_output("Error: Gateway draining: update_paused"))
        self.assertTrue(hi.is_update_paused_output("an update is still running; wait"))
        self.assertFalse(hi.is_update_paused_output("model 429 quota"))


if __name__ == "__main__":
    unittest.main()
