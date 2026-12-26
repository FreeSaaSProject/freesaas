"""Search providers, each gives [{title, url, snippet}].

Order: official APIs (keys come with the request, each FreeSaaS pays for its own searches; never logged or stored
here), then search sites in an ordinary browser window if the owner of this machine allowed them, then Wikipedia.
"""
from __future__ import annotations

import base64
import json
import re
import threading
import time
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple
from urllib.parse import parse_qs, quote, urlencode, urlsplit

from lxml import etree

from pages import PageError, Reader, Renderer, get


def _flat(s: Any) -> str:
    return " ".join(re.sub(r"<[^>]+>", "", str(s or "")).split())


def _json(url: str, **kw: Any) -> Any:
    _, code, _, raw = get(url, timeout=12, **kw)
    if code != 200:
        raise PageError("bad_key" if code in (401, 403) else f"http_{code}")
    return json.loads(raw)


def yandex(q: str, limit: int, lang: str, key: Dict[str, str]) -> List[Dict[str, str]]:
    body = {
        "query": {"searchType": "SEARCH_TYPE_RU" if lang == "ru" else "SEARCH_TYPE_COM", "queryText": q},
        "groupSpec": {"groupMode": "GROUP_MODE_DEEP", "groupsOnPage": str(limit), "docsInGroup": "1"},
        "maxPassages": "2",
        "folderId": key.get("folder", ""),
        "responseFormat": "FORMAT_XML",
    }
    d = _json(
        "https://searchapi.api.cloud.yandex.net/v2/web/search",
        data=json.dumps(body).encode("utf-8"),
        headers={"Authorization": "Api-Key " + key.get("key", ""), "Content-Type": "application/json", "Accept": "application/json"},
    )
    return parse_yandex(base64.b64decode(d.get("rawData") or ""))


def parse_yandex(xml: bytes) -> List[Dict[str, str]]:
    root = etree.fromstring(xml, etree.XMLParser(resolve_entities=False, no_network=True, load_dtd=False))
    err = root.find(".//response/error")
    if err is not None and err.get("code") != "15":  # 15 = nothing found
        raise PageError("yandex_" + str(err.get("code")))
    text = lambda n: _flat("".join(n.itertext())) if n is not None else ""  # noqa: E731
    return [
        {"title": text(d.find("title")), "url": text(d.find("url")), "snippet": " … ".join(text(p) for p in d.findall("passages/passage")) or text(d.find("headline"))}
        for d in root.iter("doc")
    ]


def brave(q: str, limit: int, lang: str, key: Dict[str, str]) -> List[Dict[str, str]]:
    d = _json(
        "https://api.search.brave.com/res/v1/web/search?" + urlencode({"q": q, "count": min(20, limit), "search_lang": lang}),
        headers={"X-Subscription-Token": key.get("key", ""), "Accept": "application/json"},
    )
    return [{"title": _flat(x.get("title")), "url": str(x.get("url") or ""), "snippet": _flat(x.get("description"))} for x in (d.get("web") or {}).get("results", [])]


def wikipedia(q: str, limit: int, lang: str, key: Dict[str, str]) -> List[Dict[str, str]]:
    host = f"https://{lang if re.fullmatch(r'[a-z]{2}', lang) else 'ru'}.wikipedia.org"
    d = _json(host + "/w/api.php?" + urlencode({"action": "query", "list": "search", "format": "json", "srlimit": limit, "srsearch": q}))
    return [
        {"title": str(x["title"]), "url": host + "/wiki/" + quote(str(x["title"]).replace(" ", "_")), "snippet": _flat(x.get("snippet"))}
        for x in d.get("query", {}).get("search", [])
    ]


# Search site: address, then selectors of one result, its link and its text.
SITES: Dict[str, Tuple[str, str, str, str]] = {
    "yandex": ("https://yandex.ru/search/?text=", "li.serp-item", "a.OrganicTitle-Link, h2 a, a.Link_theme_normal", ".OrganicTextContentSpan, .OrganicText, .TextContainer"),
    "ddg": ("https://duckduckgo.com/?q=", "article[data-testid=result]", "a[data-testid=result-title-a]", "[data-result=snippet]"),
    "startpage": ("https://www.startpage.com/do/search?q=", "div.result", "a.result-title, a.result-link", "p.description, .description"),
    "bing": ("https://www.bing.com/search?q=", "li.b_algo", "h2 a", ".b_caption p, p"),
}
SITE_PAUSE = 4.0  # seconds between questions to one site
CAPTCHA = re.compile(r"showcaptcha|/sorry/|static-pages|captcha", re.I)
CAPTCHA_BOX = "[data-testid=anomaly-modal], .anomaly-modal__title"  # drawn over an ordinary page


class Window(Renderer):
    """An ordinary visible browser with a clean profile of its own: no accounts of the owner, no disguise."""

    PROFILE = Path(__file__).resolve().parent / "logs" / "search-profile"

    def _open(self, chromium: Any) -> Any:
        self.closed = False
        kw = self._launch_args()
        kw["args"] += ["--window-position=3000,3000", "--window-size=1200,900"]
        ctx = chromium.launch_persistent_context(str(self.PROFILE), headless=False, accept_downloads=False, locale="ru-RU", **kw)
        ctx.on("close", lambda *_: setattr(self, "closed", True))
        return ctx

    def _alive(self, browser: Any) -> bool:
        return not self.closed

    def _page(self, browser: Any, url: str, left: float) -> Optional[Tuple[str, Any]]:
        end = time.monotonic() + left
        row = next(v for v in SITES.values() if url.startswith(v[0]))
        try:
            page = browser.pages[0] if browser.pages else browser.new_page()
            for _ in range(2):  # a slow page gets a second chance
                page.goto(url, wait_until="domcontentloaded", timeout=max(1000, (end - time.monotonic()) * 1000))
                if CAPTCHA.search(page.url):
                    return page.url, []
                try:
                    page.wait_for_selector(row[1] + ", " + CAPTCHA_BOX, timeout=max(500, min(8000, (end - time.monotonic()) * 1000)))
                    break
                except Exception:  # noqa: BLE001
                    if CAPTCHA.search(page.url) or end - time.monotonic() < 5:
                        break
            if page.locator(CAPTCHA_BOX).count():
                return "captcha", []
            found = page.evaluate(
                """([item, link, text]) => [...document.querySelectorAll(item)].map(n => {
                    const a = n.querySelector(link), t = n.querySelector(text);
                    return a ? {title: a.innerText, url: a.href, snippet: t ? t.innerText : ''} : null;
                }).filter(Boolean)""",
                list(row[1:]),
            )
            if not found:
                # The only way to see later what the site showed instead of results.
                page.screenshot(path=str(self.PROFILE.parent / "empty.png"))
                self.log("search window: no results, title %r", page.title()[:80])
            return page.url, found
        except Exception as e:  # noqa: BLE001
            self.log("search window: %s", str(e).splitlines()[0][:160])
            if "closed" in str(e):
                self.closed = True
            return None


def real_url(url: str) -> str:
    """Bing links go through its own redirect with the address inside."""
    u = urlsplit(url)
    if (u.hostname or "").endswith("bing.com") and u.path.startswith("/ck/"):
        v = (parse_qs(u.query).get("u") or [""])[0]
        try:
            return base64.urlsafe_b64decode(v[2:] + "=" * (-len(v[2:]) % 4)).decode("utf-8") if v.startswith("a1") else ""
        except ValueError:
            return ""
    return url


class SiteSearch:
    """Takes turns between the allowed sites and leaves a site alone after a captcha or the daily limit."""

    def __init__(self, sites: List[str], per_day: int, log: Callable[..., None]):
        self.sites = [s for s in sites if s in SITES]
        self.per_day = per_day
        self.window = Window(log) if self.sites else None
        self.log = log
        self.lock = threading.Lock()
        self.turn = 0
        self.pause: Dict[str, float] = {}
        self.fails: Dict[str, int] = {}
        self.day = ""
        self.used: Dict[str, int] = {}
        self.next: Dict[str, float] = {}

    def order(self) -> List[str]:
        with self.lock:
            day = time.strftime("%Y-%m-%d")
            if day != self.day:
                self.day, self.used = day, {}
            free = [s for s in self.sites if self.pause.get(s, 0) < time.time() and self.used.get(s, 0) < self.per_day]
            self.turn += 1
            n = self.turn % len(free) if free else 0
            return free[n:] + free[:n]

    def state(self) -> Dict[str, str]:
        now = time.time()
        return {s: f"paused {int((self.pause[s] - now) / 60) + 1} min" if self.pause.get(s, 0) > now else f"{self.used.get(s, 0)} today" for s in self.sites}

    def find(self, name: str, q: str, limit: int) -> List[Dict[str, str]]:
        with self.lock:
            self.used[name] = self.used.get(name, 0) + 1
            at = max(time.monotonic(), self.next.get(name, 0.0))
            self.next[name] = at + SITE_PAUSE
        time.sleep(max(0.0, at - time.monotonic()))
        got = self.window.html(SITES[name][0] + quote(q), 24) if self.window is not None else None
        if got is None:
            raise PageError("window_off" if self.window is None or self.window.ok is False else "timeout")
        captcha = bool(CAPTCHA.search(got[0]))
        out: List[Dict[str, str]] = []
        for r in got[1]:
            url = real_url(str(r["url"]))
            host = urlsplit(url).hostname or ""
            # Advertising links go through the search site itself.
            if not url.startswith(("http://", "https://")) or re.search(r"(^|\.)(yabs\.yandex|an\.yandex|bing|duckduckgo|startpage)\.(ru|com|net)$", host) or any(x["url"] == url for x in out):
                continue
            out.append({"title": _flat(r["title"]), "url": url, "snippet": _flat(r["snippet"])})
        with self.lock:
            if captcha:
                self.fails[name] = self.fails.get(name, 0) + 1
                self.pause[name] = time.time() + min(6 * 3600, 1800 * 2 ** (self.fails[name] - 1))
                self.log("%s asks for a captcha, paused", name)
            elif out:
                self.fails.pop(name, None)
        if captcha:
            raise PageError("captcha")
        return out[:limit]


Provider = Callable[[str, int, str, Dict[str, str]], List[Dict[str, str]]]
PROVIDERS: Dict[str, Provider] = {"yandex": yandex, "brave": brave, "wikipedia": wikipedia}
NEEDS_KEY = ("yandex", "brave")


def search(reader: Reader, keys: Dict[str, Any], q: str, limit: int, lang: str, sites: Optional[SiteSearch] = None) -> Dict[str, Any]:
    """The first provider that finds something wins."""
    errors: Dict[str, str] = {}
    plan: List[Tuple[str, Callable[[], List[Dict[str, str]]]]] = []
    for name in NEEDS_KEY:
        key = keys.get(name) if isinstance(keys.get(name), dict) else {}
        if key.get("key"):
            plan.append((name, lambda n=name, k=key: PROVIDERS[n](q, limit, lang, k)))
    for name in sites.order() if sites is not None else []:
        plan.append((name + "_site", lambda n=name: sites.find(n, q, limit)))
    plan.append(("wikipedia", lambda: PROVIDERS["wikipedia"](q, limit, lang, {})))
    for name, fn in plan:
        try:
            reader.wait("search:" + name)
            found = [r for r in fn() if r["url"].startswith(("http://", "https://"))][:limit]
        except (PageError, ValueError, KeyError, TypeError, etree.XMLSyntaxError) as e:
            errors[name] = str(e)[:80]
            continue
        if found:
            return {"provider": name, "results": found, "errors": errors}
    return {"provider": "", "results": [], "errors": errors}
