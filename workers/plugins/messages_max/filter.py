"""Which MAX chats may leave the Mac toward FreeSaaS.

Personal dialogs and bots are forwarded as they arrive. Groups wait for a
batch. News channels, unknown types and muted chats stay on the machine.
"""
from __future__ import annotations

from typing import Any, Dict

GROUP_TYPES = {"GROUP", "CHANNEL", "CHAT"}
PERSONAL_TYPES = {"DIALOG": "direct", "BOT": "bot"}


def chat_kind(chat_type: str) -> str:
    raw = str(chat_type or "").strip().upper()
    if raw in PERSONAL_TYPES:
        return PERSONAL_TYPES[raw]
    if raw in GROUP_TYPES:
        return "channel" if raw == "CHANNEL" else "group"
    return ""


def _eligible(payload: Dict[str, Any]) -> str:
    known = bool(payload.get("chatTypeKnown") or payload.get("chatType"))
    kind = chat_kind(str(payload.get("chatType") or ""))
    if not known or kind not in {"direct", "bot", "group"}:
        return ""
    if payload.get("chatMuteKnown") and payload.get("isMutedChat"):
        return ""
    text = str(payload.get("text") or payload.get("lastText") or "").strip()
    if text == "" and not payload.get("hasAttachment"):
        return ""
    return kind


def should_forward(payload: Dict[str, Any]) -> bool:
    return _eligible(payload) in {"direct", "bot"}


def should_batch(payload: Dict[str, Any]) -> bool:
    return _eligible(payload) == "group"


def photo_attachments(payload: Dict[str, Any]) -> list:
    out = []
    for att in payload.get("attaches") or []:
        if not isinstance(att, dict):
            continue
        url = str(att.get("url") or att.get("baseUrl") or "").strip()
        if str(att.get("kind") or "") != "photo" and str(att.get("_type") or "").upper() != "PHOTO":
            continue
        if not url and not str(att.get("data_base64") or ""):
            continue
        row = {
            "kind": "photo",
            "ext_id": str(att.get("ext_id") or att.get("photoId") or "")[:128],
            "name": str(att.get("name") or "photo.jpg"),
            "url": url,
        }
        if att.get("data_base64"):
            row["data_base64"] = str(att.get("data_base64"))
        out.append(row)
    return out


def event_chat(payload: Dict[str, Any]) -> Dict[str, Any]:
    kind = chat_kind(str(payload.get("chatType") or "")) or "direct"
    chat_id = str(payload.get("chatId") or "")
    own = bool(payload.get("isOwnMessage"))
    text = str(payload.get("text") or "").strip()
    if text == "" and payload.get("hasAttachment"):
        text = "[attachment]"
    sent = payload.get("messageTime") or payload.get("timestamp") or 0
    try:
        sent_at = int(sent)
    except (TypeError, ValueError):
        sent_at = 0
    if sent_at > 10**12:
        sent_at //= 1000
    title = str(payload.get("chatTitle") or chat_id)
    sender_name = str(payload.get("senderName") or "")
    if kind != "group" and not own and not sender_name:
        sender_name = title
    return {
        "ext_id": chat_id,
        "kind": kind,
        "title": title,
        "messages": [
            {
                "ext_id": str(payload.get("messageId") or ""),
                "sender_ext": str(payload.get("senderId") or ""),
                "sender_name": sender_name,
                "text": text,
                "sent_at": sent_at,
                "direction": "out" if own else "in",
                "attachments": photo_attachments(payload),
                "forwarded": 1 if payload.get("forwarded") else 0,
                "forward_from": str(payload.get("forwardFrom") or payload.get("forward_from") or "").strip()[:190],
                "forward_sender": str(payload.get("forwardSenderId") or "").strip()[:128],
            }
        ],
    }
