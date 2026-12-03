"""Shared Hermes install root helpers: serialize oneshots, reclaim dead update locks.

Ephemeral QA HOMEs symlink the employee ``hermes-agent`` checkout. Hermes then runs
``venv_sync.prepare_launch`` under ``hermes-update.lock`` on that shared tree whenever
``venv_is_current`` is false for the temp HOME. Parallel oneshots race that lock and fail
with ``update_paused`` / ``an update is still running`` — often before any LLM call.

agent_host therefore:
  * runs at most one CLI oneshot per resolved install root (queue the rest);
  * sets ``HERMES_DISABLE_LAZY_INSTALLS=1`` on ephemeral launches so oneshot does not
    start a source-update completion on every QA HOME;
  * reclaims ``hermes-update.lock`` only when the recorded PID is dead.
"""
from __future__ import annotations

import os
import time
from pathlib import Path
from typing import Optional, Tuple


MARKER_LOCK = ".hermes-update-in-progress.lock"
CHECKOUT_LOCK = "hermes-update.lock"  # under hermes-agent/.git/


def resolve_install_root(hermes_home: str) -> str:
    """Real path of the Hermes source checkout for this HOME (shared across employees if symlinked)."""
    home = Path(os.path.expanduser(hermes_home)).resolve()
    agent = home / "hermes-agent"
    try:
        if agent.exists():
            return str(agent.resolve())
    except OSError:
        pass
    return str(home)


def reclaim_dead_update_locks(install_root: str) -> list[str]:
    """Remove checkout update locks whose owner PID is gone. Never touch a live holder."""
    cleared: list[str] = []
    root = Path(install_root)
    lock = root / ".git" / CHECKOUT_LOCK
    if _reclaim_lock_file(lock):
        cleared.append(str(lock))
    # Marker file (non-empty) under owning HOMEs is Hermes' fence; empty .lock is only a mutex.
    return cleared


def _pid_alive(pid: int) -> bool:
    if pid < 1:
        return False
    try:
        os.kill(pid, 0)
        return True
    except ProcessLookupError:
        return False
    except PermissionError:
        return True


def _reclaim_lock_file(path: Path) -> bool:
    if not path.is_file():
        return False
    try:
        raw = path.read_text(encoding="utf-8").strip().splitlines()
    except OSError:
        return False
    if not raw:
        return False
    try:
        pid = int(raw[0].strip())
    except ValueError:
        return False
    if _pid_alive(pid):
        return False
    try:
        path.unlink()
        return True
    except OSError:
        return False


class InstallSlotGate:
    """Process-local gate: at most ``max_per_install`` concurrent CLI runs per install root."""

    def __init__(self, max_per_install: int = 1) -> None:
        self.max_per_install = max(1, int(max_per_install))
        self._counts: dict[str, int] = {}
        self._waiters: dict[str, int] = {}
        import threading

        self._cv = threading.Condition()

    def active(self, install_root: str) -> int:
        with self._cv:
            return int(self._counts.get(install_root, 0))

    def waiting(self, install_root: str) -> int:
        with self._cv:
            return int(self._waiters.get(install_root, 0))

    def snapshot(self) -> dict[str, dict[str, int]]:
        with self._cv:
            keys = set(self._counts) | set(self._waiters)
            return {
                k: {"active": int(self._counts.get(k, 0)), "waiting": int(self._waiters.get(k, 0))}
                for k in sorted(keys)
            }

    def acquire(self, install_root: str, *, timeout_sec: float = 0.0) -> Tuple[bool, float]:
        """Block until a slot is free (timeout_sec=0 → try once). Returns (ok, waited_sec)."""
        key = install_root or "_"
        t0 = time.monotonic()
        with self._cv:
            self._waiters[key] = int(self._waiters.get(key, 0)) + 1
            try:
                while True:
                    cur = int(self._counts.get(key, 0))
                    if cur < self.max_per_install:
                        self._counts[key] = cur + 1
                        return True, max(0.0, time.monotonic() - t0)
                    if timeout_sec <= 0:
                        return False, max(0.0, time.monotonic() - t0)
                    remaining = timeout_sec - (time.monotonic() - t0)
                    if remaining <= 0:
                        return False, max(0.0, time.monotonic() - t0)
                    self._cv.wait(timeout=min(remaining, 1.0))
            finally:
                self._waiters[key] = max(0, int(self._waiters.get(key, 1)) - 1)

    def release(self, install_root: str) -> None:
        key = install_root or "_"
        with self._cv:
            cur = int(self._counts.get(key, 0))
            if cur <= 1:
                self._counts.pop(key, None)
            else:
                self._counts[key] = cur - 1
            self._cv.notify_all()


def is_update_paused_output(text: str) -> bool:
    low = (text or "").lower()
    return (
        "update_paused" in low
        or "an update is still running" in low
        or "gateway draining: update_paused" in low
        or "source-update completion failed" in low
    )
