"""Headed WhatsApp Web or Instagram Direct session. The page stays covered after sign-in."""

from __future__ import annotations

import hashlib
import re
import time
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional

from workers.core.channel_farm import post_events
from workers.core.channel_live import JobClient

FETCH_PHOTO_JS = """
async (src) => {
  try {
    const res = await fetch(src);
    if (!res.ok) return '';
    const buf = await res.arrayBuffer();
    if (!buf.byteLength || buf.byteLength > 6000000) return '';
    const bytes = new Uint8Array(buf);
    let bin = '';
    for (let i = 0; i < bytes.length; i += 0x8000) {
      bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    }
    return btoa(bin);
  } catch (err) {
    return '';
  }
}
"""

COVER_JS = """
(on) => {
  const id = 'fs-channel-cover';
  let node = document.getElementById(id);
  if (!on) { if (node) node.remove(); return false; }
  if (!node) {
    node = document.createElement('div');
    node.id = id;
    node.style.cssText = 'position:fixed;inset:0;z-index:2147483647;background:#1c1c1e;display:flex;align-items:center;justify-content:center;pointer-events:all;';
    node.innerHTML = '<div style="width:42px;height:42px;border:3px solid #555;border-top-color:#ddd;border-radius:50%;animation:fsspin 1s linear infinite"></div><style>@keyframes fsspin{to{transform:rotate(360deg)}}</style>';
    document.documentElement.appendChild(node);
  }
  return true;
}
"""

SCRAPE_JS = """
(kind) => {
  const textOf = (el) => (el && (el.innerText || el.textContent) || '').trim();
  const chats = [];
  if (kind === 'whatsapp') {
    const rows = document.querySelectorAll('#pane-side [role="listitem"], #pane-side [data-testid="cell-frame-container"]');
    rows.forEach((row, index) => {
      const title = textOf(row.querySelector('span[title], span[dir="auto"]'));
      const preview = textOf(row.querySelector('span[title] + span, div[data-testid="last-msg"]')) || ((textOf(row).split('\\n').filter(Boolean).slice(-1)[0]) || '');
      if (!title) return;
      const nested = row.querySelector('[data-id]');
      const id = row.getAttribute('data-id') || (nested ? nested.getAttribute('data-id') : '') || title;
      chats.push({id, title, preview, group: /group|групп/i.test(row.getAttribute('aria-label') || '')});
    });
  } else {
    const rows = document.querySelectorAll('a[href*="/direct/t/"], [role="button"]');
    rows.forEach((row) => {
      const link = row.matches && row.matches('a[href*="/direct/t/"]') ? row : row.querySelector('a[href*="/direct/t/"]');
      const href = (row.getAttribute && row.getAttribute('href')) || (link ? link.getAttribute('href') : '') || '';
      const thread = href.split('/direct/t/')[1] || '';
      if (!thread && !(row.querySelector('img, canvas') && textOf(row))) return;
      const text = textOf(row);
      const lines = text.split('\\n').map((line) => line.trim()).filter(Boolean);
      let title = (lines[0] || '').trim();
      if (/^(Вы:|You:|你:)/.test(title) && lines[1]) title = lines[1];
      title = title.replace(/(?:Вы:|You:|你:).*$/, '').replace(/\\s+[·•].*$/, '').trim();
      if (!title) return;
      const preview = lines.slice(1).join(' ').trim();
      chats.push({id: String(thread || title).replace(/\\/$/, '').split('?')[0], title, preview, group: false});
    });
  }
  return chats.slice(0, 40);
}
"""

MESSAGES_JS = """
(arg) => {
  const kind = Array.isArray(arg) ? arg[0] : arg;
  const keep = Array.isArray(arg) ? arg[1] : 'latest';
  const out = [];
  const seen = new Set();
  const cleanHtml = (el) => {
    if (!el) return '';
    const clone = el.cloneNode(true);
    clone.querySelectorAll('script,style,svg,img,video,canvas,button').forEach((n) => n.remove());
    return (clone.innerHTML || '').trim();
  };
  if (kind === 'whatsapp') {
    const main = document.querySelector('#main');
    if (!main) return out;
    const rows = main.querySelectorAll('[data-testid="msg-container"]');
    rows.forEach((node, index) => {
      const host = node.closest('[data-id]') || node;
      const id = ((host.getAttribute('data-id') || node.getAttribute('data-id') || '')).trim() || ('wa-' + index);
      if (seen.has(id)) return;
      const copy = node.querySelector('.copyable-text, [data-pre-plain-text]') || node;
      const body = node.querySelector('.selectable-text, [data-testid="selectable-text"]') || copy;
      const text = ((body.innerText || body.textContent || '') + '').trim();
      const html = cleanHtml(body);
      const photoSrcs = [];
      node.querySelectorAll('img').forEach((img) => {
        if (img.closest('header')) return;
        const src = (img.currentSrc || img.getAttribute('src') || '').trim();
        const wide = img.naturalWidth || img.width || 0;
        if (!src || src.indexOf('data:') === 0 || (wide > 0 && wide < 48)) return;
        if (photoSrcs.indexOf(src) < 0) photoSrcs.push(src);
      });
      if (!text && !photoSrcs.length) return;
      seen.add(id);
      const preNode = node.querySelector('[data-pre-plain-text]') || (copy.hasAttribute && copy.hasAttribute('data-pre-plain-text') ? copy : null);
      const pre = preNode ? (preNode.getAttribute('data-pre-plain-text') || '') : '';
      const meta = node.querySelector('[data-testid="msg-meta"]');
      const clockHit = (((meta && (meta.innerText || meta.textContent)) || '') + '').match(/\\b\\d{1,2}:\\d{2}\\b/);
      const own = !!node.querySelector('[data-testid="tail-out"], [data-icon="tail-out"]') || id.indexOf('true_') === 0 || !!node.closest('.message-out') || node.classList.contains('message-out');
      out.push({
        ext_id: id.slice(0, 128),
        text: (text || '[attachment]').slice(0, 4000),
        html: html.slice(0, 8000),
        pre: pre.slice(0, 190),
        clock: clockHit ? clockHit[0] : '',
        direction: own ? 'out' : 'in',
        sender_name: own ? 'Owner' : '',
        sent_at: 0,
        hasAttachment: photoSrcs.length > 0,
        photo_srcs: photoSrcs,
      });
    });
    return keep === 'older' ? out.slice(0, 80) : out.slice(-80);
  }
  if (!/\\/direct\\/t\\//.test(location.pathname || '')) return out;
  const composer = document.querySelector('div[contenteditable="true"][role="textbox"], footer div[contenteditable="true"], div[contenteditable="true"][aria-label]');
  if (!composer) return out;
  const search = document.querySelector('input[placeholder*="Search"], input[placeholder*="Поиск"], input[aria-label*="Search"], input[aria-label*="Поиск"], input[placeholder*="搜索"]');
  let pane = composer.parentElement;
  let root = pane;
  while (pane && pane !== document.body) {
    if (search && pane.contains(search)) break;
    if (pane.querySelectorAll('a[href*="/direct/t/"]').length >= 2) break;
    root = pane;
    pane = pane.parentElement;
  }
  if (!root) return out;
  const noise = /^(?:\\d+\\s*)?(?:нед\\.?|г\\.?|дн\\.?|ч\\.?|мин\\.?|w|d|h|m|y)\\.?$/i;
  const headerNode = root.querySelector('header') || (root.parentElement && root.parentElement.querySelector('header')) || document.querySelector('[role="main"] header');
  const headerBits = ((headerNode && headerNode.innerText) || '').split('\\n').map((line) => line.trim()).filter(Boolean);
  const headerUsers = [];
  if (headerNode) {
    headerNode.querySelectorAll('a[href]').forEach((link) => {
      const href = (link.getAttribute('href') || '').split('?')[0];
      const user = href.replace(/^\\/+|\\/+$/g, '');
      if (user && user.indexOf('/') < 0 && user.indexOf('direct') !== 0) headerUsers.push(user);
    });
  }
  const months = {jan:0,january:0,янв:0,январ:0,января:0,feb:1,february:1,фев:1,феврал:1,февраля:1,mar:2,march:2,мар:2,март:2,марта:2,apr:3,april:3,апр:3,апрел:3,апреля:3,may:4,мая:4,май:4,jun:5,june:5,июн:5,июня:5,jul:6,july:6,июл:6,июля:6,aug:7,august:7,авг:7,август:7,августа:7,sep:8,sept:8,september:8,сен:8,сентябр:8,сентября:8,oct:9,october:9,окт:9,октябр:9,октября:9,nov:10,november:10,ноя:10,ноябр:10,ноября:10,dec:11,december:11,дек:11,декабр:11,декабря:11};
  const dayStart = (year, month, day) => Math.floor(new Date(year, month, day).getTime() / 1000);
  const parseDay = (raw) => {
    const text = ((raw || '') + '').replace(/\\s+/g, ' ').trim();
    if (!text) return 0;
    const now = new Date();
    if (/^(today|сегодня|今天)$/i.test(text)) return dayStart(now.getFullYear(), now.getMonth(), now.getDate());
    if (/^(yesterday|вчера|昨天)$/i.test(text)) {
      const prev = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
      return dayStart(prev.getFullYear(), prev.getMonth(), prev.getDate());
    }
    let m = text.match(/^(\\d{4})-(\\d{2})-(\\d{2})/);
    if (m) return dayStart(+m[1], +m[2] - 1, +m[3]);
    m = text.match(/^(\\d{1,2})\\.(\\d{1,2})\\.(\\d{2,4})/);
    if (m) return dayStart(+m[3] < 100 ? 2000 + +m[3] : +m[3], +m[2] - 1, +m[1]);
    m = text.match(/^(\\d{1,2})\\/(\\d{1,2})\\/(\\d{2,4})/);
    if (m) return dayStart(+m[3] < 100 ? 2000 + +m[3] : +m[3], +m[1] - 1, +m[2]);
    m = text.match(/(\\d{4})\\s*年\\s*(\\d{1,2})\\s*月\\s*(\\d{1,2})/);
    if (m) return dayStart(+m[1], +m[2] - 1, +m[3]);
    m = text.toLowerCase().match(/(\\d{1,2})\\s+([a-zа-яё.]+)\\.?\\s*,?\\s*(\\d{4})?/i) || text.toLowerCase().match(/([a-zа-яё.]+)\\.?\\s+(\\d{1,2}),?\\s*(\\d{4})?/i);
    if (m) {
      const dayFirst = /^\\d/.test(m[1]);
      const day = dayFirst ? +m[1] : +m[2];
      const mon = months[(dayFirst ? m[2] : m[1]).replace(/\\.$/, '')];
      const year = +(m[3] || now.getFullYear());
      if (mon >= 0 && day >= 1 && day <= 31) return dayStart(year, mon, day);
    }
    const iso = Date.parse(text);
    if (!Number.isNaN(iso) && /\\d{4}/.test(text)) return Math.floor(iso / 1000);
    return 0;
  };
  const parseClock = (raw) => {
    const m = ((raw || '') + '').match(/\\b(\\d{1,2}):(\\d{2})(?::\\d{2})?\\s*([ap]m)?\\b/i);
    if (!m) return -1;
    let hour = +m[1];
    const minute = +m[2];
    const ap = (m[3] || '').toLowerCase();
    if (ap === 'pm' && hour < 12) hour += 12;
    if (ap === 'am' && hour === 12) hour = 0;
    if (hour > 23 || minute > 59) return -1;
    return hour * 3600 + minute * 60;
  };
  const whenOf = (node, body, day) => {
    const time = (node.querySelector && node.querySelector('time')) || (body && body.querySelector && body.querySelector('time'));
    if (time) {
      const dt = time.getAttribute('datetime') || '';
      const ms = Date.parse(dt);
      if (!Number.isNaN(ms)) return Math.floor(ms / 1000);
      const labeled = parseDay(time.getAttribute('title') || time.getAttribute('aria-label') || time.textContent || '');
      if (labeled) {
        const clock = parseClock(time.getAttribute('title') || time.textContent || '');
        return clock >= 0 ? labeled + clock : labeled;
      }
    }
    const aria = ((node.getAttribute && node.getAttribute('aria-label')) || '') + ' ' + ((body && body.getAttribute && body.getAttribute('aria-label')) || '');
    const ariaDay = parseDay(aria);
    const ariaClock = parseClock(aria);
    if (ariaDay) return ariaClock >= 0 ? ariaDay + ariaClock : ariaDay;
    const ago = aria.match(/(\\d+)\\s*(minute|minutes|hour|hours|day|days|week|weeks|month|months|year|years|мин|час|дн|нед|мес|год)/i);
    if (ago) {
      const n = +ago[1];
      const unit = ago[2].toLowerCase();
      const mult = /year|год/.test(unit) ? 31536000 : /month|мес/.test(unit) ? 2592000 : /week|нед/.test(unit) ? 604800 : /day|дн/.test(unit) ? 86400 : /hour|час/.test(unit) ? 3600 : 60;
      return Math.floor(Date.now() / 1000) - n * mult;
    }
    const clock = parseClock(((body && (body.getAttribute('aria-label') || body.innerText)) || '') + ' ' + aria);
    if (day && clock >= 0) return day + clock;
    if (day) return day;
    if (ariaClock >= 0) return dayStart(new Date().getFullYear(), new Date().getMonth(), new Date().getDate()) + ariaClock;
    return 0;
  };
  let day = 0;
  const pushIg = (node, index, body) => {
    if (!body || node.closest('header, nav') || composer.contains(node) || node.contains(composer)) return;
    const text = ((body.innerText || body.textContent || '') + '').trim();
    const html = cleanHtml(body);
    const photoSrcs = [];
    node.querySelectorAll('img').forEach((img) => {
      if (img.closest('header, nav')) return;
      const src = (img.currentSrc || img.getAttribute('src') || '').trim();
      const wide = img.naturalWidth || img.width || 0;
      if (!src || src.indexOf('data:') === 0 || (wide > 0 && wide < 48)) return;
      if (photoSrcs.indexOf(src) < 0) photoSrcs.push(src);
    });
    if ((!text && !photoSrcs.length) || text.length > 4000 || (text && noise.test(text))) return;
    const stamp = parseDay(text);
    if (stamp && text.length <= 42 && !node.querySelector('[dir="auto"] [dir="auto"]')) {
      day = stamp;
      return;
    }
    if (/^(Просмотрено|Seen|已查看|已读)$/i.test(text) || /·\\s*Instagram$/i.test(text) || headerBits.indexOf(text) >= 0 || headerUsers.indexOf(text) >= 0) return;
    const id = (node.getAttribute('data-id') || ('ig-' + index + '-' + (text || photoSrcs[0] || '').slice(0, 24))).slice(0, 128);
    if (seen.has(id) || (text && seen.has(text))) return;
    seen.add(id);
    if (text) seen.add(text);
    const own = /You sent|Вы отправили/i.test((node.getAttribute('aria-label') || '') + ' ' + (body.getAttribute('aria-label') || ''));
    const sent = whenOf(node, body, day);
    out.push({
      ext_id: id,
      text: (text || '[attachment]').slice(0, 4000),
      html: html.slice(0, 8000),
      pre: '',
      when: '',
      direction: own ? 'out' : 'in',
      sender_name: own ? 'Owner' : '',
      sent_at: sent,
      hasAttachment: photoSrcs.length > 0,
      photo_srcs: photoSrcs,
    });
  };
  root.querySelectorAll('[role="row"], time, [role="separator"]').forEach((node, index) => {
    if (node.matches && node.matches('time, [role="separator"]')) {
      const stamp = parseDay(node.getAttribute('datetime') || node.getAttribute('title') || node.textContent || '');
      if (stamp) day = stamp;
      return;
    }
    if (node.querySelector('a[href*="/direct/t/"]')) return;
    pushIg(node, index, node.querySelector('[dir="auto"]') || node);
  });
  if (!out.length) {
    root.querySelectorAll('[dir="auto"]').forEach((node, index) => {
      if (node.querySelector('[dir="auto"]')) return;
      const text = ((node.innerText || node.textContent || '') + '').trim();
      const stamp = parseDay(text);
      if (stamp && text.length <= 42) {
        day = stamp;
        return;
      }
      pushIg(node, index, node);
    });
  }
  return keep === 'older' ? out.slice(0, 80) : out.slice(-80);
}
"""

OPEN_CHAT_JS = """
(chatExt) => {
  const pane = document.querySelector('#pane-side') || document;
  const rows = pane.querySelectorAll('[role="listitem"], [data-testid="cell-frame-container"]');
  for (const row of rows) {
    const titleNode = row.querySelector('span[title]');
    const title = ((titleNode && (titleNode.getAttribute('title') || titleNode.textContent)) || '').trim();
    const id = row.getAttribute('data-id') || title;
    if (id === chatExt || title === chatExt) {
      row.scrollIntoView({block: 'center'});
      row.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
      row.dispatchEvent(new MouseEvent('mouseup', {bubbles: true}));
      row.click();
      return true;
    }
  }
  return false;
}
"""

SEARCH_CHAT_JS = """
(chatExt) => {
  const box = document.querySelector('#side div[contenteditable="true"], #pane-side div[contenteditable="true"], div[contenteditable="true"][data-tab="3"], input[placeholder*="Search"], input[placeholder*="Поиск"], input[aria-label*="Search"], input[aria-label*="Поиск"]');
  if (!box) return false;
  box.focus();
  if (box.tagName === 'INPUT') {
    box.value = chatExt;
    box.dispatchEvent(new Event('input', {bubbles: true}));
    return true;
  }
  document.execCommand('selectAll', false, null);
  document.execCommand('insertText', false, chatExt);
  box.dispatchEvent(new Event('input', {bubbles: true}));
  return true;
}
"""

CLEAR_SEARCH_JS = """
() => {
  const box = document.querySelector('#side div[contenteditable="true"], #pane-side div[contenteditable="true"], div[contenteditable="true"][data-tab="3"], input[placeholder*="Search"], input[placeholder*="Поиск"], input[aria-label*="Search"], input[aria-label*="Поиск"]');
  if (!box) return false;
  box.focus();
  if (box.tagName === 'INPUT') {
    box.value = '';
    box.dispatchEvent(new Event('input', {bubbles: true}));
    return true;
  }
  document.execCommand('selectAll', false, null);
  document.execCommand('insertText', false, '');
  box.dispatchEvent(new Event('input', {bubbles: true}));
  return true;
}
"""

SCROLL_LIST_JS = """
() => {
  const pane = document.querySelector('#pane-side');
  if (!pane) return false;
  const scroller = pane.querySelector('#pane-side [tabindex], [data-testid="chat-list"]') || pane;
  const before = scroller.scrollTop;
  scroller.scrollTop = before + Math.max(240, scroller.clientHeight - 48);
  return scroller.scrollTop > before;
}
"""

SCROLL_OLDER_JS = """
() => {
  const main = document.querySelector('#main');
  if (!main) return 0;
  const scroller = main.querySelector('[data-testid="conversation-panel-messages"]')
    || main.querySelector('div[tabindex="-1"]')
    || main.querySelector('div[tabindex]')
    || main;
  scroller.scrollTop = 0;
  return main.querySelectorAll('[data-id]').length;
}
"""

SCROLL_LATEST_JS = """
() => {
  const main = document.querySelector('#main');
  if (!main) return 0;
  const down = main.querySelector('[data-testid="down"], [data-testid="down-context"], span[data-icon="down"], span[data-icon="chevron-down"]');
  if (down) down.click();
  const scroller = main.querySelector('[data-testid="conversation-panel-messages"]')
    || main.querySelector('div[tabindex="-1"]')
    || main.querySelector('div[tabindex]')
    || main;
  scroller.scrollTop = scroller.scrollHeight;
  return main.querySelectorAll('[data-testid="msg-container"], [data-id]').length;
}
"""

OLDEST_ID_JS = """
(kind) => {
  if (kind === 'whatsapp') {
    const main = document.querySelector('#main');
    if (!main) return '';
    const row = main.querySelector('[data-testid="msg-container"]');
    if (!row) return '';
    const host = row.closest('[data-id]') || row;
    return (host.getAttribute('data-id') || row.getAttribute('data-id') || '').trim();
  }
  const nodes = document.querySelectorAll('[data-testid="msg-container"], [dir="auto"]');
  return nodes.length ? String(nodes.length) : '';
}
"""

SCROLL_IG_OLDER_JS = """
() => {
  const composer = document.querySelector('div[contenteditable="true"][role="textbox"], footer div[contenteditable="true"], div[contenteditable="true"][aria-label]');
  if (!composer) return 0;
  let pane = composer.parentElement;
  let scroller = null;
  while (pane && pane !== document.body) {
    if (pane.scrollHeight > pane.clientHeight + 40) scroller = pane;
    pane = pane.parentElement;
  }
  if (!scroller) return 0;
  scroller.scrollTop = 0;
  return scroller.querySelectorAll('[dir="auto"]').length;
}
"""

SCROLL_IG_LATEST_JS = """
() => {
  const composer = document.querySelector('div[contenteditable="true"][role="textbox"], footer div[contenteditable="true"], div[contenteditable="true"][aria-label]');
  if (!composer) return 0;
  let pane = composer.parentElement;
  let scroller = null;
  while (pane && pane !== document.body) {
    if (pane.scrollHeight > pane.clientHeight + 40) scroller = pane;
    pane = pane.parentElement;
  }
  if (!scroller) return 0;
  scroller.scrollTop = scroller.scrollHeight;
  return scroller.querySelectorAll('[dir="auto"]').length;
}
"""


class LiveWeb(JobClient):
    def __init__(
        self,
        kind: str,
        url: str,
        profile: Path,
        token: str,
        load_cfg: Callable[[], Dict[str, Any]],
        window_shift: int = 0,
    ):
        super().__init__()
        self.kind = kind
        self.url = url
        self.profile = profile
        self.token = token
        self.load_cfg = load_cfg
        self.window_shift = window_shift
        self.policy = None
        self._page = None
        self._context = None
        self._seen: Dict[str, str] = {}
        self._ready_posted = False

    def run(self, allow_send: bool) -> None:
        self.set_state(allow_send=allow_send, need_qr=True, need_login=True, phase="starting")
        try:
            from playwright.sync_api import sync_playwright
        except ImportError:
            self.set_state(phase="error", need_login=False, need_qr=False, detail="playwright_missing")
            return
        self.profile.mkdir(parents=True, exist_ok=True)
        launch: Dict[str, Any] = {
            "headless": False,
            "viewport": {"width": 1100, "height": 800},
            "args": [f"--window-position={40 + self.window_shift * 40},{40 + self.window_shift * 30}"],
        }
        proxy = str(self.load_cfg().get("proxy") or "").strip()
        if proxy:
            launch["proxy"] = {"server": proxy}
        with sync_playwright() as playwright:
            context = playwright.chromium.launch_persistent_context(str(self.profile), **launch)
            page = context.pages[0] if context.pages else context.new_page()
            self._page = page
            self._context = context
            while not self._stop:
                try:
                    page.goto(self.url, wait_until="domcontentloaded", timeout=60000)
                    break
                except Exception:
                    self.set_state(
                        phase="starting",
                        need_login=True,
                        need_qr=self.kind in ("whatsapp", "telegram"),
                        session_ready=False,
                        covered=False,
                        detail="network",
                    )
                    time.sleep(5)
            while not self._stop:
                page = self._active_page(context) or page
                self._page = page
                self._tick(page)
                job = self.take_job(0.4)
                if job:
                    self.finish(job, self._do(page, job))
            context.close()

    def _path(self, page: Any) -> str:
        try:
            raw = str(page.url or "")
        except Exception:
            return ""
        if "://" in raw:
            raw = raw.split("://", 1)[1]
            raw = raw.split("/", 1)[1] if "/" in raw else ""
            raw = "/" + raw if raw else "/"
        return raw.split("?", 1)[0].split("#", 1)[0]

    def _active_page(self, context: Any) -> Any:
        pages = list(getattr(context, "pages", None) or [])
        if self.kind == "instagram":
            for page in pages:
                if self._path(page).startswith("/direct"):
                    return page
            for page in pages:
                if self._signed_in(page):
                    return page
        return pages[0] if pages else None

    def _signed_in(self, page: Any) -> bool:
        try:
            if self.kind == "whatsapp":
                if page.locator("canvas").count() > 0 and page.locator("#pane-side").count() == 0:
                    return False
                return page.locator("#pane-side").count() > 0
            path = self._path(page)
            if path.startswith("/accounts/login") or path.startswith("/accounts/emailsignup"):
                return False
            if path.startswith("/challenge") or path.startswith("/auth_platform") or path.startswith("/accounts/onetap"):
                return False
            if path.startswith("/direct"):
                return True
            if page.locator('a[href*="/direct/"]').count() > 0:
                return True
            return page.locator("nav").count() > 0 and page.locator('input[name="username"]').count() == 0
        except Exception:
            return False

    def _cover_pages(self, page: Any) -> bool:
        covered = False
        pages = [page]
        if self.kind == "instagram" and self._context is not None:
            pages = list(self._context.pages or []) or [page]
        for item in pages:
            try:
                if self.kind == "instagram" and not self._signed_in(item):
                    item.evaluate(COVER_JS, False)
                    continue
                covered = bool(item.evaluate(COVER_JS, True)) or covered
            except Exception:
                continue
        return covered

    def _tick(self, page: Any) -> None:
        ready = self._signed_in(page)
        if not ready and self.kind == "instagram" and self._context is not None:
            ready = any(self._signed_in(item) for item in list(self._context.pages or []))
        if not ready:
            self.set_state(phase="need_login", need_login=True, need_qr=self.kind in ("whatsapp", "telegram"), session_ready=False, covered=False, detail="waiting_for_login")
            return
        covered = self._cover_pages(page)
        self.set_state(phase="ready", need_login=False, need_qr=False, session_ready=True, covered=covered, detail="signed_in")
        chats = self._chats(page)
        policy = self.policy
        if policy is not None and policy.connected_only():
            fresh_chats = []
            for chat in chats:
                key = str(chat.get("id") or "")
                preview = " ".join(str(chat.get("preview") or "").split())
                if not key or self._seen.get(key) == preview:
                    continue
                self._seen[key] = preview
                if not preview or not policy.allows(key):
                    continue
                fresh_chats.append(chat)
            rows = []
            for chat in fresh_chats:
                scraped = self._refresh_connected(page, chat)
                if scraped is not None:
                    rows.append(scraped)
            if rows:
                post_events(self.load_cfg(), self.token, rows, not self._ready_posted)
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
            self._ready_posted = True
            return
        fresh = []
        for chat in chats:
            key = str(chat.get("id") or "")
            preview = " ".join(str(chat.get("preview") or "").split())
            if not key or self._seen.get(key) == preview:
                continue
            self._seen[key] = preview
            if not preview:
                continue
            fresh.append(self._event(chat, preview, historical=not self._ready_posted))
        if fresh:
            rows = [row for row in fresh if row.get("kind") == "direct"]
            if policy is not None:
                rows = policy.keep(rows)
            if rows:
                post_events(self.load_cfg(), self.token, rows, not self._ready_posted)
        self._ready_posted = True

    def _refresh_connected(self, page: Any, chat: Dict[str, Any]) -> Optional[Dict[str, Any]]:
        ext = str(chat.get("id") or "").strip()
        if not ext:
            return None
        opened = self._open(page, ext)
        if not opened.get("ok"):
            return None
        messages = opened.get("messages") if isinstance(opened.get("messages"), list) else []
        if not messages:
            return None
        title = self._clean_name(str(opened.get("title") or chat.get("title") or "")) or ext
        chat_ext = str(opened.get("chat_ext") or ext)
        phone = str(opened.get("phone") or "")
        return {
            "ext_id": chat_ext,
            "kind": "group" if chat.get("group") else "direct",
            "title": title,
            "phone": phone,
            "history_gap": 1,
            "participants": [{"ext_id": chat_ext, "name": title, "phone": phone, "is_self": 0}],
            "messages": messages,
        }

    def _chats(self, page: Any) -> List[Dict[str, Any]]:
        try:
            rows = page.evaluate(SCRAPE_JS, self.kind)
        except Exception:
            return []
        return rows if isinstance(rows, list) else []

    def _event(self, chat: Dict[str, Any], preview: str, historical: bool) -> Dict[str, Any]:
        title = str(chat.get("title") or "")
        ext = str(chat.get("id") or title)
        phone = "".join(ch for ch in ext if ch.isdigit()) if self.kind == "whatsapp" else ""
        kind = "group" if chat.get("group") else "direct"
        return {
            "ext_id": ext,
            "kind": kind,
            "title": title,
            "phone": phone,
            "history_gap": 1 if historical else 0,
            "participants": [{"ext_id": ext, "name": title, "phone": phone, "is_self": 0}],
            "messages": [
                {
                    "ext_id": ext + ":" + hashlib.sha1(preview.encode("utf-8")).hexdigest()[:12],
                    "sender_ext": ext,
                    "sender_name": title,
                    "text": preview[:4000],
                    "sent_at": int(time.time()),
                    "direction": "in",
                }
            ],
        }

    def _do(self, page: Any, job: Dict[str, Any]) -> Dict[str, Any]:
        kind = str(job.get("kind") or "")
        data = job.get("payload") if isinstance(job.get("payload"), dict) else {}
        if kind == "login":
            return {"ok": self._signed_in(page), "session_ready": self._signed_in(page)}
        if not self._signed_in(page):
            return {"ok": False, "error": "not_signed_in"}
        if kind == "search":
            return self._search(page, str(data.get("query") or ""))
        if kind == "open":
            return self._open(page, str(data.get("peer_ext") or ""))
        if kind == "history":
            return self._history(page, str(data.get("chat_ext") or ""), bool(data.get("latest")), data)
        if kind == "send":
            if not self.snapshot().get("allow_send"):
                return {"ok": False, "error": "send_disabled"}
            return self._send(page, str(data.get("chat_ext") or ""), str(data.get("text") or ""))
        return {"ok": False, "error": "bad_op"}

    def _clean_name(self, name: str) -> str:
        name = (name or "").strip()
        for mark in ("Вы:", "You:", "你:"):
            if mark in name:
                name = name.split(mark, 1)[0].strip()
        for mark in (" · ", " • "):
            if mark in name:
                name = name.split(mark, 1)[0].strip()
        return name

    def _search(self, page: Any, query: str) -> Dict[str, Any]:
        people = []
        seen = set()
        q = query.strip().lower()
        rows = list(self._chats(page))
        if query.strip() and self.kind in ("whatsapp", "instagram"):
            try:
                page.evaluate(COVER_JS, False)
                if page.evaluate(SEARCH_CHAT_JS, query.strip()):
                    time.sleep(1.1)
                    rows.extend(self._chats(page))
                page.evaluate(CLEAR_SEARCH_JS)
            except Exception:
                pass
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
        for chat in rows:
            title = str(chat.get("title") or "")
            ext = str(chat.get("id") or "")
            phone = "".join(ch for ch in ext if ch.isdigit())
            blob = (title + " " + phone + " " + ext).lower()
            if q and q not in blob:
                continue
            if not ext or ext in seen:
                continue
            seen.add(ext)
            people.append({
                "peer_ext": ext,
                "name": self._clean_name(title),
                "phone": phone,
                "chat_ext": ext,
                "kind": "group" if chat.get("group") else "direct",
            })
        return {"ok": True, "people": people[:20]}

    def _open_chat(self, page: Any, chat_ext: str) -> bool:
        try:
            page.evaluate(COVER_JS, False)
            if self.kind == "whatsapp":
                for _ in range(24):
                    if page.evaluate(OPEN_CHAT_JS, chat_ext):
                        time.sleep(0.8)
                        self._wait_compose(page)
                        return True
                    if not page.evaluate(SCROLL_LIST_JS):
                        break
                    time.sleep(0.25)
                if page.evaluate(SEARCH_CHAT_JS, chat_ext):
                    time.sleep(0.8)
                    if page.evaluate(OPEN_CHAT_JS, chat_ext):
                        time.sleep(0.8)
                        page.evaluate(CLEAR_SEARCH_JS)
                        self._wait_compose(page)
                        return True
                    page.evaluate(CLEAR_SEARCH_JS)
                page.evaluate(COVER_JS, True)
                return False
            if "/direct/" not in str(page.url or ""):
                page.goto(self.url, wait_until="domcontentloaded", timeout=60000)
                time.sleep(1.2)
            want = (chat_ext or "").strip()
            clean = self._clean_name(want)
            if want.isdigit() and len(want) >= 8:
                page.goto("https://www.instagram.com/direct/t/" + want + "/", wait_until="domcontentloaded", timeout=60000)
                time.sleep(1.2)
                if "/direct/t/" + want in str(page.url or ""):
                    return True
            target = ""
            thread = ""
            for chat in self._chats(page):
                cid = str(chat.get("id") or "").strip()
                title = str(chat.get("title") or "").strip()
                if want in (cid, title) or clean in (cid, title) or (title and title in want) or (cid and len(cid) >= 8 and cid in want):
                    target = title or cid
                    thread = cid
                    break
            if not target and clean:
                try:
                    if page.evaluate(SEARCH_CHAT_JS, clean):
                        time.sleep(1.0)
                        for chat in self._chats(page):
                            title = str(chat.get("title") or "").strip()
                            cid = str(chat.get("id") or "").strip()
                            if clean in (cid, title) or (title and clean in title):
                                target = title or cid
                                thread = cid
                                break
                        page.evaluate(CLEAR_SEARCH_JS)
                except Exception:
                    pass
            if thread and thread.isdigit():
                page.goto("https://www.instagram.com/direct/t/" + thread + "/", wait_until="domcontentloaded", timeout=60000)
                time.sleep(1.2)
                return "/direct/t/" in str(page.url or "")
            if not target:
                page.evaluate(COVER_JS, True)
                return False
            page.get_by_text(target, exact=False).first.click(timeout=5000)
            time.sleep(1.2)
            return "/direct/t/" in str(page.url or "")
        except Exception:
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
            return False

    def _open(self, page: Any, peer_ext: str) -> Dict[str, Any]:
        if not self._open_chat(page, peer_ext):
            return {"ok": False, "error": "open_failed"}
        self._scroll_latest(page)
        messages = self._messages(page)
        if self.kind == "instagram" and not messages:
            time.sleep(1.4)
            self._scroll_latest(page)
            messages = self._messages(page)
        try:
            page.evaluate(COVER_JS, True)
        except Exception:
            pass
        phone = "".join(ch for ch in peer_ext if ch.isdigit()) if self.kind == "whatsapp" else ""
        title = peer_ext
        chat_ext = peer_ext
        if self.kind == "instagram":
            thread = self._thread_id(page)
            if thread:
                chat_ext = thread
            messages = self._drop_ig_chrome(page, self._without_inbox(page, messages))
        header = ""
        try:
            header = str(page.evaluate(
                """() => {
                  const node = document.querySelector('#main header span[title], #main header span[dir="auto"], [role="main"] header span[dir="auto"], [role="main"] header a span');
                  return node ? ((node.getAttribute('title') || node.textContent || '').trim()) : '';
                }"""
            ) or "")
        except Exception:
            header = ""
        if header:
            title = self._clean_name(header)
        else:
            for chat in self._chats(page):
                if str(chat.get("id") or "") == peer_ext or str(chat.get("title") or "") == peer_ext:
                    found = self._clean_name(str(chat.get("title") or ""))
                    if found:
                        title = found
                    break
        return {"ok": True, "chat_ext": chat_ext, "title": title, "phone": phone, "messages": messages}

    def _history(self, page: Any, chat_ext: str, latest: bool = False, opts: Any = None) -> Dict[str, Any]:
        if not self._open_chat(page, chat_ext):
            try:
                page.goto(self.url, wait_until="domcontentloaded", timeout=60000)
                time.sleep(2)
            except Exception:
                return {"ok": False, "error": "unknown_chat", "messages": []}
            if not self._open_chat(page, chat_ext):
                return {"ok": False, "error": "unknown_chat", "messages": []}
        if self.kind in ("whatsapp", "instagram"):
            self._scroll_latest(page)
            previous = ""
            stable = 0
            script = SCROLL_OLDER_JS if self.kind == "whatsapp" else SCROLL_IG_OLDER_JS
            for _ in range(0 if latest else 12):
                try:
                    page.evaluate(script)
                except Exception:
                    break
                time.sleep(1.2)
                try:
                    oldest = str(page.evaluate(OLDEST_ID_JS, self.kind) or "")
                except Exception:
                    break
                if oldest and oldest == previous:
                    time.sleep(1.5)
                    try:
                        oldest = str(page.evaluate(OLDEST_ID_JS, self.kind) or "")
                    except Exception:
                        break
                    if oldest == previous:
                        stable += 1
                        if stable >= 2:
                            break
                    else:
                        stable = 0
                else:
                    stable = 0
                previous = oldest or previous
            reached = stable >= 2
        else:
            reached = False
        opts = opts if isinstance(opts, dict) else {}
        defer = "skip_photos" in opts or "photo_limit" in opts or "photo_offset" in opts
        messages = self._messages(page, older=(not latest) and self.kind in ("whatsapp", "instagram"), photos=not defer)
        if self.kind == "instagram" and not messages:
            time.sleep(1.4)
            messages = self._messages(page, older=not latest, photos=not defer)
        if self.kind == "instagram":
            messages = self._drop_ig_chrome(page, self._without_inbox(page, messages))
        stats = {"photo_total": 0, "photo_taken": 0}
        if defer:
            try:
                offset = int(opts.get("photo_offset") or 0)
            except (TypeError, ValueError):
                offset = 0
            try:
                limit = int(opts.get("photo_limit") if opts.get("photo_limit") is not None else 8)
            except (TypeError, ValueError):
                limit = 8
            stats = self._attach_photos(page, messages, offset, limit, bool(opts.get("skip_photos")))
        if self.kind in ("whatsapp", "instagram"):
            self._scroll_latest(page)
        try:
            page.evaluate(COVER_JS, True)
        except Exception:
            pass
        return {"ok": True, "messages": messages, "reached_start": reached, **stats}

    def _thread_id(self, page: Any) -> str:
        path = self._path(page)
        if "/direct/t/" not in path:
            return ""
        return path.split("/direct/t/", 1)[1].strip("/").split("/")[0].split("?")[0]

    def _without_inbox(self, page: Any, messages: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
        titles = set()
        try:
            for chat in self._chats(page):
                title = self._clean_name(str(chat.get("title") or ""))
                if title:
                    titles.add(title)
        except Exception:
            titles = set()
        if not titles:
            return messages
        kept = []
        hits = 0
        for row in messages:
            text = self._clean_name(str(row.get("text") or ""))
            if text in titles:
                hits += 1
                continue
            kept.append(row)
        return kept if hits >= 2 else messages

    def _drop_ig_chrome(self, page: Any, messages: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
        labels = set()
        try:
            raw = page.evaluate(
                """() => {
                  const header = document.querySelector('[role="main"] header') || document.querySelector('header');
                  const out = [];
                  if (!header) return out;
                  (header.innerText || '').split('\\n').forEach((line) => {
                    const text = (line || '').trim();
                    if (text) out.push(text);
                  });
                  header.querySelectorAll('a[href]').forEach((link) => {
                    const href = (link.getAttribute('href') || '').split('?')[0];
                    const user = href.replace(/^\\/+|\\/+$/g, '');
                    if (user && user.indexOf('/') < 0 && user.indexOf('direct') !== 0) out.push(user);
                  });
                  return out;
                }"""
            ) or []
            for item in raw:
                cleaned = self._clean_name(str(item))
                if cleaned:
                    labels.add(cleaned)
        except Exception:
            labels = set()
        kept = []
        dropping = True
        for row in messages:
            text = str(row.get("text") or "").strip()
            clean = self._clean_name(text)
            username = bool(text) and text.replace(".", "").replace("_", "").isalnum() and text.isascii() and " " not in text and len(text) >= 6
            if dropping and (clean in labels or text in labels or username):
                continue
            dropping = False
            kept.append(row)
        return kept

    def _scroll_latest(self, page: Any) -> None:
        script = SCROLL_LATEST_JS if self.kind == "whatsapp" else SCROLL_IG_LATEST_JS
        previous = -1
        for _ in range(8):
            try:
                count = int(page.evaluate(script) or 0)
            except Exception:
                return
            time.sleep(0.35)
            if count <= previous and _ > 0:
                return
            previous = count

    def _messages(self, page: Any, older: bool = False, photos: bool = True) -> List[Dict[str, Any]]:
        try:
            rows = page.evaluate(MESSAGES_JS, [self.kind, "older" if older else "latest"])
        except Exception:
            return []
        if not isinstance(rows, list):
            return []
        if self.kind == "whatsapp":
            rows = self._fill_whatsapp_when(rows)
        if photos:
            self._attach_photos(page, rows)
        return rows

    def _attach_photos(
        self,
        page: Any,
        rows: List[Dict[str, Any]],
        offset: int = 0,
        limit: int = 8,
        skip: bool = False,
    ) -> Dict[str, int]:
        total = 0
        for row in rows:
            srcs = row.get("photo_srcs")
            if isinstance(srcs, list):
                total += len(srcs)
        taken = 0
        index = 0
        offset = max(0, offset)
        limit = max(0, limit)
        for row in reversed(rows):
            srcs = row.pop("photo_srcs", None)
            if not isinstance(srcs, list):
                continue
            attachments = []
            for src_index, src in enumerate(srcs):
                current = index
                index += 1
                if skip or current < offset or taken >= limit:
                    continue
                try:
                    data = str(page.evaluate(FETCH_PHOTO_JS, str(src)) or "")
                except Exception:
                    data = ""
                if not data:
                    continue
                attachments.append({
                    "kind": "photo",
                    "ext_id": (str(row.get("ext_id") or "") + "-" + str(src_index))[:128],
                    "name": "photo.jpg",
                    "data_base64": data,
                })
                taken += 1
            if attachments:
                row["attachments"] = attachments
                row["hasAttachment"] = True
        return {"photo_total": total, "photo_taken": taken}

    def _fill_whatsapp_when(self, rows: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
        parsed: List[Optional[tuple]] = []
        for row in rows:
            parsed.append(self._pre_parts(str(row.get("pre") or "")))
        for index, row in enumerate(rows):
            if parsed[index] is not None:
                continue
            clock = self._clock(str(row.get("clock") or ""))
            if not clock:
                found = re.findall(r"\b\d{1,2}:\d{2}\b", str(row.get("text") or "") + " " + str(row.get("html") or ""))
                if len(found) > 1:
                    clock = self._clock(found[-1])
            if not clock:
                continue
            prev = next((parsed[pos] for pos in range(index - 1, -1, -1) if parsed[pos]), None)
            nxt = next((parsed[pos] for pos in range(index + 1, len(rows)) if parsed[pos]), None)
            day = ""
            if prev:
                day = prev[1]
                if self._minutes(prev[0]) > self._minutes(clock):
                    day = nxt[1] if nxt and nxt[1] != prev[1] else self._shift_day(prev[1], 1)
            elif nxt:
                day = nxt[1]
                if self._minutes(clock) > self._minutes(nxt[0]):
                    day = self._shift_day(nxt[1], -1)
            if not day:
                continue
            row["pre"] = "[" + clock + ", " + day + "]"
            parsed[index] = (clock, day)
        return rows

    @staticmethod
    def _pre_parts(pre: str) -> Optional[tuple]:
        hit = re.search(r"\[(\d{1,2}:\d{2}),\s*(\d{1,2}\.\d{1,2}\.\d{4})\]", pre)
        if not hit:
            return None
        return (hit.group(1), hit.group(2))

    @staticmethod
    def _clock(raw: str) -> str:
        hit = re.fullmatch(r"(\d{1,2}):(\d{2})", raw.strip())
        if not hit:
            return ""
        return f"{int(hit.group(1)):02d}:{hit.group(2)}"

    @staticmethod
    def _minutes(clock: str) -> int:
        hour, minute = clock.split(":", 1)
        return int(hour) * 60 + int(minute)

    @staticmethod
    def _shift_day(day: str, delta: int) -> str:
        try:
            stamp = time.strptime(day, "%d.%m.%Y")
        except ValueError:
            return day
        moved = time.localtime(time.mktime(stamp) + delta * 86400)
        return time.strftime("%d.%m.%Y", moved)

    def _compose_selectors(self) -> List[str]:
        if self.kind == "whatsapp":
            return [
                '#main [data-testid="conversation-compose-box-input"]',
                '#main div[contenteditable="true"][data-tab="10"]',
                'footer div[contenteditable="true"]',
                'div[contenteditable="true"][role="textbox"]',
            ]
        return [
            'div[contenteditable="true"][role="textbox"]',
            'footer div[contenteditable="true"]',
            'div[contenteditable="true"][aria-label]',
        ]

    def _wait_compose(self, page: Any) -> None:
        for sel in self._compose_selectors():
            try:
                page.locator(sel).last.wait_for(state="visible", timeout=2500)
                return
            except Exception:
                continue

    def _compose_box(self, page: Any) -> Any:
        last_error: Optional[Exception] = None
        for sel in self._compose_selectors():
            box = page.locator(sel).last
            try:
                box.wait_for(state="visible", timeout=4000)
                return box
            except Exception as exc:
                last_error = exc
        if last_error is not None:
            raise last_error
        raise RuntimeError("compose_missing")

    def _click_compose(self, box: Any) -> None:
        try:
            box.click(timeout=4000)
        except Exception:
            box.click(timeout=3000, force=True)

    def _write_compose(self, page: Any, box: Any, text: str) -> None:
        self._click_compose(box)
        try:
            box.fill("")
        except Exception:
            page.keyboard.press("Meta+A")
            page.keyboard.press("Backspace")
        parts = text.replace("\r\n", "\n").replace("\r", "\n").split("\n")
        for index, part in enumerate(parts):
            if part:
                page.keyboard.insert_text(part)
            if index < len(parts) - 1:
                page.keyboard.press("Shift+Enter")

    def _submit_compose(self, page: Any) -> None:
        send = page.locator(
            'button[aria-label*="Send"], button[aria-label*="Отправить"], span[data-icon="send"]'
        ).last
        try:
            if send.count() > 0 and send.is_visible():
                send.click(timeout=2000, force=True)
                return
        except Exception:
            pass
        page.keyboard.press("Enter")

    def _compose_text(self, box: Any) -> str:
        try:
            return (box.inner_text() or "").strip()
        except Exception:
            return ""

    def _send(self, page: Any, chat_ext: str, text: str) -> Dict[str, Any]:
        if not text.strip():
            return {"ok": False, "error": "empty"}
        if not self._open_chat(page, chat_ext):
            return {"ok": False, "error": "unknown_chat"}
        try:
            try:
                page.bring_to_front()
            except Exception:
                pass
            page.evaluate(COVER_JS, False)
            box = self._compose_box(page)
            self._write_compose(page, box, text)
            self._submit_compose(page)
            time.sleep(0.8)
            if self._compose_text(box):
                self._submit_compose(page)
                time.sleep(0.6)
            if self._compose_text(box):
                raise RuntimeError("compose_not_cleared")
            page.evaluate(COVER_JS, True)
        except Exception as exc:
            print("send_failed", type(exc).__name__, str(exc).splitlines()[0][:200], flush=True)
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
            return {"ok": False, "error": "send_failed"}
        return {"ok": True, "provider_msg_id": chat_ext + ":" + str(int(time.time()))}
