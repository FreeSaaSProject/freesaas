"""Job queue shared by live channel clients. The client thread owns the session."""

from __future__ import annotations

import queue
import threading
from typing import Any, Dict, Optional


class JobClient:
    def __init__(self) -> None:
        self.jobs: "queue.Queue[Dict[str, Any]]" = queue.Queue()
        self.lock = threading.Lock()
        self.state: Dict[str, Any] = {
            "phase": "starting",
            "need_login": True,
            "need_qr": False,
            "session_ready": False,
            "allow_send": False,
            "detail": "",
            "covered": False,
        }
        self._stop = False

    def snapshot(self) -> Dict[str, Any]:
        with self.lock:
            return dict(self.state)

    def set_state(self, **fields: Any) -> None:
        with self.lock:
            self.state.update(fields)

    def stop(self) -> None:
        self._stop = True

    def submit(self, kind: str, payload: Dict[str, Any], timeout: float = 20.0) -> Dict[str, Any]:
        done = threading.Event()
        box: Dict[str, Any] = {}
        self.jobs.put({"kind": kind, "payload": payload, "done": done, "box": box})
        if not done.wait(timeout):
            return {"ok": False, "error": kind + "_timeout"}
        return box or {"ok": False, "error": kind + "_failed"}

    def submit_login(self, payload: Dict[str, Any], timeout: float = 25.0) -> Dict[str, Any]:
        return self.submit("login", payload, timeout)

    def submit_history(self, payload: Dict[str, Any], timeout: float = 55.0) -> Dict[str, Any]:
        return self.submit("history", payload, timeout)

    def submit_search(self, payload: Dict[str, Any], timeout: float = 20.0) -> Dict[str, Any]:
        return self.submit("search", payload, timeout)

    def submit_open(self, payload: Dict[str, Any], timeout: float = 55.0) -> Dict[str, Any]:
        return self.submit("open", payload, timeout)

    def submit_send(self, payload: Dict[str, Any], timeout: float = 20.0) -> Dict[str, Any]:
        return self.submit("send", payload, timeout)

    def take_job(self, timeout: float = 0.2) -> Optional[Dict[str, Any]]:
        try:
            job = self.jobs.get(timeout=timeout)
        except queue.Empty:
            return None
        return job if isinstance(job, dict) else None

    def finish(self, job: Dict[str, Any], result: Dict[str, Any]) -> None:
        job["box"].clear()
        job["box"].update(result)
        job["done"].set()
