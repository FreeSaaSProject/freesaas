"""Fetch one public page and turn it into text."""
from __future__ import annotations

import gzip
import http.client
import io
import math
import queue
import re
import ssl
import threading
import time
import zlib
from typing import Any, Callable, Dict, List, Optional, Tuple
from urllib.parse import urljoin, urlsplit, urlunsplit, quote
from urllib.robotparser import RobotFileParser

import certifi

from netguard import Blocked, GuardProxy, connect

# Named honestly: a site can recognise and refuse this reader in robots.txt.
AGENT = "FreeSaaSWeb"
USER_AGENT = "Mozilla/5.0 (compatible; FreeSaaSWeb/0.1; +https://freesaas.ru)"
MAX_BYTES = 6 * 1024 * 1024
MAX_TEXT = 200_000
MAX_REDIRECTS = 5
ROBOTS_TTL = 6 * 3600
# Less text than this usually means the page is drawn by JavaScript.
THIN_TEXT = 400

_ctx = ssl.create_default_context(cafile=certifi.where())


class PageError(Exception):
    pass


def clean_url(url: str) -> str:
    url = url.strip()
    if len(url) > 2048 or re.search(r"\s", url):
        raise PageError("bad_url")
    u = urlsplit(url)
    if u.scheme not in ("http", "https") or not u.hostname or u.username or u.password:
        raise PageError("bad_url")
    try:
        host = u.hostname.encode("idna").decode("ascii")
        port = u.port
    except (UnicodeError, ValueError):
        raise PageError("bad_url") from None
    netloc = host if port is None else f"{host}:{port}"
    return urlunsplit((u.scheme, netloc, quote(u.path or "/", safe="/%:@!$&'()*+,;=~-._"), quote(u.query, safe="/%:@!$&'()*+,;=~-._?[]"), ""))


class _Http(http.client.HTTPConnection):
    def __init__(self, host: str, port: int, tls: bool, timeout: float):
        super().__init__(host, port, timeout=timeout)
        self._tls = tls

    def connect(self) -> None:
        sock = connect(self.host, self.port, self.timeout)
        self.sock = _ctx.wrap_socket(sock, server_hostname=self.host) if self._tls else sock


def _inflate(raw: bytes, enc: str) -> bytes:
    if enc not in ("gzip", "deflate"):
        return raw
    d = zlib.decompressobj(47 if enc == "gzip" else 15)
    try:
        # The cap also stops a decompression bomb.
        return d.decompress(raw, MAX_BYTES)
    except zlib.error:
        if enc == "deflate":
            return zlib.decompressobj(-15).decompress(raw, MAX_BYTES)
        raise PageError("bad_encoding") from None


def get(url: str, *, timeout: float = 12, headers: Optional[Dict[str, str]] = None, data: Optional[bytes] = None, check: Optional[Callable[[str], None]] = None) -> Tuple[str, int, str, bytes]:
    """→ (final url, status, content type, body). Every redirect is checked again."""
    end = time.monotonic() + timeout
    for _ in range(MAX_REDIRECTS + 1):
        url = clean_url(url)
        if check is not None:
            check(url)
        u = urlsplit(url)
        tls = u.scheme == "https"
        conn = _Http(str(u.hostname), u.port or (443 if tls else 80), tls, max(1.0, min(8.0, end - time.monotonic())))
        try:
            hdr = {"User-Agent": USER_AGENT, "Accept": "text/html,application/xhtml+xml,application/pdf,text/plain,application/json;q=0.9,*/*;q=0.5", "Accept-Language": "ru,en;q=0.8", "Accept-Encoding": "gzip, deflate"}
            hdr.update(headers or {})
            conn.request("GET" if data is None else "POST", (u.path or "/") + ("?" + u.query if u.query else ""), body=data, headers=hdr)
            r = conn.getresponse()
            loc = r.getheader("Location")
            if r.status in (301, 302, 303, 307, 308) and loc:
                url, data = urljoin(url, loc), None
                continue
            buf = io.BytesIO()
            while True:
                if time.monotonic() > end:
                    raise PageError("timeout")
                chunk = r.read(65536)
                if not chunk:
                    break
                buf.write(chunk)
                if buf.tell() > MAX_BYTES:
                    raise PageError("too_large")
            return url, r.status, str(r.getheader("Content-Type") or "").lower(), _inflate(buf.getvalue(), str(r.getheader("Content-Encoding") or "").lower())
        except Blocked as e:
            raise PageError("blocked_" + str(e)) from None
        except TimeoutError:
            raise PageError("timeout") from None
        except (OSError, http.client.HTTPException, ssl.SSLError) as e:
            raise PageError("timeout" if "timed out" in str(e) else "network") from None
        finally:
            conn.close()
    raise PageError("too_many_redirects")


class Renderer:
    """One headless browser, a fresh private context for every page. Playwright wants a single thread."""

    def __init__(self, log: Callable[..., None]):
        self.log = log
        self.jobs: "queue.Queue[Tuple[str, float, queue.Queue]]" = queue.Queue(maxsize=8)
        self.ok: Optional[bool] = None
        self.proxy = GuardProxy()
        threading.Thread(target=self._run, name="web-render", daemon=True).start()

    def html(self, url: str, timeout: float) -> Optional[Tuple[str, Any]]:
        if self.ok is False or timeout < 3:
            return None
        out: "queue.Queue[Any]" = queue.Queue(1)
        try:
            self.jobs.put_nowait((url, time.monotonic() + timeout, out))
            return out.get(timeout=timeout + 2)
        except (queue.Full, queue.Empty):
            return None

    def _run(self) -> None:
        while True:
            try:
                from playwright.sync_api import sync_playwright

                with sync_playwright() as p:
                    browser = self._open(p.chromium)
                    self.ok = True
                    while self._alive(browser):
                        url, end, out = self.jobs.get()
                        left = end - time.monotonic()
                        out.put(self._page(browser, url, left) if left > 2 else None)
            except Exception as e:  # noqa: BLE001
                if self.ok is None:
                    self.ok = False
                    self.log("render is off: %s", str(e).splitlines()[0][:200])
                    return
                self.log("browser restarted: %s", str(e).splitlines()[0][:200])
                time.sleep(2)

    def _launch_args(self) -> Dict[str, Any]:
        return {
            "proxy": {"server": self.proxy.url},
            # <-loopback>: even localhost goes through the guard, which refuses it.
            "args": ["--proxy-bypass-list=<-loopback>", "--disable-quic", "--force-webrtc-ip-handling-policy=disable_non_proxied_udp"],
        }

    def _open(self, chromium: Any) -> Any:
        return chromium.launch(headless=True, **self._launch_args())

    def _alive(self, browser: Any) -> bool:
        return bool(browser.is_connected())

    def _page(self, browser: Any, url: str, left: float) -> Optional[Tuple[str, str]]:
        ctx = browser.new_context(accept_downloads=False, service_workers="block", locale="ru-RU", user_agent=USER_AGENT)
        try:
            page = ctx.new_page()
            page.route("**/*", lambda r: r.abort() if r.request.resource_type in ("image", "media", "font") else r.continue_())
            page.goto(url, wait_until="domcontentloaded", timeout=left * 1000)
            try:
                page.wait_for_load_state("networkidle", timeout=min(4000, left * 500))
            except Exception:  # noqa: BLE001
                pass
            return page.url, page.content()[:MAX_BYTES]
        except Exception:  # noqa: BLE001
            return None
        finally:
            ctx.close()


def html_text(html: str, url: str) -> Dict[str, Any]:
    import trafilatura
    from lxml import html as LH

    text = trafilatura.extract(html, url=url, include_tables=True, include_comments=False, favor_recall=True) or ""
    meta = trafilatura.extract_metadata(html, default_url=url)
    links: List[Dict[str, str]] = []
    try:
        seen = set()
        for a in LH.fromstring(html).iter("a"):
            label = " ".join(a.text_content().split())[:120]
            href = urljoin(url, str(a.get("href") or "")).split("#", 1)[0]
            if len(label) < 3 or not href.startswith(("http://", "https://")) or href in seen or href == url or len(href) > 500:
                continue
            seen.add(href)
            links.append({"text": label, "url": href})
            if len(links) >= 60:
                break
    except (ValueError, LH.etree.ParserError):
        pass
    return {"title": (getattr(meta, "title", None) or "")[:300], "text": text, "links": links}


def pdf_text(raw: bytes) -> Dict[str, Any]:
    from pypdf import PdfReader

    try:
        r = PdfReader(io.BytesIO(raw))
        parts, size = [], 0
        for p in r.pages[:80]:
            t = p.extract_text() or ""
            parts.append(t)
            size += len(t)
            if size > MAX_TEXT:
                break
        return {"title": str((r.metadata or {}).get("/Title") or "")[:300], "text": "\n".join(parts), "links": []}
    except Exception:  # noqa: BLE001
        raise PageError("bad_pdf") from None


class Reader:
    def __init__(self, cfg: Dict[str, Any], log: Callable[..., None]):
        self.interval = max(0.2, float(cfg.get("min_interval_sec") or 1.0))
        self.robots_on = bool(cfg.get("respect_robots", True))
        self.renderer = Renderer(log) if cfg.get("render", True) else None
        self._next: Dict[str, float] = {}
        self._robots: Dict[str, Tuple[float, Optional[RobotFileParser]]] = {}
        self._lock = threading.Lock()

    def wait(self, host: str) -> None:
        with self._lock:
            now = time.monotonic()
            at = max(now, self._next.get(host, 0.0))
            if len(self._next) > 2000:
                self._next = {h: t for h, t in self._next.items() if t > now}
            self._next[host] = at + self.interval
        if at - now > 8:
            raise PageError("host_busy")
        time.sleep(max(0.0, at - now))

    def check(self, url: str) -> None:
        u = urlsplit(url)
        if self.robots_on:
            root = f"{u.scheme}://{u.netloc}"
            hit = self._robots.get(root)
            if hit is None or hit[0] < time.time():
                rp: Optional[RobotFileParser] = None
                try:
                    _, code, _, raw = get(root + "/robots.txt", timeout=5)
                    if code == 200:
                        rp = RobotFileParser()
                        rp.parse(raw[:500_000].decode("utf-8", "replace").splitlines())
                except PageError:
                    pass
                hit = (time.time() + ROBOTS_TTL, rp)
                if len(self._robots) > 2000:
                    self._robots.clear()
                self._robots[root] = hit
            if hit[1] is not None and not hit[1].can_fetch(AGENT, url):
                raise PageError("robots")
        self.wait(u.netloc)

    def open(self, url: str, timeout: float = 25) -> Dict[str, Any]:
        end = time.monotonic() + timeout
        final, code, ctype, raw = get(url, timeout=min(15, timeout), check=self.check)
        if code >= 400:
            raise PageError(f"http_{code}")
        if "pdf" in ctype or raw[:5] == b"%PDF-":
            out = pdf_text(raw)
        elif "html" in ctype or (not ctype and b"<html" in raw[:2000].lower()):
            m = re.search(r"charset=([\w-]+)", ctype) or re.search(r"charset=[\"']?([\w-]+)", raw[:4000].decode("latin-1"))
            try:
                html = raw.decode(m.group(1) if m else "utf-8", "replace")
            except LookupError:
                html = raw.decode("utf-8", "replace")
            out = html_text(html, final)
            if len(out["text"]) < THIN_TEXT and self.renderer is not None:
                got = self.renderer.html(final, end - time.monotonic())
                if got is not None:
                    drawn = html_text(got[1], got[0])
                    if len(drawn["text"]) > len(out["text"]):
                        out, final = drawn, got[0]
                        out["rendered"] = True
        elif ctype.startswith("text/") or "json" in ctype or "xml" in ctype:
            out = {"title": "", "text": raw.decode("utf-8", "replace"), "links": []}
        else:
            raise PageError("not_text")
        out["text"] = re.sub(r"\n{3,}", "\n\n", out["text"])[:MAX_TEXT].strip()
        if not out["text"]:
            raise PageError("empty")
        out["url"] = final
        return out


_WORD = re.compile(r"[^\W_]+", re.U)


def words(s: str) -> List[str]:
    # The first letters stand in for the stem: good enough to rank passages of one page.
    return [w[:5] for w in _WORD.findall(s.lower().replace("ё", "е")) if len(w) > 2 or w.isdigit()]


def passages(text: str, q: str, limit: int = 4, size: int = 600) -> List[str]:
    """Parts of the page closest to the question, in page order. The opening is always there: it defines the subject."""
    parts: List[str] = []
    cur = ""
    for line in text.splitlines():
        line = line.strip()
        while line:
            if cur and len(cur) + len(line) > size:
                parts.append(cur)
                cur = ""
            cur = (cur + "\n" + line[:size]).strip()
            line = line[size:]
    if cur:
        parts.append(cur)
    if len(parts) <= limit:
        return parts
    want = set(words(q))
    bags = [words(p) for p in parts]
    # A word found in every part says nothing about any of them.
    weight = {w: math.log(1 + len(parts) / (1 + sum(w in b for b in map(set, bags)))) for w in want}
    number = any(w.isdigit() for w in want)
    score = []
    for i, b in enumerate(bags):
        s = sum(weight[w] * min(3, b.count(w)) ** 0.5 for w in want)
        # The right value may differ from the one in the question.
        if s and number and re.search(r"\d", parts[i]):
            s *= 1.3
        score.append(s / (1 + 0.002 * abs(len(parts[i]) - size)))
    best = [i for i in sorted(range(1, len(parts)), key=lambda i: -score[i]) if score[i] > 0][: limit - 1]
    return [parts[i] for i in [0] + sorted(best)]
