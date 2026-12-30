"""Chat list pushed by FreeSaaS. The worker does not poll the server for it."""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any, Dict, Iterable, List


class ChatPolicy:
    def __init__(self, path: Path):
        self.path = path
        self.mode = "all"
        self.ready = False
        self.chats: set[str] = set()
        self._load()

    def snapshot(self) -> Dict[str, Any]:
        return {
            "policy_mode": self.mode,
            "policy_ready": self.ready,
            "policy_count": len(self.chats),
        }

    def apply(self, data: Dict[str, Any]) -> Dict[str, Any]:
        mode = str(data.get("mode") or "all").strip().lower()
        self.mode = "connected" if mode == "connected" else "all"
        rows = data.get("chats") if isinstance(data.get("chats"), list) else []
        self.chats = {str(item).strip() for item in rows if str(item).strip()}
        self.ready = True
        self._save()
        return {"ok": True, **self.snapshot()}

    def allows(self, ext_id: str) -> bool:
        if not self.ready:
            return self.mode != "connected"
        if self.mode != "connected":
            return True
        return str(ext_id or "").strip() in self.chats

    def keep(self, chats: Iterable[dict]) -> List[dict]:
        return [chat for chat in chats if isinstance(chat, dict) and self.allows(str(chat.get("ext_id") or ""))]

    def connected_only(self) -> bool:
        return self.ready and self.mode == "connected"

    def _load(self) -> None:
        if not self.path.is_file():
            return
        try:
            data = json.loads(self.path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return
        if not isinstance(data, dict):
            return
        self.mode = "connected" if str(data.get("mode") or "") == "connected" else "all"
        rows = data.get("chats") if isinstance(data.get("chats"), list) else []
        self.chats = {str(item).strip() for item in rows if str(item).strip()}
        self.ready = True

    def _save(self) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        payload = {"mode": self.mode, "chats": sorted(self.chats)}
        self.path.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")


def policy_path(plugin_dir: Path, slot_id: str) -> Path:
    if slot_id and slot_id != "default":
        return plugin_dir / "logs" / "slots" / slot_id / "policy.json"
    return plugin_dir / "logs" / "policy.json"
