#!/usr/bin/env python3
"""Embeddings of the memory module behind the host gateway: POST /v1/llm/jobs {op: "embed"} answers in the same request.

Runs its own `ollama serve` (own port and model folder), so another Ollama of this machine is never touched.
Passive: never contacts FreeSaaS. Texts are not stored and never logged.
"""
from __future__ import annotations

import base64
import json
import logging
import os
import signal
import struct
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

ROOT = Path(__file__).resolve().parent
REPO = ROOT.parents[2]
if str(REPO) not in sys.path:
    sys.path.insert(0, str(REPO))

from workers.core.gateway import local_api  # noqa: E402
from workers.core.status import StatusWriter  # noqa: E402

log = logging.getLogger("llm")
MAX_ACTIVE = 4
MAX_TEXTS = 64
MAX_CHARS = 20000


class LlmError(Exception):
    """Code for the caller."""


class Ollama:
    def __init__(self, cfg: Dict[str, Any]):
        self.bin = str(self._path(cfg.get("ollama_bin") or "ollama/ollama"))
        self.models_dir = self._path(cfg.get("models_dir") or "models")
        self.port = int(cfg.get("ollama_port") or 11435)
        self.keep_alive = str(cfg.get("keep_alive") or "30m")
        self.models = [str(m) for m in (cfg.get("embed_models") or ["qwen3-embedding:0.6b"])]
        self.proc: Optional[subprocess.Popen] = None
        self.ready: List[str] = []
        self.error = "starting"

    @staticmethod
    def _path(raw: Any) -> Path:
        p = Path(str(raw)).expanduser()
        return p if p.is_absolute() else ROOT / p

    def call(self, path: str, payload: Optional[Dict[str, Any]] = None, timeout: float = 55.0) -> Dict[str, Any]:
        data = json.dumps(payload).encode("utf-8") if payload is not None else None
        req = urllib.request.Request(f"http://127.0.0.1:{self.port}{path}", data=data, headers={"Content-Type": "application/json"})
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return json.loads(r.read().decode("utf-8"))

    def alive(self) -> bool:
        try:
            self.call("/api/version", timeout=2)
            return True
        except (OSError, ValueError):
            return False

    def keep(self) -> None:
        """Server is up and every model is on disk. Called in a loop; downloads happen here, not in a request."""
        try:
            if not self.alive():
                self.ready = []
                self._start()
            have = {str(m.get("name")) for m in self.call("/api/tags", timeout=5).get("models") or []}
            for m in self.models:
                if m not in have:
                    self.error = f"downloading {m}"
                    log.info("downloading model %s", m)
                    self.call("/api/pull", {"model": m, "stream": False}, timeout=3600)
                    log.info("model %s is ready", m)
            self.ready = list(self.models)
            self.error = ""
        except (OSError, ValueError, LlmError) as e:
            self.ready = []
            self.error = str(e)[:200]
            log.warning("ollama: %s", self.error)

    def _start(self) -> None:
        if not os.access(self.bin, os.X_OK):
            raise LlmError(f"no ollama binary at {self.bin}, see README.md")
        if self.proc is not None and self.proc.poll() is None:
            self.proc.kill()
            self.proc.wait()
        self.models_dir.mkdir(parents=True, exist_ok=True)
        env = dict(os.environ, OLLAMA_HOST=f"127.0.0.1:{self.port}", OLLAMA_MODELS=str(self.models_dir), OLLAMA_MAX_LOADED_MODELS="1", OLLAMA_NO_CLOUD="1")
        # Its own log is dropped: it may quote requests.
        self.proc = subprocess.Popen([self.bin, "serve"], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(40):
            if self.alive():
                log.info("ollama started on 127.0.0.1:%d", self.port)
                return
            time.sleep(0.5)
        raise LlmError("ollama does not start")

    def stop(self) -> None:
        if self.proc is not None and self.proc.poll() is None:
            self.proc.terminate()
            try:
                self.proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                self.proc.kill()

    def embed(self, model: str, texts: List[str]) -> List[List[float]]:
        try:
            out = self.call("/api/embed", {"model": model, "input": texts, "truncate": True, "keep_alive": self.keep_alive}).get("embeddings")
        except urllib.error.HTTPError as e:
            raise LlmError(f"model_http_{e.code}")
        except (OSError, ValueError):
            raise LlmError("model_unavailable")
        if not isinstance(out, list) or len(out) != len(texts):
            raise LlmError("bad_answer")
        return out


class Api:
    def __init__(self, ollama: Any, version: str):
        self.ollama = ollama
        self.version = version
        self.active = 0
        self.done = 0
        self.failed = 0
        self.texts = 0
        self.lock = threading.Lock()

    def status(self) -> Dict[str, Any]:
        return {"ok": self.ollama.error == "", "version": self.version, "models": self.ollama.ready, "error": self.ollama.error, "active": self.active, "capacity": MAX_ACTIVE, "done": self.done, "failed": self.failed, "texts": self.texts}

    def handle(self, req: Any) -> Tuple[int, Dict[str, Any]]:
        if req.method == "GET" and req.path == "/status":
            return 200, self.status()
        if req.method != "POST" or req.path != "/jobs":
            return 404, {"ok": False, "error": "not_found"}
        d = req.json()
        if not isinstance(d, dict) or d.get("op") != "embed":
            return 400, {"ok": False, "error": "bad_op"}
        model, texts = str(d.get("model") or ""), d.get("texts")
        if not isinstance(texts, list) or not 0 < len(texts) <= MAX_TEXTS or not all(isinstance(t, str) and t and len(t) <= MAX_CHARS for t in texts):
            return 400, {"ok": False, "error": "bad_texts"}
        if model not in self.ollama.ready:
            return 503, {"ok": False, "error": "model_not_ready"}
        with self.lock:
            if self.active >= MAX_ACTIVE:
                return 429, {"ok": False, "error": "busy"}
            self.active += 1
        t0 = time.monotonic()
        try:
            vecs = self.ollama.embed(model, texts)
            with self.lock:
                self.done += 1
                self.texts += len(texts)
            return 200, {"ok": True, "dim": len(vecs[0]), "vectors": [base64.b64encode(struct.pack(f"<{len(v)}f", *v)).decode("ascii") for v in vecs], "ms": int((time.monotonic() - t0) * 1000)}
        except LlmError as e:
            with self.lock:
                self.failed += 1
            log.warning("embed client=%s: %s", req.client_id, e)
            return 502, {"ok": False, "error": str(e)}
        finally:
            with self.lock:
                self.active -= 1


def main() -> int:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", handlers=[logging.StreamHandler(sys.stdout)])
    manifest = json.loads((ROOT / "plugin.json").read_text(encoding="utf-8"))
    path = ROOT / "configs" / "local.json"
    ollama = Ollama(json.loads(path.read_text(encoding="utf-8")) if path.is_file() else {})
    api = Api(ollama, str(manifest["version"]))

    def bye(*_: Any) -> None:
        ollama.stop()
        os._exit(0)

    signal.signal(signal.SIGTERM, bye)
    signal.signal(signal.SIGINT, bye)
    local_api.serve(int(manifest["local_api_port"]), api.handle, log=log.warning)
    log.info("llm API 127.0.0.1:%d (behind /v1/llm/*)", manifest["local_api_port"])
    st = StatusWriter(ROOT / "logs" / "status.json", plugin_id="llm")
    while True:
        ollama.keep()
        s = api.status()
        st.update(ok=s["ok"], llm=s)
        st.set_activity("busy" if s["active"] else "idle", s["error"] or f"texts {s['texts']}, failed {s['failed']}")
        time.sleep(10)


if __name__ == "__main__":
    raise SystemExit(main())
