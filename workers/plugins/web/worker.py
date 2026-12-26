#!/usr/bin/env python3
"""Web search and page reading behind the host gateway: POST /v1/web/jobs {op, ...} answers in the same request.

Passive: never contacts FreeSaaS, keeps no pages on disk, logs hosts and timings but not queries.
"""
from __future__ import annotations

import json
import logging
import sys
import threading
import time
from concurrent.futures import ThreadPoolExecutor, wait
from pathlib import Path
from typing import Any, Dict, List, Tuple
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parent
REPO = ROOT.parents[2]
for p in (str(ROOT), str(REPO)):
    if p not in sys.path:
        sys.path.insert(0, p)

from pages import PageError, Reader, passages  # noqa: E402
from search import SiteSearch, search  # noqa: E402
from workers.core.gateway import local_api  # noqa: E402
from workers.core.status import StatusWriter  # noqa: E402

log = logging.getLogger("web")
MAX_ACTIVE = 6
RESEARCH_SEC = 45


def site(url: str) -> str:
    """Registrable part of the host, roughly: enough to not read one site twice."""
    p = (urlsplit(url).hostname or "").split(".")
    n = 3 if len(p) > 2 and p[-2] in ("com", "co", "org", "net", "gov", "edu", "ac") and len(p[-1]) == 2 else 2
    return ".".join(p[-n:])


class Api:
    def __init__(self, cfg: Dict[str, Any], version: str):
        self.version = version
        self.reader = Reader(cfg, log.warning)
        self.sites = SiteSearch(list(cfg.get("browser_search") or []), int(cfg.get("browser_search_per_day") or 300), log.warning)
        self.active = 0
        self.done = 0
        self.failed = 0
        self.lock = threading.Lock()

    def status(self) -> Dict[str, Any]:
        r = self.reader.renderer
        return {"ok": True, "version": self.version, "render": bool(r is not None and r.ok), "sites": self.sites.state(), "active": self.active, "capacity": MAX_ACTIVE, "done": self.done, "failed": self.failed}

    def handle(self, req: Any) -> Tuple[int, Dict[str, Any]]:
        if req.method == "GET" and req.path == "/status":
            return 200, self.status()
        if req.method != "POST" or req.path != "/jobs":
            return 404, {"ok": False, "error": "not_found"}
        d = req.json()
        fn = {"search": self.search, "open": self.open, "research": self.research}.get(str(d.get("op") or "")) if isinstance(d, dict) else None
        if fn is None:
            return 400, {"ok": False, "error": "bad_op"}
        with self.lock:
            if self.active >= MAX_ACTIVE:
                return 429, {"ok": False, "error": "busy"}
            self.active += 1
        t0 = time.monotonic()
        try:
            out = fn(d)
            self.done += 1
            return 200, {"ok": True, **out, "ms": int((time.monotonic() - t0) * 1000)}
        except PageError as e:
            self.failed += 1
            return 200, {"ok": False, "error": str(e)}
        finally:
            with self.lock:
                self.active -= 1
            log.info("%s client=%s %.1fs", d.get("op"), req.client_id, time.monotonic() - t0)

    def search(self, d: Dict[str, Any]) -> Dict[str, Any]:
        q = " ".join(str(d.get("q") or "").split())[:400]
        if not q:
            raise PageError("empty_query")
        return search(self.reader, d.get("keys") if isinstance(d.get("keys"), dict) else {}, q, max(1, min(20, int(d.get("limit") or 8))), str(d.get("lang") or "ru")[:2].lower(), self.sites)

    def open(self, d: Dict[str, Any]) -> Dict[str, Any]:
        return self.reader.open(str(d.get("url") or ""))

    def research(self, d: Dict[str, Any]) -> Dict[str, Any]:
        """For every question: search, then read several different sites and return the passages about it."""
        items = [x for x in (d.get("items") or []) if isinstance(x, dict) and str(x.get("q") or "").strip()][:6]
        want = max(1, min(6, int(d.get("pages") or 4)))
        lang = str(d.get("lang") or "ru")
        end = time.monotonic() + RESEARCH_SEC
        out: List[Dict[str, Any]] = []
        # Not a `with` block: leaving it would wait for pages that are already too late.
        pool = ThreadPoolExecutor(max_workers=8)
        try:
            for it in items:
                about = str(it.get("about") or it["q"])
                row: Dict[str, Any] = {"id": it.get("id"), "sources": [], "errors": {}}
                out.append(row)
                try:
                    found = self.search({"q": it["q"], "limit": 12, "lang": lang, "keys": d.get("keys")})
                except PageError as e:
                    found = {"provider": "", "results": [], "errors": {"search": str(e)}}
                row["provider"] = found["provider"]
                row["errors"].update(found["errors"])
                seen: set = set()
                row["jobs"] = []
                # Pages named by the caller are read first.
                named = [{"url": str(u), "title": ""} for u in (it.get("urls") or [])[:want]]
                for r in named + found["results"]:
                    if site(r["url"]) in seen or len(row["jobs"]) >= want + 2:
                        continue
                    seen.add(site(r["url"]))
                    row["jobs"].append((r, about, pool.submit(self.reader.open, r["url"], 18)))
            wait([j[2] for row in out for j in row.get("jobs", [])], timeout=max(1.0, end - time.monotonic()))
            for row in out:
                for r, about, f in row.pop("jobs", []):
                    if not f.done():
                        row["errors"][site(r["url"])] = "timeout"
                    elif f.exception() is not None:
                        e = f.exception()
                        row["errors"][site(r["url"])] = str(e) if isinstance(e, PageError) else "internal"
                    elif len(row["sources"]) < want:
                        p = f.result()
                        parts = passages(p["text"], about)
                        if parts:
                            row["sources"].append({"url": p["url"], "title": p["title"] or r["title"], "passages": parts})
        finally:
            pool.shutdown(wait=False)
        return {"items": out}


def main() -> int:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", handlers=[logging.StreamHandler(sys.stdout)])
    manifest = json.loads((ROOT / "plugin.json").read_text(encoding="utf-8"))
    path = ROOT / "configs" / "local.json"
    api = Api(json.loads(path.read_text(encoding="utf-8")) if path.is_file() else {}, str(manifest["version"]))
    local_api.serve(int(manifest["local_api_port"]), api.handle, log=log.warning)
    log.info("web API 127.0.0.1:%d (behind /v1/web/*)", manifest["local_api_port"])
    st = StatusWriter(ROOT / "logs" / "status.json", plugin_id="web")
    while True:
        s = api.status()
        st.update(ok=True, web=s)
        st.set_activity("busy" if s["active"] else "idle", f"done {s['done']}, failed {s['failed']}")
        time.sleep(5)


if __name__ == "__main__":
    raise SystemExit(main())
