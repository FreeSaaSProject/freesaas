"""Hold group messages on the Mac and hand them over in one batch."""
from __future__ import annotations



import json
import os
import threading
import time
from pathlib import Path
from typing import Any, Dict, List

FLUSH_SECONDS = 120
RETRY_SECONDS = 30


class GroupBatch:
    def __init__(self, path: Path):
        self.path = path
        self.lock = threading.Lock()
        self.chats: Dict[str, Dict[str, Any]] = {}
        self.due_at = 0.0
        self.retry_at = 0.0
        self.load()

    def pending(self) -> int:
        with self.lock:
            return sum(len(chat.get("messages") or []) for chat in self.chats.values())

    def add(self, chat: Dict[str, Any]) -> None:
        ext = str(chat.get("ext_id") or "")
        messages = chat.get("messages") if isinstance(chat.get("messages"), list) else []
        if not ext or not messages:
            return
        with self.lock:
            bucket = self.chats.get(ext)
            if bucket is None:
                bucket = {
                    "ext_id": ext,
                    "kind": "group",
                    "title": str(chat.get("title") or ext),
                    "messages": [],
                }
                self.chats[ext] = bucket
            title = str(chat.get("title") or "").strip()
            if title and title != ext:
                bucket["title"] = title
            seen = {str(item.get("ext_id") or "") for item in bucket["messages"] if isinstance(item, dict)}
            for message in messages:
                if not isinstance(message, dict):
                    continue
                mid = str(message.get("ext_id") or "")
                if not mid or mid in seen:
                    continue
                bucket["messages"].append(message)
                seen.add(mid)
            if self.due_at <= 0:
                self.due_at = time.time() + FLUSH_SECONDS
            self._save_locked()

    def due(self, now: float | None = None) -> bool:
        stamp = time.time() if now is None else now
        with self.lock:
            if not self.chats:
                return False
            if self.retry_at and stamp < self.retry_at:
                return False
            if self.retry_at and stamp >= self.retry_at:
                return True
            return self.due_at > 0 and stamp >= self.due_at

    def take(self) -> List[Dict[str, Any]]:
        with self.lock:
            rows = [chat for chat in self.chats.values() if chat.get("messages")]
            self.chats = {}
            self.due_at = 0.0
            self.retry_at = 0.0
            self._save_locked()
            return rows

    def restore(self, chats: List[Dict[str, Any]]) -> None:
        with self.lock:
            for chat in chats:
                ext = str(chat.get("ext_id") or "")
                if not ext:
                    continue
                current = self.chats.get(ext)
                if current is None:
                    self.chats[ext] = chat
                    continue
                seen = {str(item.get("ext_id") or "") for item in current.get("messages") or [] if isinstance(item, dict)}
                for message in chat.get("messages") or []:
                    if isinstance(message, dict) and str(message.get("ext_id") or "") not in seen:
                        current.setdefault("messages", []).append(message)
            self.retry_at = time.time() + RETRY_SECONDS
            self._save_locked()

    def load(self) -> None:
        if not self.path.is_file():
            return
        try:
            raw = json.loads(self.path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return
        chats = raw.get("chats") if isinstance(raw, dict) else None
        if not isinstance(chats, list):
            return
        with self.lock:
            for chat in chats:
                if isinstance(chat, dict) and chat.get("ext_id") and chat.get("messages"):
                    self.chats[str(chat["ext_id"])] = chat
            if self.chats:
                # A restart should not wait another full window for messages already held.
                self.due_at = time.time()
            self._save_locked()

    def _save_locked(self) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        payload = {"chats": list(self.chats.values())}
        tmp = self.path.with_suffix(".tmp")
        tmp.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")
        os.replace(tmp, self.path)
