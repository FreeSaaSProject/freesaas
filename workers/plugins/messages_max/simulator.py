"""In-memory MAX stand-in. No network, no real account, no web.max.ru."""

from __future__ import annotations

import time
from typing import Any


def _now() -> int:
    return int(time.time())


class MaxSimulator:
    def __init__(self) -> None:
        now = _now()
        self.self_name = "Owner"
        self.fail_next_ack = False
        self.chats: dict[str, dict[str, Any]] = {
            "max-anna": {
                "ext_id": "max-anna",
                "kind": "direct",
                "title": "Анна",
                "participants": [
                    {"ext_id": "self", "name": self.self_name, "is_self": 1},
                    {"ext_id": "anna", "name": "Анна"},
                ],
                "messages": [
                    self._msg("max-anna-1", "anna", "Анна", "Привет из MAX.", now - 4000, "in"),
                    self._msg("max-anna-2", "self", self.self_name, "Ответ с телефона.", now - 3900, "out"),
                ],
            },
            "max-team": {
                "ext_id": "max-team",
                "kind": "group",
                "title": "Команда",
                "participants": [
                    {"ext_id": "self", "name": self.self_name, "is_self": 1},
                    {"ext_id": "anna", "name": "Анна"},
                    {"ext_id": "boris", "name": "Борис"},
                ],
                "messages": [
                    self._msg("max-team-1", "boris", "Борис", "Сбор в 10.", now - 2000, "in"),
                ],
            },
            "max-bot": {
                "ext_id": "max-bot",
                "kind": "bot",
                "title": "Помощник",
                "participants": [{"ext_id": "bot", "name": "Помощник"}],
                "messages": [
                    self._msg("max-bot-1", "bot", "Помощник", "Чем помочь?", now - 1500, "in"),
                ],
            },
            "max-news": {
                "ext_id": "max-news",
                "kind": "channel",
                "title": "Новости",
                "caps": {"readonly": 1, "send": 0, "reply": 0},
                "participants": [],
                "messages": [
                    self._msg("max-news-1", "news", "Новости", "Только чтение.", now - 8000, "in"),
                ],
            },
        }
        self._seq = 10
        self.directory = {
            "nina": {"peer_ext": "nina", "name": "Нина", "phone": "+70001112233", "chat_ext": "max-nina"},
        }

    def _msg(
        self,
        ext_id: str,
        sender_ext: str,
        sender_name: str,
        text: str,
        sent_at: int,
        direction: str,
        reply_to: str = "",
    ) -> dict[str, Any]:
        return {
            "ext_id": ext_id,
            "sender_ext": sender_ext,
            "sender_name": sender_name,
            "text": text,
            "sent_at": sent_at,
            "direction": direction,
            "reply_to": reply_to,
            "reactions": [],
        }

    def snapshot(self, history_gap: bool = False) -> list[dict[str, Any]]:
        out = []
        for chat in self.chats.values():
            row = dict(chat)
            row["messages"] = list(chat["messages"])
            row["cursor"] = "end"
            row["phase"] = "history"
            row["history_gap"] = 1 if history_gap and chat["ext_id"] == "max-anna" else 0
            out.append(row)
        return out

    def older_page(self, chat_ext: str) -> list[dict[str, Any]]:
        chat = self.chats.get(chat_ext)
        if chat is None:
            return []
        first = chat["messages"][0]["sent_at"] if chat["messages"] else _now()
        older = self._msg(
            chat_ext + "-old",
            "anna" if chat["kind"] == "direct" else "boris",
            "Анна" if chat["kind"] == "direct" else "Борис",
            "Более раннее сообщение.",
            first - 86400,
            "in",
        )
        if not any(m["ext_id"] == older["ext_id"] for m in chat["messages"]):
            chat["messages"].insert(0, older)
        return [older]

    def push_incoming(self, chat_ext: str, text: str) -> dict[str, Any]:
        chat = self.chats[chat_ext]
        self._seq += 1
        msg = self._msg(f"{chat_ext}-live-{self._seq}", "anna", "Анна", text, _now(), "in")
        chat["messages"].append(msg)
        return msg

    def react(self, chat_ext: str, message_ext: str, emoji: str) -> None:
        for msg in self.chats[chat_ext]["messages"]:
            if msg["ext_id"] == message_ext:
                msg["reactions"].append({"actor_ext": "anna", "emoji": emoji})
                return

    def search(self, query: str) -> dict[str, Any]:
        needle = query.strip().lower()
        digits = "".join(ch for ch in query if ch.isdigit())
        people = []
        seen = set()
        for chat in self.chats.values():
            if chat.get("kind") != "direct":
                continue
            peer = ""
            name = str(chat.get("title") or "")
            for person in chat.get("participants") or []:
                if not person.get("is_self"):
                    peer = str(person.get("ext_id") or "")
                    name = str(person.get("name") or name)
            if not peer or peer in seen:
                continue
            if needle and needle not in name.lower() and needle not in peer:
                continue
            seen.add(peer)
            people.append({
                "peer_ext": peer,
                "name": name,
                "phone": "",
                "chat_ext": str(chat.get("ext_id") or ""),
                "kind": "direct",
            })
        for row in self.directory.values():
            peer = str(row["peer_ext"])
            if peer in seen:
                continue
            phone_digits = "".join(ch for ch in str(row.get("phone") or "") if ch.isdigit())
            if needle and needle not in str(row["name"]).lower() and (not digits or digits not in phone_digits):
                continue
            seen.add(peer)
            people.append(dict(row, kind="direct"))
        return {"ok": True, "people": people}

    def open_dialog(self, peer_ext: str) -> dict[str, Any]:
        peer = peer_ext.strip()
        for chat in self.chats.values():
            if chat.get("kind") != "direct":
                continue
            for person in chat.get("participants") or []:
                if str(person.get("ext_id") or "") == peer:
                    return {
                        "ok": True,
                        "peer_ext": peer,
                        "chat_ext": str(chat.get("ext_id") or ""),
                        "title": str(chat.get("title") or peer),
                        "existed": True,
                        "messages": [],
                    }
        row = self.directory.get(peer)
        if row is None:
            raise KeyError(peer)
        chat_ext = str(row["chat_ext"])
        self.chats[chat_ext] = {
            "ext_id": chat_ext,
            "kind": "direct",
            "title": str(row["name"]),
            "participants": [
                {"ext_id": "self", "name": self.self_name, "is_self": 1},
                {"ext_id": peer, "name": str(row["name"])},
            ],
            "messages": [],
        }
        return {
            "ok": True,
            "peer_ext": peer,
            "chat_ext": chat_ext,
            "title": str(row["name"]),
            "existed": False,
            "messages": [],
        }

    def send(self, chat_ext: str, text: str, reply_to: str, op_id: str) -> dict[str, Any]:
        chat = self.chats.get(chat_ext)
        if chat is None:
            raise KeyError(chat_ext)
        if chat.get("kind") == "channel" or (chat.get("caps") or {}).get("readonly"):
            raise PermissionError("readonly")
        self._seq += 1
        msg = self._msg(
            f"{chat_ext}-out-{self._seq}",
            "self",
            self.self_name,
            text,
            _now(),
            "out",
            reply_to,
        )
        msg["client_cid"] = op_id
        chat["messages"].append(msg)
        ack = {"ok": True, "provider_msg_id": msg["ext_id"], "message": msg}
        if self.fail_next_ack:
            self.fail_next_ack = False
            ack["ok"] = False
            ack["provider_msg_id"] = ""
            ack["lost"] = True
        return ack

    def event_chat(self, chat_ext: str, messages: list[dict[str, Any]]) -> dict[str, Any]:
        chat = dict(self.chats[chat_ext])
        chat["messages"] = messages
        return chat
