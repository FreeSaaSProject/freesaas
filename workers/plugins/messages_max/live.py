"""Headed Chromium session on web.max.ru. Playwright stays on the worker thread."""
from __future__ import annotations

import base64
import json
import queue
import threading
import time
import urllib.request
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional

PLUGIN_DIR = Path(__file__).resolve().parent
MAX_URL = "https://web.max.ru"


class LiveMax:
    def __init__(
        self,
        profile: Path,
        on_event: Callable[[Dict[str, Any]], None],
        log: Callable[[str], None],
        on_tick: Optional[Callable[[], None]] = None,
        window_shift: int = 0,
    ):
        self.profile = profile
        self.on_event = on_event
        self.log = log
        self.on_tick = on_tick
        self.window_shift = max(0, int(window_shift))
        self.events: "queue.Queue[Dict[str, Any]]" = queue.Queue()
        self.jobs: "queue.Queue[Dict[str, Any]]" = queue.Queue()
        self.lock = threading.Lock()
        self.state: Dict[str, Any] = {
            "phase": "starting",
            "need_qr": True,
            "session_ready": False,
            "allow_send": False,
            "mode": "live",
            "detail": "",
            "events": 0,
            "hidden": False,
            "covered": False,
            "event_types": [],
        }
        self._stop = False
        self._page = None
        self._synced = False
        self._hidden = False
        self._hide_at = 0.0
        self._reloaded = False
        self.event_count = 0
        self.event_types: List[str] = []

    def snapshot(self) -> Dict[str, Any]:
        with self.lock:
            return dict(self.state)

    def set_state(self, **fields: Any) -> None:
        with self.lock:
            self.state.update(fields)

    def stop(self) -> None:
        self._stop = True

    def submit_send(self, payload: Dict[str, Any], timeout: float = 20.0) -> Dict[str, Any]:
        done = threading.Event()
        box: Dict[str, Any] = {}
        self.jobs.put({"kind": "send", "payload": payload, "done": done, "box": box})
        if not done.wait(timeout):
            return {"ok": False, "error": "send_timeout"}
        return box or {"ok": False, "error": "send_failed"}

    def submit_history(self, payload: Dict[str, Any], timeout: float = 78.0) -> Dict[str, Any]:
        done = threading.Event()
        box: Dict[str, Any] = {}
        self.jobs.put({"kind": "history", "payload": payload, "done": done, "box": box})
        if not done.wait(timeout):
            return {"ok": False, "error": "history_timeout"}
        return box or {"ok": False, "error": "history_failed"}

    def submit_search(self, payload: Dict[str, Any], timeout: float = 20.0) -> Dict[str, Any]:
        done = threading.Event()
        box: Dict[str, Any] = {}
        self.jobs.put({"kind": "search", "payload": payload, "done": done, "box": box})
        if not done.wait(timeout):
            return {"ok": False, "error": "search_timeout", "people": []}
        return box or {"ok": False, "error": "search_failed", "people": []}

    def submit_open(self, payload: Dict[str, Any], timeout: float = 55.0) -> Dict[str, Any]:
        done = threading.Event()
        box: Dict[str, Any] = {}
        self.jobs.put({"kind": "open", "payload": payload, "done": done, "box": box})
        if not done.wait(timeout):
            return {"ok": False, "error": "open_timeout"}
        return box or {"ok": False, "error": "open_failed"}

    def run(self, allow_send: bool) -> None:
        self.set_state(allow_send=bool(allow_send))
        try:
            from playwright.sync_api import sync_playwright
        except ImportError:
            self.set_state(phase="error", detail="playwright_missing", need_qr=False)
            while not self._stop:
                time.sleep(0.5)
            return

        monitor = (PLUGIN_DIR / "max-codec.js").read_text(encoding="utf-8") + "\n" + (
            PLUGIN_DIR / "max-monitor.js"
        ).read_text(encoding="utf-8") + "\n" + (
            PLUGIN_DIR / "privacy.js"
        ).read_text(encoding="utf-8")
        self.profile.mkdir(parents=True, exist_ok=True)
        with sync_playwright() as pw:
            context = pw.chromium.launch_persistent_context(
                str(self.profile),
                headless=False,
                viewport={"width": 1100, "height": 800},
                args=[
                    "--disable-blink-features=AutomationControlled",
                    "--window-position=%d,%d" % (80 + self.window_shift * 40, 60 + self.window_shift * 40),
                    "--window-size=1100,800",
                ],
            )
            page = context.pages[0] if context.pages else context.new_page()
            self._page = page

            def bridge(event: Any) -> None:
                if isinstance(event, dict):
                    self.events.put(event)

            page.expose_function("__fsMaxPost", bridge)
            page.add_init_script(monitor)
            page.goto(MAX_URL, wait_until="domcontentloaded", timeout=60000)
            self._ensure_monitor(page, monitor)
            self.set_state(phase="need_qr", need_qr=True, detail="waiting_for_qr")
            self.log("MAX window open")
            while not self._stop:
                self._drain_jobs(page)
                self._drain_events()
                self._probe(page, monitor)
                if self.on_tick is not None:
                    try:
                        self.on_tick()
                    except Exception:
                        pass
                try:
                    page.wait_for_timeout(200)
                except Exception as exc:  # noqa: BLE001
                    self.set_state(phase="error", detail=str(exc)[:180], session_ready=False)
                    break
            try:
                context.close()
            except Exception:
                pass

    def _drain_events(self) -> None:
        while True:
            try:
                event = self.events.get_nowait()
            except queue.Empty:
                return
            kind = str(event.get("type") or "")
            payload = event.get("payload") if isinstance(event.get("payload"), dict) else {}
            self.event_count += 1
            self.event_types = (self.event_types + [kind])[-12:]
            self.set_state(events=self.event_count, event_types=list(self.event_types))
            if kind in {"auth_ready", "chats_synced"} or (kind == "auth_check" and payload.get("hasToken")):
                self._mark_ready()
            elif kind == "ws_closed" and not self.snapshot().get("session_ready"):
                self.set_state(session_ready=False, detail="socket_closed")
            if kind == "chats_snapshot":
                self._synced = True
                self.on_event({"type": "chats_snapshot", "payload": payload})
            elif kind == "new_message":
                self.on_event({"type": "new_message", "payload": payload})

    def _mark_ready(self) -> None:
        self.set_state(phase="ready", need_qr=False, session_ready=True, detail="signed_in")
        self._set_privacy(True)
        if self._page is not None and not self._hidden and time.time() - self._hide_at > 8:
            self._hide_at = time.time()
            self._hide(self._page)

    def _known_names(self, page: Any) -> Dict[str, str]:
        try:
            names = page.evaluate("() => window.__fsMaxUserNames ? window.__fsMaxUserNames() : {}")
        except Exception:
            return {}
        if not isinstance(names, dict):
            return {}
        out: Dict[str, str] = {}
        for key, value in names.items():
            text = str(value or "").strip()
            if text:
                out[str(key)] = text
        return out

    def _ask_names(self, page: Any, ids: List[str]) -> Dict[str, str]:
        wanted = []
        seen = set()
        for item in ids:
            value = str(item or "").strip()
            if value and value not in seen:
                seen.add(value)
                wanted.append(value)
        names = self._known_names(page)
        missing = [item for item in wanted if item not in names]
        if missing:
            try:
                page.evaluate(
                    "(ids) => window.__fsMaxAskNames ? window.__fsMaxAskNames(ids) : false",
                    missing[:40],
                )
            except Exception:
                return names
            for _ in range(8):
                page.wait_for_timeout(400)
                names = self._known_names(page)
                if all(item in names for item in missing):
                    break
        return names

    def fill_sender_names(self, chats: List[Dict[str, Any]]) -> None:
        page = self._page
        if page is None:
            return
        missing: List[str] = []
        for chat in chats:
            for message in chat.get("messages") or []:
                if not isinstance(message, dict):
                    continue
                if message.get("forwarded") and not str(message.get("forward_from") or "").strip() and str(message.get("forward_sender") or "").strip():
                    missing.append(str(message.get("forward_sender")))
                if str(message.get("sender_name") or "").strip():
                    continue
                sender = str(message.get("sender_ext") or "").strip()
                if sender:
                    missing.append(sender)
        names = self._ask_names(page, missing) if missing else self._known_names(page)
        for chat in chats:
            for message in chat.get("messages") or []:
                if not isinstance(message, dict):
                    continue
                if not str(message.get("sender_name") or "").strip():
                    known = names.get(str(message.get("sender_ext") or "").strip(), "")
                    if known:
                        message["sender_name"] = known
                if message.get("forwarded") and not str(message.get("forward_from") or "").strip():
                    known = names.get(str(message.get("forward_sender") or "").strip(), "")
                    if known:
                        message["forward_from"] = known

    def _download_photo(self, page: Any, url: str) -> str:
        raw = b""
        try:
            req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"})
            with urllib.request.urlopen(req, timeout=15) as resp:
                raw = resp.read(6000001)
        except Exception:
            raw = b""
        if not raw or len(raw) > 6000000:
            try:
                encoded = page.evaluate(
                    """async (url) => {
                      const res = await fetch(url);
                      if (!res.ok) return '';
                      const buf = await res.arrayBuffer();
                      if (buf.byteLength > 6000000) return '';
                      const bytes = new Uint8Array(buf);
                      let bin = '';
                      for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
                      return btoa(bin);
                    }""",
                    url,
                )
            except Exception:
                encoded = ""
            return str(encoded or "")
        return base64.b64encode(raw).decode("ascii")

    def _photo_rows(self, rows: List[Any]) -> List[Dict[str, Any]]:
        found: List[Dict[str, Any]] = []
        for row in reversed(rows):
            if not isinstance(row, dict):
                continue
            for att in row.get("attaches") or row.get("attachments") or []:
                if isinstance(att, dict):
                    found.append(att)
        return found

    def _fill_row_photos(self, page: Any, rows: List[Any], offset: int = 0, limit: int = 16) -> Dict[str, int]:
        photos = self._photo_rows(rows)
        total = len(photos)
        offset = max(0, offset)
        limit = max(0, limit)
        taken = 0
        index = 0
        for row in reversed(rows):
            if not isinstance(row, dict):
                continue
            attachments = []
            for att in row.get("attaches") or row.get("attachments") or []:
                if not isinstance(att, dict):
                    continue
                current = index
                index += 1
                if current < offset or taken >= limit:
                    continue
                url = str(att.get("url") or att.get("baseUrl") or "").strip()
                item = {
                    "kind": "photo",
                    "ext_id": str(att.get("ext_id") or att.get("photoId") or "")[:128],
                    "name": str(att.get("name") or "photo.jpg"),
                }
                data = str(att.get("data_base64") or "")
                if not data and url:
                    data = self._download_photo(page, url)
                if data:
                    item["data_base64"] = data
                    attachments.append(item)
                    taken += 1
            if attachments:
                row["attachments"] = attachments
                row["hasAttachment"] = True
        return {"photo_total": total, "photo_taken": taken}

    def fill_chat_photos(self, chats: List[Dict[str, Any]]) -> None:
        page = self._page
        if page is None:
            return
        for chat in chats:
            for message in chat.get("messages") or []:
                if not isinstance(message, dict):
                    continue
                kept = []
                for att in message.get("attachments") or []:
                    if not isinstance(att, dict):
                        continue
                    if not att.get("data_base64") and att.get("url"):
                        att["data_base64"] = self._download_photo(page, str(att.get("url")))
                    att.pop("url", None)
                    if att.get("data_base64"):
                        kept.append(att)
                if kept:
                    message["attachments"] = kept

    def _fill_row_names(self, page: Any, rows: List[Any]) -> None:
        missing: List[str] = []
        for row in rows:
            if not isinstance(row, dict):
                continue
            if not str(row.get("senderName") or "").strip() and str(row.get("senderId") or "").strip():
                missing.append(str(row.get("senderId")))
            if row.get("forwarded") and not str(row.get("forwardFrom") or "").strip() and str(row.get("forwardSenderId") or "").strip():
                missing.append(str(row.get("forwardSenderId")))
        if not missing:
            return
        names = self._ask_names(page, missing)
        for row in rows:
            if not isinstance(row, dict):
                continue
            if not str(row.get("senderName") or "").strip():
                known = names.get(str(row.get("senderId") or "").strip(), "")
                if known:
                    row["senderName"] = known
            if row.get("forwarded") and not str(row.get("forwardFrom") or "").strip():
                known = names.get(str(row.get("forwardSenderId") or "").strip(), "")
                if known:
                    row["forwardFrom"] = known

    def _set_privacy(self, on: bool) -> None:
        page = self._page
        if page is None:
            return
        try:
            covered = page.evaluate(
                "(on) => window.__fsMaxSetPrivacy ? window.__fsMaxSetPrivacy(on) : false",
                bool(on),
            )
            self.set_state(covered=bool(covered) if on else False)
        except Exception:
            if on:
                self.set_state(covered=False)

    def _ensure_monitor(self, page: Any, monitor: str) -> None:
        try:
            installed = page.evaluate("() => window.__max2iMessageInstalled === true")
        except Exception:
            installed = False
        if not installed:
            try:
                page.evaluate(monitor)
            except Exception:
                pass

    def _probe(self, page: Any, monitor: str) -> None:
        try:
            info = page.evaluate(
                """() => ({
                    installed: window.__max2iMessageInstalled === true,
                    sessionReady: window.__max2iMessageSessionReady === true,
                    hasAuth: !!localStorage.getItem('__oneme_auth'),
                    packets: window.__max2iMessagePacketCount || 0,
                    frames: window.__fsMaxRawFrames || 0,
                    frameKind: window.__fsMaxRawKind || '',
                    frameHead: window.__fsMaxFrameHead || [],
                    frameLen: window.__fsMaxFrameLen || 0,
                    installError: window.__max2iMessageInstallError || '',
                    parseFail: window.__fsMaxParseFail || 0,
                    lastOpcode: window.__fsMaxLastOpcode || 0,
                    contactsKnown: window.__fsMaxContactsKnown || 0,
                    contactFetch: window.__fsMaxContactFetch || '',
                    unnamed: window.__fsMaxUnnamed || 0,
                    href: String(location.href || '').slice(0, 80),
                    readyState: document.readyState || '',
                    textLen: (function () {
                        function walk(node) {
                            if (!node) return 0;
                            let n = node.innerText ? String(node.innerText).length : 0;
                            const all = node.querySelectorAll ? node.querySelectorAll('*') : [];
                            for (let i = 0; i < all.length; i++) {
                                if (all[i].shadowRoot) n += walk(all[i].shadowRoot);
                            }
                            return n;
                        }
                        return walk(document.body);
                    })()
                })"""
            )
        except Exception:
            return
        if not isinstance(info, dict):
            return
        self.set_state(
            packets=int(info.get("packets") or 0),
            frames=int(info.get("frames") or 0),
            frame_kind=str(info.get("frameKind") or "")[:40],
            frame_head=list(info.get("frameHead") or [])[:12],
            frame_len=int(info.get("frameLen") or 0),
            install_error=str(info.get("installError") or "")[:180],
            parse_fail=int(info.get("parseFail") or 0),
            last_opcode=int(info.get("lastOpcode") or 0),
            contacts_known=int(info.get("contactsKnown") or 0),
            contact_fetch=str(info.get("contactFetch") or "")[:20],
            unnamed=int(info.get("unnamed") or 0),
            href=str(info.get("href") or "")[:80],
            ready_state=str(info.get("readyState") or "")[:20],
            text_len=int(info.get("textLen") or 0),
        )
        if not info.get("installed"):
            self._ensure_monitor(page, monitor)
        if info.get("hasAuth") and info.get("sessionReady"):
            self._mark_ready()
            self._set_privacy(True)
            if not self._synced and not self._reloaded:
                self._reloaded = True
                try:
                    page.reload(wait_until="domcontentloaded", timeout=60000)
                    self._ensure_monitor(page, monitor)
                except Exception:
                    pass
            return
        if not info.get("sessionReady"):
            self._set_privacy(False)
        if info.get("hasAuth") and not info.get("sessionReady") and not self._reloaded:
            # The login snapshot can arrive before the monitor is listening.
            self._reloaded = True
            try:
                page.reload(wait_until="domcontentloaded", timeout=60000)
                self._ensure_monitor(page, monitor)
            except Exception:
                pass

    def _hide(self, page: Any) -> None:
        hidden = False
        try:
            session = page.context.new_cdp_session(page)
            win = session.send("Browser.getWindowForTarget")
            session.send(
                "Browser.setWindowBounds",
                {"windowId": win["windowId"], "bounds": {"windowState": "minimized"}},
            )
            bounds = session.send("Browser.getWindowBounds", {"windowId": win["windowId"]})
            state = str((bounds.get("bounds") or {}).get("windowState") or "")
            hidden = state == "minimized"
        except Exception:
            hidden = False
        if not hidden:
            try:
                import subprocess
                subprocess.run(
                    [
                        "osascript",
                        "-e",
                        'tell application "System Events" to tell process "Google Chrome for Testing" to set value of attribute "AXMinimized" of window 1 to true',
                    ],
                    check=False,
                    timeout=4,
                    stdout=subprocess.DEVNULL,
                    stderr=subprocess.DEVNULL,
                )
            except Exception:
                pass
        self._hidden = hidden
        self.set_state(hidden=hidden)

    def _drain_jobs(self, page: Any) -> None:
        while True:
            try:
                job = self.jobs.get_nowait()
            except queue.Empty:
                return
            box = job["box"]
            try:
                kind = str(job.get("kind") or "send")
                if kind == "history":
                    box.update(self._history(page, job["payload"]))
                elif kind == "search":
                    box.update(self._search(page, job["payload"]))
                elif kind == "open":
                    box.update(self._open(page, job["payload"]))
                else:
                    box.update(self._send(page, job["payload"]))
            except Exception as exc:  # noqa: BLE001
                box.update({"ok": False, "error": str(exc)[:180]})
            job["done"].set()

    def _history(self, page: Any, payload: Dict[str, Any]) -> Dict[str, Any]:
        if not self.snapshot().get("session_ready"):
            return {"ok": False, "error": "not_signed_in"}
        chat_id = str(payload.get("chat_ext") or "")
        if not chat_id:
            return {"ok": False, "error": "chat_missing"}
        try:
            from_ms = int(payload.get("from_ms") or 0)
        except (TypeError, ValueError):
            from_ms = 0
        try:
            limit = int(payload.get("limit") or 30)
        except (TypeError, ValueError):
            limit = 30
        result = page.evaluate(
            "([chatId, fromMs, backward]) => window.__fsMaxLoadHistory ? window.__fsMaxLoadHistory(chatId, fromMs, backward) : {ok:false, error:'monitor_missing'}",
            [chat_id, from_ms, limit],
        )
        if not isinstance(result, dict) or not result.get("ok"):
            return {"ok": False, "error": str((result or {}).get("error") or "history_failed")}
        rows = result.get("messages") if isinstance(result.get("messages"), list) else []
        self._fill_row_names(page, rows)
        skip = bool(payload.get("skip_photos"))
        try:
            offset = int(payload.get("photo_offset") or 0)
        except (TypeError, ValueError):
            offset = 0
        try:
            limit = int(payload.get("photo_limit") if payload.get("photo_limit") is not None else 16)
        except (TypeError, ValueError):
            limit = 16
        stats = {"photo_total": len(self._photo_rows(rows)), "photo_taken": 0}
        if not skip and limit > 0:
            stats = self._fill_row_photos(page, rows, offset, limit)
        return {"ok": True, "messages": rows, **stats}

    def _search(self, page: Any, payload: Dict[str, Any]) -> Dict[str, Any]:
        if not self.snapshot().get("session_ready"):
            return {"ok": False, "error": "not_signed_in", "people": []}
        query = str(payload.get("query") or "").strip()
        if not query:
            return {"ok": False, "error": "empty_query", "people": []}
        result = page.evaluate(
            "(query) => window.__fsMaxSearchPeople ? window.__fsMaxSearchPeople(query) : {ok:false, error:'monitor_missing', people:[]}",
            query,
        )
        if not isinstance(result, dict) or not result.get("ok"):
            return {"ok": False, "error": str((result or {}).get("error") or "search_failed"), "people": []}
        people = []
        for row in result.get("people") or []:
            if not isinstance(row, dict):
                continue
            peer = str(row.get("peer_ext") or "").strip()
            if not peer:
                continue
            people.append({
                "peer_ext": peer,
                "name": str(row.get("name") or "").strip(),
                "phone": str(row.get("phone") or "").strip(),
                "chat_ext": str(row.get("chat_ext") or "").strip(),
                "kind": str(row.get("kind") or "direct"),
            })
        return {"ok": True, "people": people}

    def _open(self, page: Any, payload: Dict[str, Any]) -> Dict[str, Any]:
        if not self.snapshot().get("session_ready"):
            return {"ok": False, "error": "not_signed_in"}
        peer = str(payload.get("peer_ext") or "").strip()
        kind = str(payload.get("kind") or "direct")
        chat_ext = str(payload.get("chat_ext") or "").strip()
        if kind in ("group", "channel") and (chat_ext or peer):
            target = chat_ext or peer
            result = page.evaluate(
                "(chatId) => window.__fsMaxOpenChat ? window.__fsMaxOpenChat(chatId) : {ok:false, error:'monitor_missing'}",
                target,
            )
        else:
            if not peer:
                return {"ok": False, "error": "peer_missing"}
            result = page.evaluate(
                "(peer) => window.__fsMaxOpenDialog ? window.__fsMaxOpenDialog(peer) : {ok:false, error:'monitor_missing'}",
                peer,
            )
        if not isinstance(result, dict) or not result.get("ok"):
            return {"ok": False, "error": str((result or {}).get("error") or "open_failed")}
        chat_ext = str(result.get("chat_ext") or "").strip()
        if not chat_ext:
            return {"ok": False, "error": "chat_missing"}
        rows = result.get("messages") if isinstance(result.get("messages"), list) else []
        self._fill_row_names(page, rows)
        self._fill_row_photos(page, rows)
        return {
            "ok": True,
            "peer_ext": str(result.get("peer_ext") or peer),
            "chat_ext": chat_ext,
            "title": str(result.get("title") or "").strip(),
            "existed": bool(result.get("existed")),
            "messages": rows,
        }

    def _send(self, page: Any, payload: Dict[str, Any]) -> Dict[str, Any]:
        if not self.snapshot().get("allow_send"):
            return {"ok": False, "error": "send_disabled"}
        if not self.snapshot().get("session_ready"):
            return {"ok": False, "error": "not_signed_in"}
        chat_id = str(payload.get("chat_ext") or "")
        text = str(payload.get("text") or "")
        result = page.evaluate(
            "([chatId, text]) => window.__max2iMessageSendText ? window.__max2iMessageSendText(chatId, text) : {ok:false, error:'monitor_missing'}",
            [chat_id, text],
        )
        if not isinstance(result, dict) or not result.get("ok"):
            return {"ok": False, "error": str((result or {}).get("error") or "send_failed")}
        msg_id = str(result.get("provider_msg_id") or result.get("messageId") or "").strip()
        cid = str(result.get("cid") or "")
        if not msg_id:
            return {"ok": False, "error": "unconfirmed", "cid": cid}
        # Keep the later echo so the hub can store the same line if the reply is delayed.
        self._drain_events()
        return {"ok": True, "provider_msg_id": msg_id, "cid": cid}
