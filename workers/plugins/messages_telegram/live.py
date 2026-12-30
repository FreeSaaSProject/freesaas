"""Personal Telegram via TDLib JSON client. No web page."""

from __future__ import annotations

import ctypes
import json
import time
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional

from workers.core.channel_farm import post_events
from workers.core.channel_live import JobClient


def find_lib(explicit: str) -> str:
    names = [explicit] if explicit else []
    names.extend(
        [
            "/opt/homebrew/lib/libtdjson.dylib",
            "/usr/local/lib/libtdjson.dylib",
            "libtdjson.dylib",
            "libtdjson.so",
        ]
    )
    for name in names:
        if not name:
            continue
        try:
            ctypes.CDLL(name)
            return name
        except OSError:
            continue
    return ""


class TdJson:
    def __init__(self, libpath: str):
        self.lib = ctypes.CDLL(libpath)
        self.lib.td_json_client_create.restype = ctypes.c_void_p
        self.lib.td_json_client_send.argtypes = [ctypes.c_void_p, ctypes.c_char_p]
        self.lib.td_json_client_receive.argtypes = [ctypes.c_void_p, ctypes.c_double]
        self.lib.td_json_client_receive.restype = ctypes.c_char_p
        self.lib.td_json_client_destroy.argtypes = [ctypes.c_void_p]
        self.client = self.lib.td_json_client_create()
        self.seq = 0
        self.waits: Dict[str, Dict[str, Any]] = {}

    def send(self, payload: Dict[str, Any]) -> str:
        self.seq += 1
        extra = "q" + str(self.seq)
        payload = dict(payload)
        payload["@extra"] = extra
        self.lib.td_json_client_send(self.client, json.dumps(payload).encode("utf-8"))
        return extra

    def receive(self, timeout: float = 0.2) -> Optional[Dict[str, Any]]:
        raw = self.lib.td_json_client_receive(self.client, ctypes.c_double(timeout))
        if not raw:
            return None
        data = json.loads(raw.decode("utf-8"))
        return data if isinstance(data, dict) else None

    def close(self) -> None:
        if self.client:
            self.lib.td_json_client_destroy(self.client)
            self.client = None


class LiveTelegram(JobClient):
    def __init__(
        self,
        profile: Path,
        cfg: Dict[str, Any],
        token: str,
        load_cfg: Callable[[], Dict[str, Any]],
        on_group: Optional[Callable[[Dict[str, Any]], None]] = None,
    ):
        super().__init__()
        self.profile = profile
        self.cfg = cfg
        self.token = token
        self.load_cfg = load_cfg
        self.on_group = on_group
        self.policy = None
        self.td: Optional[TdJson] = None
        self.auth = ""
        self.self_id = 0
        self.users: Dict[int, Dict[str, Any]] = {}
        self.chats: Dict[int, Dict[str, Any]] = {}
        self.pending: Dict[str, Dict[str, Any]] = {}

    def run(self, allow_send: bool) -> None:
        self.set_state(allow_send=allow_send, phase="starting")
        lib = find_lib(str(self.cfg.get("libtdjson") or ""))
        api_id = int(self.cfg.get("api_id") or 0)
        api_hash = str(self.cfg.get("api_hash") or "").strip()
        if not lib:
            self.set_state(phase="error", need_login=False, detail="libtdjson_missing")
            return
        if api_id < 1 or api_hash == "":
            self.set_state(phase="error", need_login=False, detail="api_missing")
            return
        self.profile.mkdir(parents=True, exist_ok=True)
        self.td = TdJson(lib)
        self.td.send(
            {
                "@type": "setTdlibParameters",
                "database_directory": str(self.profile),
                "use_message_database": True,
                "use_secret_chats": False,
                "api_id": api_id,
                "api_hash": api_hash,
                "system_language_code": "ru",
                "device_model": "FreeSaaS",
                "application_version": "0.1.0",
                "parameters": {
                    "@type": "tdlibParameters",
                    "database_directory": str(self.profile),
                    "use_message_database": True,
                    "use_secret_chats": False,
                    "api_id": api_id,
                    "api_hash": api_hash,
                    "system_language_code": "ru",
                    "device_model": "FreeSaaS",
                    "application_version": "0.1.0",
                },
            }
        )
        proxy = str(self.cfg.get("proxy") or "").strip()
        if proxy.startswith("http://127.0.0.1:"):
            port_s = proxy.rsplit(":", 1)[-1]
            if port_s.isdigit():
                self.td.send(
                    {
                        "@type": "addProxy",
                        "server": "127.0.0.1",
                        "port": int(port_s),
                        "enable": True,
                        "type": {"@type": "proxyTypeHttp"},
                    }
                )
        while not self._stop:
            event = self.td.receive(0.2)
            if event:
                self._on_td(event)
            job = self.take_job(0.05)
            if job:
                self.finish(job, self._do(job))
        if self.td is not None:
            self.td.close()

    def _on_td(self, event: Dict[str, Any]) -> None:
        kind = str(event.get("@type") or "")
        extra = str(event.get("@extra") or "")
        if extra and extra in self.pending:
            self.pending[extra]["result"] = event
            self.pending[extra]["done"].set()
        if kind == "updateAuthorizationState":
            state = event.get("authorization_state") if isinstance(event.get("authorization_state"), dict) else {}
            self.auth = str(state.get("@type") or "")
            self._auth_state()
        elif kind == "updateUser":
            user = event.get("user") if isinstance(event.get("user"), dict) else {}
            if user:
                self.users[int(user.get("id") or 0)] = user
        elif kind == "updateNewChat":
            chat = event.get("chat") if isinstance(event.get("chat"), dict) else {}
            if chat:
                self.chats[int(chat.get("id") or 0)] = chat
        elif kind == "updateNewMessage":
            message = event.get("message") if isinstance(event.get("message"), dict) else {}
            self._incoming(message)
        elif kind == "updateOption" and str(event.get("name") or "") == "my_id":
            value = event.get("value") if isinstance(event.get("value"), dict) else {}
            self.self_id = int(value.get("value") or 0)

    def _auth_state(self) -> None:
        if self.auth == "authorizationStateWaitPhoneNumber":
            self.set_state(phase="need_login", need_login=True, session_ready=False, detail="phone")
        elif self.auth == "authorizationStateWaitCode":
            self.set_state(phase="need_login", need_login=True, session_ready=False, detail="code")
        elif self.auth == "authorizationStateWaitPassword":
            self.set_state(phase="need_login", need_login=True, session_ready=False, detail="password")
        elif self.auth == "authorizationStateReady":
            self.set_state(phase="ready", need_login=False, session_ready=True, detail="signed_in")
            self._snapshot()
        elif self.auth:
            self.set_state(detail=self.auth)

    def _ask(self, payload: Dict[str, Any], timeout: float = 15.0) -> Dict[str, Any]:
        if self.td is None:
            return {"@type": "error", "message": "no_client"}
        extra = self.td.send(payload)
        done_box = {"done": __import__("threading").Event(), "result": {}}
        self.pending[extra] = done_box
        if not done_box["done"].wait(timeout):
            self.pending.pop(extra, None)
            return {"@type": "error", "message": "timeout"}
        self.pending.pop(extra, None)
        result = done_box.get("result")
        return result if isinstance(result, dict) else {}

    def _do(self, job: Dict[str, Any]) -> Dict[str, Any]:
        kind = str(job.get("kind") or "")
        data = job.get("payload") if isinstance(job.get("payload"), dict) else {}
        if kind == "login":
            return self._login(data)
        if not self.snapshot().get("session_ready"):
            return {"ok": False, "error": "not_signed_in"}
        if kind == "search":
            return self._search(str(data.get("query") or ""))
        if kind == "open":
            return self._open(
                str(data.get("peer_ext") or ""),
                str(data.get("chat_ext") or ""),
                str(data.get("kind") or "direct"),
            )
        if kind == "history":
            return self._history(str(data.get("chat_ext") or ""), int(data.get("from_ms") or 0), int(data.get("limit") or 30))
        if kind == "send":
            if not self.snapshot().get("allow_send"):
                return {"ok": False, "error": "send_disabled"}
            return self._send(str(data.get("chat_ext") or ""), str(data.get("text") or ""), str(data.get("reply_to") or ""))
        return {"ok": False, "error": "bad_op"}

    def _login(self, data: Dict[str, Any]) -> Dict[str, Any]:
        phone = str(data.get("phone") or "").strip()
        code = str(data.get("code") or "").strip()
        password = str(data.get("password") or "")
        if self.auth == "authorizationStateWaitPhoneNumber" and phone:
            self._ask({"@type": "setAuthenticationPhoneNumber", "phone_number": phone})
        elif self.auth == "authorizationStateWaitCode" and code:
            self._ask({"@type": "checkAuthenticationCode", "code": code})
        elif self.auth == "authorizationStateWaitPassword" and password:
            self._ask({"@type": "checkAuthenticationPassword", "password": password})
        for _ in range(20):
            if self.auth == "authorizationStateReady":
                return {"ok": True, "session_ready": True}
            if self.auth in ("authorizationStateWaitCode", "authorizationStateWaitPassword") and (phone or code):
                return {"ok": True, "need_code": self.auth == "authorizationStateWaitCode", "need_password": self.auth == "authorizationStateWaitPassword"}
            time.sleep(0.2)
            if self.td is not None:
                event = self.td.receive(0.05)
                if event:
                    self._on_td(event)
        if self.auth == "authorizationStateReady":
            return {"ok": True, "session_ready": True}
        return {"ok": False, "error": self.auth or "login_failed"}

    def _user_row(self, user_id: int) -> Dict[str, Any]:
        user = self.users.get(user_id) or {}
        if not user and user_id:
            got = self._ask({"@type": "getUser", "user_id": user_id})
            if str(got.get("@type") or "") == "user":
                self.users[user_id] = got
                user = got
        name = " ".join(part for part in [str(user.get("first_name") or ""), str(user.get("last_name") or "")] if part).strip()
        usernames = user.get("usernames") if isinstance(user.get("usernames"), dict) else {}
        username = str(usernames.get("editable_username") or "")
        return {
            "peer_ext": str(user_id),
            "name": name or username or str(user_id),
            "phone": str(user.get("phone_number") or ""),
            "username": username,
        }

    def _search(self, query: str) -> Dict[str, Any]:
        people: List[Dict[str, Any]] = []
        seen = set()
        local = self._ask({"@type": "searchChats", "query": query, "limit": 20})
        for chat_id in local.get("chat_ids") or []:
            chat = self.chats.get(int(chat_id)) or self._ask({"@type": "getChat", "chat_id": int(chat_id)})
            if str(chat.get("@type") or "") == "chat":
                self.chats[int(chat_id)] = chat
            kind_name = self._chat_kind(chat)
            kind = chat.get("type") if isinstance(chat.get("type"), dict) else {}
            if kind_name == "direct":
                row = self._user_row(int(kind.get("user_id") or 0))
                if row["peer_ext"] in seen:
                    continue
                row["chat_ext"] = str(chat_id)
                row["kind"] = "direct"
                row["dialog"] = True
                people.append(row)
                seen.add(row["peer_ext"])
                continue
            if kind_name not in ("group", "channel"):
                continue
            peer = str(chat_id)
            if peer in seen:
                continue
            people.append({
                "peer_ext": peer,
                "name": str(chat.get("title") or peer),
                "phone": "",
                "chat_ext": peer,
                "kind": kind_name,
                "dialog": True,
            })
            seen.add(peer)
        return {"ok": True, "people": people}

    def _open(self, peer_ext: str, chat_ext: str = "", kind: str = "direct") -> Dict[str, Any]:
        if kind in ("group", "channel") or (chat_ext and chat_ext != peer_ext and kind != "direct"):
            target = chat_ext or peer_ext
            history = self._history(target, 0, 20)
            if not history.get("ok"):
                return {"ok": False, "error": str(history.get("error") or "open_failed")}
            chat = {}
            try:
                chat = self.chats.get(int(target)) or self._ask({"@type": "getChat", "chat_id": int(target)})
            except ValueError:
                chat = {}
            return {
                "ok": True,
                "chat_ext": target,
                "title": str(chat.get("title") or target),
                "phone": "",
                "messages": history.get("messages") or [],
            }
        try:
            user_id = int(peer_ext)
        except ValueError:
            return {"ok": False, "error": "unknown_peer"}
        chat = self._ask({"@type": "createPrivateChat", "user_id": user_id, "force": False})
        if str(chat.get("@type") or "") != "chat":
            return {"ok": False, "error": "open_failed"}
        row = self._user_row(user_id)
        history = self._history(str(chat.get("id") or ""), 0, 20)
        return {
            "ok": True,
            "chat_ext": str(chat.get("id") or ""),
            "title": row["name"],
            "phone": row["phone"],
            "messages": history.get("messages") or [],
        }

    def _history(self, chat_ext: str, from_ms: int, limit: int) -> Dict[str, Any]:
        try:
            chat_id = int(chat_ext)
        except ValueError:
            return {"ok": False, "error": "unknown_chat", "messages": []}
        from_id = 0
        got = self._ask(
            {
                "@type": "getChatHistory",
                "chat_id": chat_id,
                "from_message_id": from_id,
                "offset": 0,
                "limit": max(1, min(50, limit or 30)),
                "only_local": False,
            }
        )
        messages = []
        for item in got.get("messages") or []:
            if isinstance(item, dict):
                mapped = self._map_message(item)
                if mapped:
                    messages.append(mapped)
        messages.reverse()
        if from_ms > 0:
            cutoff = from_ms // 1000 if from_ms > 10_000_000_000 else from_ms
            messages = [row for row in messages if int(row.get("sent_at") or 0) < cutoff]
        return {"ok": True, "messages": messages}

    def _send(self, chat_ext: str, text: str, reply_to: str) -> Dict[str, Any]:
        try:
            chat_id = int(chat_ext)
        except ValueError:
            return {"ok": False, "error": "unknown_chat"}
        payload: Dict[str, Any] = {
            "@type": "sendMessage",
            "chat_id": chat_id,
            "input_message_content": {"@type": "inputMessageText", "text": {"@type": "formattedText", "text": text}},
        }
        if reply_to.isdigit():
            payload["reply_to"] = {"@type": "inputMessageReplyToMessage", "message_id": int(reply_to)}
        sent = self._ask(payload, 20)
        msg_id = str(sent.get("id") or "")
        if str(sent.get("@type") or "") != "message" or msg_id == "":
            return {"ok": False, "error": "unconfirmed"}
        return {"ok": True, "provider_msg_id": msg_id}

    def _map_message(self, message: Dict[str, Any]) -> Optional[Dict[str, Any]]:
        content = message.get("content") if isinstance(message.get("content"), dict) else {}
        text = ""
        if str(content.get("@type") or "") == "messageText":
            body = content.get("text") if isinstance(content.get("text"), dict) else {}
            text = str(body.get("text") or "")
        if text.strip() == "":
            return None
        sender = message.get("sender_id") if isinstance(message.get("sender_id"), dict) else {}
        sender_id = int(sender.get("user_id") or 0)
        own = bool(message.get("is_outgoing"))
        person = self._user_row(sender_id) if sender_id else {"name": "", "phone": ""}
        return {
            "ext_id": str(message.get("id") or ""),
            "sender_ext": str(sender_id or ""),
            "sender_name": self.self_name() if own else str(person.get("name") or ""),
            "text": text,
            "sent_at": int(message.get("date") or 0),
            "direction": "out" if own else "in",
            "messageId": str(message.get("id") or ""),
            "senderId": str(sender_id or ""),
            "senderName": str(person.get("name") or ""),
            "time": int(message.get("date") or 0),
            "isOwnMessage": own,
        }

    def self_name(self) -> str:
        return "Owner"

    def _chat_kind(self, chat: Dict[str, Any]) -> str:
        kind = chat.get("type") if isinstance(chat.get("type"), dict) else {}
        name = str(kind.get("@type") or "")
        if name == "chatTypePrivate":
            return "direct"
        if name in ("chatTypeBasicGroup", "chatTypeSupergroup"):
            if bool(kind.get("is_channel")):
                return "channel"
            return "group"
        return "other"

    def _incoming(self, message: Dict[str, Any]) -> None:
        mapped = self._map_message(message)
        if mapped is None:
            return
        chat_id = int(message.get("chat_id") or 0)
        chat = self.chats.get(chat_id) or {}
        kind = self._chat_kind(chat) if chat else "direct"
        allowed = self.policy.allows(str(chat_id)) if self.policy is not None else True
        connected = self.policy is not None and self.policy.connected_only()
        if connected and not allowed:
            return
        if kind == "channel" and not connected:
            return
        if kind not in ("direct", "group", "channel", "bot"):
            return
        title = str(chat.get("title") or mapped["sender_name"] or chat_id)
        phone = ""
        peer = ""
        kind_info = chat.get("type") if isinstance(chat.get("type"), dict) else {}
        if kind == "direct":
            peer = str(kind_info.get("user_id") or "")
            person = self._user_row(int(peer or 0)) if peer else {}
            title = str(person.get("name") or title)
            phone = str(person.get("phone") or "")
        payload = {
            "ext_id": str(chat_id),
            "kind": kind,
            "title": title,
            "phone": phone,
            "participants": [{"ext_id": peer, "name": title, "phone": phone, "is_self": 0}] if peer else [],
            "messages": [
                {
                    "ext_id": mapped["ext_id"],
                    "sender_ext": mapped["sender_ext"],
                    "sender_name": mapped["sender_name"],
                    "text": mapped["text"],
                    "sent_at": mapped["sent_at"],
                    "direction": mapped["direction"],
                }
            ],
        }
        cfg = self.load_cfg()
        if kind in ("group", "channel"):
            if self.on_group is not None:
                self.on_group(payload)
            return
        if self.policy is not None and not self.policy.allows(str(chat_id)):
            return
        post_events(cfg, self.token, [payload], False)

    def _snapshot(self) -> None:
        chats = self._ask({"@type": "getChats", "limit": 40})
        out = []
        for chat_id in chats.get("chat_ids") or []:
            chat = self.chats.get(int(chat_id)) or self._ask({"@type": "getChat", "chat_id": int(chat_id)})
            if str(chat.get("@type") or "") == "chat":
                self.chats[int(chat_id)] = chat
            kind = self._chat_kind(chat)
            connected = self.policy is not None and self.policy.connected_only()
            if connected:
                if not self.policy.allows(str(chat_id)) or kind not in ("direct", "group", "channel", "bot"):
                    continue
            elif kind != "direct":
                continue
            kind_info = chat.get("type") if isinstance(chat.get("type"), dict) else {}
            person = self._user_row(int(kind_info.get("user_id") or 0)) if kind == "direct" else {"peer_ext": "", "name": str(chat.get("title") or chat_id), "phone": ""}
            last = chat.get("last_message") if isinstance(chat.get("last_message"), dict) else {}
            mapped = self._map_message(last) if last else None
            out.append(
                {
                    "ext_id": str(chat_id),
                    "kind": kind if kind in ("direct", "group", "channel", "bot") else "direct",
                    "title": person["name"] if kind == "direct" else str(chat.get("title") or chat_id),
                    "phone": person["phone"],
                    "history_gap": 1,
                    "participants": [{"ext_id": person["peer_ext"], "name": person["name"], "phone": person["phone"], "is_self": 0}] if kind == "direct" else [],
                    "messages": []
                    if mapped is None
                    else [
                        {
                            "ext_id": mapped["ext_id"],
                            "sender_ext": mapped["sender_ext"],
                            "sender_name": mapped["sender_name"],
                            "text": mapped["text"],
                            "sent_at": mapped["sent_at"],
                            "direction": mapped["direction"],
                        }
                    ],
                }
            )
        if out:
            post_events(self.load_cfg(), self.token, out, True)
