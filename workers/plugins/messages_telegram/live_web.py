"""Personal Telegram Web session. The page stays covered after sign-in."""

from __future__ import annotations

import importlib.util
import re
import time
from pathlib import Path
from typing import Any, Dict, List, Optional

from workers.core.channel_farm import post_events

HANDLE_RE = re.compile(r"^@?[A-Za-z][A-Za-z0-9_]{3,31}$")
PEER_ID_RE = re.compile(r"^-?\d{5,}$")

_WA_LIVE = Path(__file__).resolve().parents[1] / "messages_whatsapp" / "live.py"
_SPEC = importlib.util.spec_from_file_location("messages_whatsapp_live", _WA_LIVE)
if _SPEC is None or _SPEC.loader is None:
    raise ImportError("messages_whatsapp live client missing")
_MOD = importlib.util.module_from_spec(_SPEC)
_SPEC.loader.exec_module(_MOD)

LiveWeb = _MOD.LiveWeb
COVER_JS = _MOD.COVER_JS

SCRAPE_JS = r"""
() => {
  const textOf = (el) => (el && (el.innerText || el.textContent) || '').trim();
  const chats = [];
  const seen = new Set();
  const handleOf = (text) => {
    const match = String(text || '').trim().match(/^@([A-Za-z0-9_]{4,32})(?:\s|$)/);
    return match ? match[1] : '';
  };
  const push = (id, title, preview, group) => {
    id = String(id || '').trim();
    title = String(title || '').trim();
    preview = String(preview || '').trim();
    if (!id && title) id = title;
    if (!id || seen.has(id) || !title) return;
    seen.add(id);
    chats.push({
      id,
      title,
      preview,
      group: !!group,
      username: handleOf(preview),
    });
  };
  const globalTitle = /global|глобальн|全局|public chats|публичн|channels and groups|каналы и групп/i;
  const groupTitle = (group) => textOf(group && group.querySelector('.search-group__title, .menu-section-title, .section-name, h3, .name'));
  const contactGroups = Array.from(document.querySelectorAll('.search-group.search-group-contacts')).filter((group) => {
    return !group.classList.contains('hide')
      && !group.classList.contains('search-group-people')
      && !group.classList.contains('search-group-recent');
  });
  const globalGroups = new Set();
  contactGroups.forEach((group, index) => {
    if (globalTitle.test(groupTitle(group)) || (contactGroups.length > 1 && index === contactGroups.length - 1)) {
      globalGroups.add(group);
    }
  });
  const isDialog = (row) => {
    if (row.closest('.search-group-messages, .search-group-people, .search-group-recent')) return false;
    const group = row.closest('.search-group');
    if (group && globalGroups.has(group)) return false;
    if (group && globalTitle.test(groupTitle(group))) return false;
    if (row.matches('a.chatlist-chat, .chatlist-chat, .ListItem.Chat')) return true;
    return !!group && !globalGroups.has(group);
  };
  document.querySelectorAll('a.chatlist-chat, .chatlist-chat, .ListItem.Chat, .search-group a, .search-group .ListItem, .search-group [data-peer-id]').forEach((row) => {
    if (!isDialog(row)) return;
    const id = row.getAttribute('data-peer-id')
      || (row.closest('[data-peer-id]') && row.closest('[data-peer-id]').getAttribute('data-peer-id'))
      || '';
    const title = textOf(row.querySelector('.peer-title, .user-title, .fullName, .info .title h3, .info .title'));
    const preview = textOf(row.querySelector('.dialog-subtitle, .row-subtitle, .subtitle, .info .subtitle'));
    const group = (id && id.charAt(0) === '-')
      || /group|channel|групп|канал/i.test(row.className + ' ' + (row.getAttribute('aria-label') || ''));
    push(id || title, title, preview, group);
  });
  return chats.slice(0, 40);
}
"""

MESSAGES_JS = """
() => {
  const out = [];
  const seen = new Set();
  const chats = Array.from(document.querySelectorAll('#column-center .chat, .chat.tabs-tab, .chat'));
  const root = chats.find((chat) => chat.classList.contains('active') && !chat.classList.contains('hide') && chat.querySelector('.bubbles, .bubble[data-mid]'))
    || document.querySelector('#column-center .chat.active .bubbles, .chat.tabs-tab.active, .chat.active')
    || document;
  const dropChrome = (node) => {
    node.querySelectorAll('script,style,svg,img,video,canvas,button,.time,.time-inner,.message-time,time,.bubble-beside-button,.tgico,i.icon,i.tgico').forEach((n) => n.remove());
    node.querySelectorAll('i, span, div').forEach((n) => {
      const raw = (n.textContent || '').replace(/\\s+/g, '');
      if (raw && /^[\\uE000-\\uF8FF]+$/.test(raw)) n.remove();
    });
  };
  const stripJunk = (value) => String(value || '')
    .replace(/[\\uE000-\\uF8FF]/g, '')
    .replace(/Forwarded from\\s*\\n+/gi, 'Forwarded from ')
    .replace(/[ \\t]+\\n/g, '\\n')
    .replace(/\\n{3,}/g, '\\n\\n')
    .trim();
  const cleanHtml = (el) => {
    if (!el) return '';
    const clone = el.cloneNode(true);
    dropChrome(clone);
    return stripJunk(clone.innerHTML || '');
  };
  const plainOf = (el) => {
    if (!el) return '';
    const clone = el.cloneNode(true);
    dropChrome(clone);
    return stripJunk(clone.innerText || clone.textContent || '');
  };
  const stampOf = (node) => {
    const raw = Number(node.getAttribute('data-timestamp') || node.getAttribute('data-time') || '');
    if (raw > 1000000000000) return Math.floor(raw / 1000);
    if (raw > 1000000000) return Math.floor(raw);
    const time = node.querySelector('.time-inner, .time, .message-time, time');
    if (!time) return 0;
    const stamp = Date.parse(time.getAttribute('datetime') || time.getAttribute('title') || '');
    if (!Number.isNaN(stamp)) return Math.floor(stamp / 1000);
    return 0;
  };
  const nodes = root.querySelectorAll('.bubbles .bubble[data-mid], .bubble[data-mid], .Message[data-message-id]');
  nodes.forEach((node, index) => {
    const id = (node.getAttribute('data-mid') || node.getAttribute('data-message-id') || ('tg-' + index)).trim();
    if (!id || seen.has(id)) return;
    if (node.classList.contains('service') || node.classList.contains('is-date')) return;
    const body = node.querySelector('.message, .text-content, .content-inner, .bubble-content') || node;
    const text = plainOf(body);
    const media = node.querySelector('.media-photo, .media-video, .document, .attachment, .album-item, audio, .audio');
    const photoSrcs = [];
    node.querySelectorAll('.media-photo img, .album-item img, img.media-photo').forEach((img) => {
      const src = (img.currentSrc || img.getAttribute('src') || '').trim();
      if (src && photoSrcs.indexOf(src) < 0) photoSrcs.push(src);
    });
    if (!text && !media && !photoSrcs.length) return;
    seen.add(id);
    const own = node.classList.contains('is-out') || node.classList.contains('own') || !!node.closest('.own');
    const edited = /\\bedited\\b|изменено|已编辑/i.test((node.innerText || '') + ' ' + (node.getAttribute('aria-label') || ''));
    out.push({
      ext_id: id.slice(0, 128),
      text: (text || '[attachment]').slice(0, 4000),
      html: cleanHtml(body).slice(0, 8000),
      pre: '',
      direction: own ? 'out' : 'in',
      sender_name: own ? 'Owner' : '',
      sent_at: stampOf(node),
      edited: edited ? 1 : 0,
      hasAttachment: !!media || photoSrcs.length > 0,
      photo_srcs: photoSrcs,
    });
  });
  return out.slice(-80);
}
"""

SEARCH_JS = """
(query) => {
  const box = document.querySelector('input.input-search-input, .input-search input, #telegram-search-input, input[type="text"]');
  if (!box) return false;
  box.focus();
  box.value = query;
  box.dispatchEvent(new Event('input', {bubbles: true}));
  box.dispatchEvent(new InputEvent('input', {bubbles: true, data: query, inputType: 'insertText'}));
  return true;
}
"""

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

CLEAR_SEARCH_JS = """
() => {
  const box = document.querySelector('input.input-search-input, .input-search input, #telegram-search-input, input[type="text"]');
  if (!box) return false;
  box.focus();
  box.value = '';
  box.dispatchEvent(new Event('input', {bubbles: true}));
  const clear = document.querySelector('.input-search .btn-icon, .btn-clear');
  if (clear) clear.click();
  return true;
}
"""

OPEN_JS = """
(chatExt) => {
  const want = String(chatExt || '').trim();
  if (!want) return false;
  const rows = document.querySelectorAll('a.chatlist-chat, .chatlist-chat, .ListItem.Chat, [data-peer-id]');
  for (const row of rows) {
    const id = row.getAttribute('data-peer-id')
      || (row.closest('[data-peer-id]') && row.closest('[data-peer-id]').getAttribute('data-peer-id'))
      || '';
    const titleNode = row.querySelector('.peer-title, .user-title, .fullName, .info .title');
    const title = ((titleNode && (titleNode.textContent || '')) || '').trim();
    if (id === want || title === want) {
      row.scrollIntoView({block: 'center'});
      row.click();
      return true;
    }
  }
  return false;
}
"""

CURRENT_JS = """
() => {
  const hash = String(location.hash || '').replace(/^#\\/?/, '').trim();
  const chats = Array.from(document.querySelectorAll('#column-center .chat, .chat.tabs-tab, .chat'));
  const pane = chats.find((chat) => chat.classList.contains('active') && !chat.classList.contains('hide') && chat.querySelector('.bubbles, .peer-title'));
  const active = document.querySelector(
    '.chatlist-chat.active, a.chatlist-chat.active, .chatlist-chat.is-active, .ListItem.Chat.active, .ListItem.active'
  );
  let id = '';
  if (active) {
    id = active.getAttribute('data-peer-id')
      || (active.closest('[data-peer-id]') && active.closest('[data-peer-id]').getAttribute('data-peer-id'))
      || '';
  }
  const titleNode = (pane && pane.querySelector('.peer-title, .user-title, .top .peer-title'))
    || document.querySelector('.chat.tabs-tab.active .peer-title, #column-center .chat.active .peer-title, .chat.active .peer-title');
  const title = titleNode ? String(titleNode.textContent || '').trim() : '';
  const paneId = pane ? (pane.getAttribute('data-peer-id') || (pane.querySelector('[data-peer-id]') && pane.querySelector('[data-peer-id]').getAttribute('data-peer-id')) || '') : '';
  return {hash, id: paneId || id, title};
}
"""

SCROLL_OLDER_JS = """
() => {
  const chats = Array.from(document.querySelectorAll('#column-center .chat, .chat.tabs-tab, .chat'));
  const pane = chats.find((chat) => chat.classList.contains('active') && !chat.classList.contains('hide') && chat.querySelector('.bubbles')) || document;
  const scroller = pane.querySelector('.bubbles .scrollable, .scrollable.scrollable-y, .bubbles-scrollable, .MessageList, .bubbles');
  if (!scroller) return 0;
  scroller.scrollTop = 0;
  return pane.querySelectorAll('.bubble[data-mid], .Message[data-message-id]').length;
}
"""

SCROLL_LATEST_JS = """
() => {
  const chats = Array.from(document.querySelectorAll('#column-center .chat, .chat.tabs-tab, .chat'));
  const pane = chats.find((chat) => chat.classList.contains('active') && !chat.classList.contains('hide') && chat.querySelector('.bubbles')) || document;
  const down = pane.querySelector('.bubbles-corner-button, .bubbles-go-down, .bubble-go-down, .scroll-down');
  if (down) down.click();
  const scrollers = Array.from(pane.querySelectorAll('.bubbles .scrollable, .scrollable.scrollable-y, .bubbles-scrollable, .MessageList, .bubbles'));
  scrollers.forEach((scroller) => {
    if (scroller.scrollHeight > scroller.clientHeight) scroller.scrollTop = scroller.scrollHeight;
  });
  return pane.querySelectorAll('.bubble[data-mid], .Message[data-message-id]').length;
}
"""


class LiveTelegramWeb(LiveWeb):
    def __init__(self, profile: Path, token: str, load_cfg, window_shift: int = 0):
        super().__init__(
            "telegram",
            "https://web.telegram.org/k/",
            profile,
            token,
            load_cfg,
            window_shift,
        )

    def _signed_in(self, page: Any) -> bool:
        try:
            if page.locator(".has-auth-pages, .page-signQR, [class*='pageSignQR']").count() > 0:
                return False
            if page.locator("a.chatlist-chat, .chatlist-chat, .ListItem.Chat").count() > 0:
                return True
            return page.locator(".input-message-input, #editable-message-text").count() > 0
        except Exception:
            return False

    def _chats(self, page: Any) -> List[Dict[str, Any]]:
        try:
            rows = page.evaluate(SCRAPE_JS)
        except Exception:
            return []
        return rows if isinstance(rows, list) else []

    def _messages(self, page: Any, photos: bool = True) -> List[Dict[str, Any]]:
        try:
            rows = page.evaluate(MESSAGES_JS)
        except Exception:
            return []
        rows = rows if isinstance(rows, list) else []
        if not photos:
            return rows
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

    def _scroll_latest(self, page: Any) -> None:
        try:
            page.evaluate(SCROLL_LATEST_JS)
            time.sleep(0.45)
        except Exception:
            pass

    def _collect_messages(self, page: Any, photos: bool = True) -> List[Dict[str, Any]]:
        found: Dict[str, Dict[str, Any]] = {}
        for row in self._messages(page, photos):
            ext = str(row.get("ext_id") or "").strip()
            if ext:
                found[ext] = row
        rows = list(found.values())
        rows.sort(key=lambda row: (int(row.get("sent_at") or 0), str(row.get("ext_id") or "")))
        return rows

    def _tick(self, page: Any) -> None:
        if self.policy is None or not self.policy.connected_only():
            super()._tick(page)
            return
        ready = self._signed_in(page)
        if not ready:
            self.set_state(phase="need_login", need_login=True, need_qr=True, session_ready=False, covered=False, detail="waiting_for_login")
            return
        covered = self._cover_pages(page)
        self.set_state(phase="ready", need_login=False, need_qr=False, session_ready=True, covered=covered, detail="signed_in")
        chats = self._chats(page)
        fresh = []
        for chat in chats:
            key = str(chat.get("id") or "")
            preview = " ".join(str(chat.get("preview") or "").split())
            if not key or self._seen.get(key) == preview:
                continue
            self._seen[key] = preview
            if not preview or not self.policy.allows(key):
                continue
            fresh.append(chat)
        rows = []
        for chat in fresh:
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

    def _refresh_connected(self, page: Any, chat: Dict[str, Any]) -> Optional[Dict[str, Any]]:
        ext = str(chat.get("id") or "").strip()
        title = self._clean_name(str(chat.get("title") or ""))
        if not ext or not self._open_chat(page, ext, title) or not self._matches_open(page, ext, title):
            return None
        self._scroll_latest(page)
        messages = self._collect_messages(page)
        if not messages:
            return None
        return {
            "ext_id": ext,
            "kind": "group" if chat.get("group") else "direct",
            "title": title or ext,
            "phone": "",
            "history_gap": 1,
            "participants": [{"ext_id": ext, "name": title or ext, "phone": "", "is_self": 0}],
            "messages": messages,
        }

    def _do(self, page: Any, job: Dict[str, Any]) -> Dict[str, Any]:
        kind = str(job.get("kind") or "")
        data = job.get("payload") if isinstance(job.get("payload"), dict) else {}
        if kind == "open":
            if not self._signed_in(page):
                return {"ok": False, "error": "not_signed_in"}
            target = str(data.get("chat_ext") or data.get("peer_ext") or "").strip()
            name = str(data.get("name") or "").strip()
            return self._open_target(page, target, name)
        if kind == "history":
            return self._history(page, str(data.get("chat_ext") or ""), bool(data.get("latest")), data)
        return super()._do(page, job)

    def _opened(self, page: Any) -> bool:
        try:
            if self._messages(page):
                return True
            return page.locator(".input-message-input, #editable-message-text").count() > 0
        except Exception:
            return False

    def _current(self, page: Any) -> Dict[str, str]:
        try:
            row = page.evaluate(CURRENT_JS)
        except Exception:
            return {"hash": "", "id": "", "title": ""}
        if not isinstance(row, dict):
            return {"hash": "", "id": "", "title": ""}
        return {
            "hash": str(row.get("hash") or "").strip(),
            "id": str(row.get("id") or "").strip(),
            "title": str(row.get("title") or "").strip(),
        }

    def _same_label(self, left: str, right: str) -> bool:
        a = self._clean_name(left).lower()
        b = self._clean_name(right).lower()
        if not a or not b:
            return False
        return a == b or a in b or b in a

    def _matches_open(self, page: Any, want: str, label: str = "") -> bool:
        cur = self._current(page)
        want_id = (want or "").strip().lstrip("@")
        hashed = cur["hash"].lstrip("@")
        peer = cur["id"]
        title = cur["title"]
        if want_id and (peer == want_id or hashed == want_id):
            return True
        if label and title and self._same_label(label, title):
            if want_id and PEER_ID_RE.match(want_id):
                known = peer or (hashed if PEER_ID_RE.match(hashed) else "")
                if known and known != want_id:
                    return False
            return True
        return False

    def _open_target(self, page: Any, chat_ext: str, name: str = "") -> Dict[str, Any]:
        if not self._open_chat(page, chat_ext, name):
            return {"ok": False, "error": "open_failed"}
        if not self._matches_open(page, chat_ext, name):
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
            return {"ok": False, "error": "open_failed"}
        self._scroll_latest(page)
        messages = self._collect_messages(page)
        cur = self._current(page)
        try:
            page.evaluate(COVER_JS, True)
        except Exception:
            pass
        title = name or chat_ext
        header = self._clean_name(cur.get("title") or "")
        if header:
            title = header
        opened = cur.get("id") or cur.get("hash").lstrip("@") or chat_ext
        if PEER_ID_RE.match(chat_ext) and PEER_ID_RE.match(opened) and opened != chat_ext:
            return {"ok": False, "error": "open_failed"}
        return {"ok": True, "chat_ext": chat_ext, "title": title, "phone": "", "messages": messages}

    def _search(self, page: Any, query: str) -> Dict[str, Any]:
        people = []
        seen = set()
        raw = query.strip()
        q = raw.lower().lstrip("@")
        rows = list(self._chats(page))
        if raw:
            typed = raw
            if HANDLE_RE.match(raw) and not raw.startswith("@"):
                typed = "@" + raw
            try:
                page.evaluate(COVER_JS, False)
                if page.evaluate(SEARCH_JS, typed):
                    time.sleep(2.4 if HANDLE_RE.match(raw) else 1.4)
                    rows.extend(self._chats(page))
                page.evaluate(CLEAR_SEARCH_JS)
                time.sleep(0.4)
            except Exception:
                pass
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
        for chat in rows:
            title = str(chat.get("title") or "")
            ext = str(chat.get("id") or "")
            username = str(chat.get("username") or "").strip().lstrip("@")
            blob = (title + " " + ext + " " + username).lower()
            handle_hit = bool(username) and q == username.lower()
            if q and q not in blob and not handle_hit:
                continue
            if not ext or ext in seen:
                continue
            seen.add(ext)
            people.append({
                "peer_ext": ext,
                "name": self._clean_name(title),
                "phone": "",
                "username": username,
                "chat_ext": ext,
                "kind": "group" if chat.get("group") else "direct",
                "dialog": True,
            })
        return {"ok": True, "people": people[:20]}

    def _open_chat(self, page: Any, chat_ext: str, name: str = "") -> bool:
        try:
            page.evaluate(COVER_JS, False)
            want = (chat_ext or "").strip()
            label = (name or "").strip()
            if want and page.evaluate(OPEN_JS, want):
                time.sleep(0.8)
                if self._opened(page) and self._matches_open(page, want, label):
                    return True
            if label and label != want and page.evaluate(OPEN_JS, label):
                time.sleep(0.8)
                if self._opened(page) and self._matches_open(page, want, label):
                    return True
            if PEER_ID_RE.match(want):
                page.goto("https://web.telegram.org/k/#" + want, wait_until="domcontentloaded", timeout=8000)
                time.sleep(1.0)
                if self._opened(page) and self._matches_open(page, want, label):
                    return True
            handle = want.lstrip("@")
            if HANDLE_RE.match(want) or HANDLE_RE.match(handle):
                page.goto("https://web.telegram.org/k/#@" + handle, wait_until="domcontentloaded", timeout=8000)
                time.sleep(1.0)
                if self._opened(page) and self._matches_open(page, want, label):
                    return True
            for query in (label, want):
                if not query:
                    continue
                typed = query
                if HANDLE_RE.match(query) and not query.startswith("@"):
                    typed = "@" + query
                if not page.evaluate(SEARCH_JS, typed):
                    continue
                time.sleep(1.2)
                opened = bool(page.evaluate(OPEN_JS, want) or (label and page.evaluate(OPEN_JS, label)))
                page.evaluate(CLEAR_SEARCH_JS)
                if opened:
                    time.sleep(0.8)
                    if self._opened(page) and self._matches_open(page, want, label):
                        return True
            page.evaluate(COVER_JS, True)
            return False
        except Exception:
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
            return False

    def _history(self, page: Any, chat_ext: str, latest: bool = False, opts: Any = None) -> Dict[str, Any]:
        if not self._open_chat(page, chat_ext) or not self._matches_open(page, chat_ext):
            return {"ok": False, "error": "unknown_chat", "messages": []}
        opts = opts if isinstance(opts, dict) else {}
        defer = "skip_photos" in opts or "photo_limit" in opts or "photo_offset" in opts
        self._scroll_latest(page)
        found: Dict[str, Dict[str, Any]] = {}
        for row in self._collect_messages(page, photos=not defer):
            found[str(row.get("ext_id") or "")] = row
        if not latest:
            oldest = ""
            stable = 0
            for _ in range(12):
                try:
                    page.evaluate(SCROLL_OLDER_JS)
                except Exception:
                    break
                time.sleep(0.7)
                for row in self._collect_messages(page, photos=not defer):
                    found[str(row.get("ext_id") or "")] = row
                ids = [key for key in found if key.isdigit()]
                current = min(ids, key=lambda key: int(key)) if ids else ""
                if current == oldest:
                    stable += 1
                    if stable >= 2:
                        break
                else:
                    stable = 0
                    oldest = current
            self._scroll_latest(page)
            for row in self._collect_messages(page, photos=not defer):
                found[str(row.get("ext_id") or "")] = row
        messages = [row for key, row in found.items() if key]
        messages.sort(key=lambda row: (int(row.get("sent_at") or 0), str(row.get("ext_id") or "")))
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
        try:
            page.evaluate(COVER_JS, True)
        except Exception:
            pass
        return {"ok": True, "messages": messages, **stats}

    def _send(self, page: Any, chat_ext: str, text: str) -> Dict[str, Any]:
        if not text.strip():
            return {"ok": False, "error": "empty"}
        if not self._open_chat(page, chat_ext):
            return {"ok": False, "error": "unknown_chat"}
        try:
            box = page.locator('.input-message-input, #editable-message-text, div[contenteditable="true"]').last
            box.click(timeout=5000)
            box.fill(text)
            page.keyboard.press("Enter")
            time.sleep(0.8)
            page.evaluate(COVER_JS, True)
        except Exception:
            try:
                page.evaluate(COVER_JS, True)
            except Exception:
                pass
            return {"ok": False, "error": "send_failed"}
        return {"ok": True, "provider_msg_id": chat_ext + ":" + str(int(time.time()))}
