"""In-memory personal channel for tests. No network and no real account."""

from __future__ import annotations

import time
from typing import Any, Dict, List


class ChannelSimulator:
    def __init__(self, prefix: str, person: str, phone: str, username: str = ""):
        now = int(time.time())
        self.prefix = prefix
        self.self_name = "Owner"
        self.signed_in = True
        self.person = {
            "peer_ext": prefix + "-nina",
            "name": person,
            "phone": phone,
            "username": username,
            "chat_ext": prefix + "-nina-chat",
        }
        self.chats: Dict[str, Dict[str, Any]] = {
            prefix + "-anna": {
                "ext_id": prefix + "-anna",
                "kind": "direct",
                "title": "Анна",
                "phone": "70005550101",
                "messages": [
                    self._msg(prefix + "-anna-1", "anna", "Анна", "Привет.", now - 400, "in"),
                    self._msg(prefix + "-anna-2", "self", self.self_name, "Ответ.", now - 300, "out"),
                ],
            },
            prefix + "-team": {
                "ext_id": prefix + "-team",
                "kind": "group",
                "title": "Команда",
                "phone": "",
                "messages": [
                    self._msg(prefix + "-team-1", "boris", "Борис", "Сбор.", now - 200, "in"),
                ],
            },
        }
        self._seq = 20

    def _msg(self, ext_id: str, sender: str, name: str, text: str, sent_at: int, direction: str) -> Dict[str, Any]:
        return {
            "ext_id": ext_id,
            "sender_ext": sender,
            "sender_name": name,
            "text": text,
            "sent_at": sent_at,
            "direction": direction,
            "messageId": ext_id,
            "senderId": sender,
            "senderName": name,
            "time": sent_at,
            "isOwnMessage": direction == "out",
        }

    def login(self, data: Dict[str, Any]) -> Dict[str, Any]:
        phone = str(data.get("phone") or "").strip()
        code = str(data.get("code") or "").strip()
        if phone and not code:
            return {"ok": True, "need_code": True}
        if code and code != "00000" and len(code) < 4:
            return {"ok": False, "error": "bad_code"}
        self.signed_in = True
        return {"ok": True, "session_ready": True}

    def history(self, chat_ext: str, from_ms: int, limit: int) -> Dict[str, Any]:
        chat = self.chats.get(chat_ext)
        if chat is None:
            raise KeyError("unknown_chat")
        rows = list(chat["messages"])
        if from_ms > 0:
            cutoff = from_ms // 1000 if from_ms > 10_000_000_000 else from_ms
            rows = [row for row in rows if int(row["sent_at"]) < cutoff]
        limit = max(1, min(50, limit or 30))
        return {"ok": True, "messages": rows[-limit:]}

    def search(self, query: str) -> Dict[str, Any]:
        q = query.strip().lower()
        people: List[Dict[str, Any]] = []
        hay = " ".join(
            [
                str(self.person["name"]),
                str(self.person["phone"]),
                str(self.person.get("username") or ""),
                "nina",
            ]
        ).lower()
        if q and q in hay:
            people.append(
                {
                    "peer_ext": self.person["peer_ext"],
                    "name": self.person["name"],
                    "phone": self.person["phone"],
                    "chat_ext": "",
                }
            )
        for chat in self.chats.values():
            blob = (str(chat["title"]) + " " + str(chat.get("phone") or "")).lower()
            if q and q in blob:
                people.append(
                    {
                        "peer_ext": chat["ext_id"],
                        "name": chat["title"],
                        "phone": chat.get("phone") or "",
                        "chat_ext": chat["ext_id"],
                        "kind": chat["kind"],
                    }
                )
        return {"ok": True, "people": people}

    def open_dialog(self, peer_ext: str) -> Dict[str, Any]:
        if peer_ext == self.person["peer_ext"]:
            chat_ext = str(self.person["chat_ext"])
            existed = chat_ext in self.chats
            if not existed:
                self.chats[chat_ext] = {
                    "ext_id": chat_ext,
                    "kind": "direct",
                    "title": self.person["name"],
                    "phone": self.person["phone"],
                    "messages": [],
                }
            return {
                "ok": True,
                "existed": existed,
                "chat_ext": chat_ext,
                "title": self.person["name"],
                "phone": self.person["phone"],
                "messages": [],
            }
        chat = self.chats.get(peer_ext)
        if chat is None:
            raise KeyError("unknown_peer")
        return {
            "ok": True,
            "existed": True,
            "chat_ext": chat["ext_id"],
            "title": chat["title"],
            "phone": chat.get("phone") or "",
            "messages": list(chat["messages"]),
        }

    def send(self, chat_ext: str, text: str, reply_to: str, op_id: str) -> Dict[str, Any]:
        chat = self.chats.get(chat_ext)
        if chat is None:
            raise KeyError("unknown_chat")
        if not text.strip():
            raise ValueError("empty")
        self._seq += 1
        msg_id = self.prefix + "-out-" + str(self._seq)
        chat["messages"].append(self._msg(msg_id, "self", self.self_name, text, int(time.time()), "out"))
        return {"provider_msg_id": msg_id, "reply_to": reply_to, "op_id": op_id}
