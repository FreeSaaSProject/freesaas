#!/usr/bin/env python3
"""MAX worker farm. Each slot is one window and one FreeSaaS account token."""

from __future__ import annotations

import json
import os
import signal
import ssl
import sys
import threading
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

PLUGIN_DIR = Path(__file__).resolve().parent
REPO = PLUGIN_DIR.parents[2]
for path in (str(PLUGIN_DIR), str(REPO)):
    if path not in sys.path:
        sys.path.insert(0, path)

from filter import chat_kind, event_chat, should_batch, should_forward  # noqa: E402
from workers.core.channel_policy import ChatPolicy, policy_path  # noqa: E402
from group_batch import GroupBatch  # noqa: E402
from live import LiveMax  # noqa: E402
from simulator import MaxSimulator  # noqa: E402
from slots import slots_from_config  # noqa: E402
from workers.core.gateway import local_api  # noqa: E402

_STOP = False


def _on_signal(_signum: int, _frame: Any) -> None:
    global _STOP
    _STOP = True


def load_config() -> dict:
    path = PLUGIN_DIR / "configs" / "local.json"
    if not path.is_file():
        path = PLUGIN_DIR / "configs" / "example.json"
    if not path.is_file():
        return {}
    return json.loads(path.read_text(encoding="utf-8"))


def write_status(status: dict) -> None:
    logs = PLUGIN_DIR / "logs"
    logs.mkdir(parents=True, exist_ok=True)
    tmp = logs / ".status.json.tmp"
    tmp.write_text(json.dumps(status, ensure_ascii=False, indent=2), encoding="utf-8")
    os.replace(tmp, logs / "status.json")


def ssl_context(cfg: dict) -> ssl.SSLContext:
    if cfg.get("verify_ssl", True) is False:
        return ssl._create_unverified_context()
    ca = str(cfg.get("ca_bundle") or "").strip()
    if ca:
        ctx = ssl.create_default_context(cafile=ca)
        ctx.load_default_certs()
        if hasattr(ssl, "VERIFY_X509_STRICT"):
            ctx.verify_flags &= ~ssl.VERIFY_X509_STRICT
        return ctx
    return ssl.create_default_context()


def post_events(cfg: dict, token: str, chats: List[dict], historical: bool) -> dict:
    """Called for a personal message, the login snapshot, or a group batch."""
    base = str(cfg.get("base_url") or "").rstrip("/")
    token = str(token or "").strip()
    if not base or not token.startswith("fsmg_") or not chats:
        return {"ok": False, "error": "config"}
    data = json.dumps({"chats": chats, "historical": historical}).encode("utf-8")
    req = urllib.request.Request(
        base + "/agent/messages/events",
        data=data,
        method="POST",
        headers={
            "Authorization": "Bearer " + token,
            "Accept": "application/json",
            "Content-Type": "application/json",
        },
    )
    try:
        with urllib.request.urlopen(req, timeout=60, context=ssl_context(cfg)) as resp:
            body = json.loads(resp.read().decode("utf-8"))
            return body if isinstance(body, dict) else {"ok": False, "error": "bad_json"}
    except urllib.error.HTTPError as exc:
        return {"ok": False, "error": f"http_{exc.code}"}
    except (urllib.error.URLError, TimeoutError, json.JSONDecodeError, ssl.SSLError) as exc:
        return {"ok": False, "error": str(exc)}


class Slot:
    def __init__(self, spec: Dict[str, Any], mode: str):
        self.id = str(spec["id"])
        self.token = str(spec.get("token") or "")
        self.allow_send = bool(spec.get("allow_send"))
        self.profile = Path(spec["profile"])
        self.label = str(spec.get("label") or self.id)
        self.mode = mode
        self.live: Optional[LiveMax] = None
        self.sim = MaxSimulator()
        self.detail = "starting"
        self.last_post = ""
        buffer = PLUGIN_DIR / "logs" / "group-buffer.json"
        if self.id != "default":
            buffer = PLUGIN_DIR / "logs" / "slots" / self.id / "group-buffer.json"
        self.groups = GroupBatch(buffer)
        self.policy = ChatPolicy(policy_path(PLUGIN_DIR, self.id))

    def snapshot(self) -> Dict[str, Any]:
        live = self.live.snapshot() if self.live is not None else {}
        phase = str(live.get("phase") or self.detail)
        return {
            "id": self.id,
            "label": self.label,
            "phase": phase,
            "need_qr": bool(live.get("need_qr")) if self.mode == "live" else False,
            "session_ready": bool(live.get("session_ready")) if self.mode == "live" else self.mode == "simulator",
            "allow_send": self.allow_send,
            "detail": str(live.get("detail") or self.detail),
            "events": int(live.get("events") or 0),
            "event_types": list(live.get("event_types") or []),
            "hidden": bool(live.get("hidden")),
            "covered": bool(live.get("covered")),
            "last_post": self.last_post,
            "packets": int(live.get("packets") or 0),
            "frames": int(live.get("frames") or 0),
            "frame_kind": str(live.get("frame_kind") or ""),
            "frame_head": list(live.get("frame_head") or []),
            "frame_len": int(live.get("frame_len") or 0),
            "install_error": str(live.get("install_error") or ""),
            "parse_fail": int(live.get("parse_fail") or 0),
            "last_opcode": int(live.get("last_opcode") or 0),
            "contacts_known": int(live.get("contacts_known") or 0),
            "contact_fetch": str(live.get("contact_fetch") or ""),
            "unnamed": int(live.get("unnamed") or 0),
            "href": str(live.get("href") or ""),
            "ready_state": str(live.get("ready_state") or ""),
            "text_len": int(live.get("text_len") or 0),
            "group_pending": self.groups.pending(),
            **self.policy.snapshot(),
        }

    def flush_groups(self, force: bool = False) -> None:
        if not force and not self.groups.due():
            return
        chats = self.policy.keep(self.groups.take())
        if not chats:
            return
        if self.live is not None:
            self.live.fill_sender_names(chats)
            self.live.fill_chat_photos(chats)
        current = load_config()
        res = post_events(current, self.token, chats, False)
        count = sum(len(chat.get("messages") or []) for chat in chats)
        if res.get("ok"):
            self.last_post = "groups " + str(count) + " ok"
            return
        self.groups.restore(chats)
        self.last_post = "groups " + str(res.get("error") or "fail")


class Api:
    def __init__(self, version: str):
        self.version = version
        self.mode = "live"
        self.ok = True
        self.detail = "starting"
        self.slots: Dict[str, Slot] = {}

    def resolve(self, data: Dict[str, Any]) -> Tuple[Optional[Slot], str]:
        wanted = str(data.get("slot") or "").strip().lower()
        if wanted:
            slot = self.slots.get(wanted)
            return (slot, "") if slot is not None else (None, "unknown_slot")
        if len(self.slots) == 1:
            return next(iter(self.slots.values())), ""
        if not self.slots:
            return None, "no_slot"
        return None, "slot_required"

    def status(self) -> Dict[str, Any]:
        rows = [slot.snapshot() for slot in self.slots.values()]
        first = rows[0] if rows else {}
        phase = str(first.get("phase") or self.detail)
        ready = any(bool(row.get("session_ready")) for row in rows) if rows else False
        return {
            "ok": self.ok and all(str(row.get("phase") or "") != "error" for row in rows),
            "version": self.version,
            "mode": self.mode,
            "phase": phase,
            "need_qr": any(bool(row.get("need_qr")) for row in rows),
            "session_ready": ready,
            "allow_send": any(bool(row.get("allow_send")) for row in rows),
            "detail": str(first.get("detail") or self.detail),
            "events": sum(int(row.get("events") or 0) for row in rows),
            "slots": rows,
            "slot_count": len(rows),
            "hidden": all(bool(row.get("hidden")) for row in rows) if rows else False,
            "covered": all(bool(row.get("covered")) for row in rows) if rows else False,
            "last_post": str(first.get("last_post") or ""),
            "contacts_known": sum(int(row.get("contacts_known") or 0) for row in rows),
            "group_pending": sum(int(row.get("group_pending") or 0) for row in rows),
        }

    def flush_groups(self, force: bool = False) -> None:
        for slot in self.slots.values():
            slot.flush_groups(force)

    def handle(self, req: Any) -> Tuple[int, Dict[str, Any]]:
        if req.method == "GET" and req.path == "/status":
            return 200, self.status()
        if req.method != "POST" or req.path != "/jobs":
            return 404, {"ok": False, "error": "not_found"}
        data = req.json()
        if not isinstance(data, dict):
            return 400, {"ok": False, "error": "bad_op"}
        slot, err = self.resolve(data)
        if slot is None:
            return 200, {"ok": False, "error": err}
        op = str(data.get("op") or "")
        if op == "policy":
            out = slot.policy.apply(data)
            out["slot"] = slot.id
            return 200, out
        if op == "history":
            if slot.mode == "simulator":
                return 200, {"ok": True, "messages": [], "slot": slot.id}
            if slot.live is None:
                return 200, {"ok": False, "error": "not_signed_in"}
            out = slot.live.submit_history(data)
            out["slot"] = slot.id
            return 200, out
        if op == "search":
            if slot.mode == "simulator":
                found = slot.sim.search(str(data.get("query") or ""))
                found["slot"] = slot.id
                return 200, found
            if slot.live is None:
                return 200, {"ok": False, "error": "not_signed_in", "people": []}
            out = slot.live.submit_search(data)
            out["slot"] = slot.id
            return 200, out
        if op == "open":
            if slot.mode == "simulator":
                try:
                    opened = slot.sim.open_dialog(str(data.get("peer_ext") or ""))
                except KeyError as exc:
                    return 200, {"ok": False, "error": str(exc)}
                opened["slot"] = slot.id
                return 200, opened
            if slot.live is None:
                return 200, {"ok": False, "error": "not_signed_in"}
            out = slot.live.submit_open(data)
            out["slot"] = slot.id
            return 200, out
        if op != "send":
            return 400, {"ok": False, "error": "bad_op"}
        if not slot.allow_send:
            return 200, {"ok": False, "error": "send_disabled"}
        if slot.mode == "simulator":
            try:
                ack = slot.sim.send(
                    str(data.get("chat_ext") or ""),
                    str(data.get("text") or ""),
                    str(data.get("reply_to") or ""),
                    str(data.get("op_id") or ""),
                )
            except (KeyError, PermissionError) as exc:
                return 200, {"ok": False, "error": str(exc)}
            if ack.get("lost"):
                return 200, {"ok": False, "error": "unconfirmed"}
            return 200, {"ok": True, "provider_msg_id": str(ack.get("provider_msg_id") or ""), "slot": slot.id}
        if slot.live is None:
            return 200, {"ok": False, "error": "not_signed_in"}
        out = slot.live.submit_send(data)
        out["slot"] = slot.id
        return 200, out


def snapshot_chats(payload: Dict[str, Any], policy: Optional[ChatPolicy] = None) -> List[dict]:
    out: List[dict] = []
    for chat in payload.get("chats") or []:
        if not isinstance(chat, dict):
            continue
        row = {
            "chatId": chat.get("chatId"),
            "peerId": chat.get("peerId"),
            "chatType": chat.get("chatType"),
            "chatTypeKnown": bool(chat.get("chatType")),
            "chatMuteKnown": True,
            "isMutedChat": bool(chat.get("isMutedChat")),
            "chatTitle": chat.get("chatTitle"),
            "text": chat.get("lastText"),
            "lastText": chat.get("lastText"),
            "messageId": chat.get("lastMessageId"),
            "senderId": chat.get("lastSenderId"),
            "lastSenderName": chat.get("lastSenderName"),
            "senderName": chat.get("chatTitle") if not chat.get("isOwnMessage") else "",
            "timestamp": chat.get("lastTime"),
            "hasAttachment": False,
            "isOwnMessage": bool(chat.get("isOwnMessage")),
        }
        probe = {**row, "text": row.get("text") or "x", "hasAttachment": False}
        chat_id = str(row.get("chatId") or "")
        connected = policy is not None and policy.connected_only()
        if connected:
            if not policy.allows(chat_id):
                continue
        elif not should_forward(probe) and not should_batch(probe):
            continue
        mapped = event_chat(row)
        if not mapped["messages"][0]["ext_id"] or not str(row.get("text") or "").strip():
            mapped["messages"] = []
        elif mapped["kind"] == "group":
            mapped["messages"][0]["sender_name"] = str(row.get("lastSenderName") or "")
        mapped["history_gap"] = 1
        title = str(row.get("chatTitle") or "").strip()
        peer = str(row.get("peerId") or row.get("chatId") or "").strip()
        if mapped["kind"] != "group" and title and peer:
            mapped["participants"] = [{"ext_id": peer, "name": title, "is_self": False}]
        out.append(mapped)
    return out


def main() -> int:
    signal.signal(signal.SIGTERM, _on_signal)
    signal.signal(signal.SIGINT, _on_signal)
    manifest = json.loads((PLUGIN_DIR / "plugin.json").read_text(encoding="utf-8"))
    api = Api(str(manifest.get("version") or "0"))
    local_api.serve(int(manifest.get("local_api_port") or 18484), api.handle)
    cfg = load_config()
    api.mode = str(cfg.get("mode") or "live")
    specs = slots_from_config(cfg, PLUGIN_DIR)
    if not specs:
        api.ok = False
        api.detail = "no_slot"

    def make_handler(slot: Slot):
        def on_event(event: Dict[str, Any]) -> None:
            current = load_config()
            kind = str(event.get("type") or "")
            payload = event.get("payload") if isinstance(event.get("payload"), dict) else {}
            if kind == "chats_snapshot":
                chats = snapshot_chats(payload, slot.policy)
                slot.last_post = "snapshot " + str(len(payload.get("chats") or [])) + "/" + str(len(chats))
                if chats:
                    res = post_events(current, slot.token, chats, True)
                    slot.last_post += " " + ("ok" if res.get("ok") else str(res.get("error") or "fail"))
                return
            if kind != "new_message":
                return
            chat_id = str(payload.get("chatId") or "")
            mapped_kind = chat_kind(str(payload.get("chatType") or ""))
            if slot.policy.connected_only():
                if not slot.policy.allows(chat_id) or mapped_kind not in {"direct", "bot", "group", "channel"}:
                    return
                if mapped_kind in {"group", "channel"}:
                    slot.groups.add(event_chat(payload))
                    return
                chat = event_chat(payload)
                if slot.live is not None:
                    slot.live.fill_chat_photos([chat])
                res = post_events(current, slot.token, [chat], False)
                slot.last_post = "event " + ("ok" if res.get("ok") else str(res.get("error") or "fail"))
                return
            if should_forward(payload):
                if not slot.policy.allows(chat_id):
                    return
                chat = event_chat(payload)
                if slot.live is not None:
                    slot.live.fill_chat_photos([chat])
                res = post_events(current, slot.token, [chat], False)
                slot.last_post = "event " + ("ok" if res.get("ok") else str(res.get("error") or "fail"))
                return
            if should_batch(payload):
                if slot.policy.allows(chat_id):
                    slot.groups.add(event_chat(payload))

        return on_event

    threads: List[threading.Thread] = []
    if api.mode == "simulator":
        api.detail = "simulator"
        for spec in specs:
            slot = Slot(spec, "simulator")
            slot.detail = "simulator"
            api.slots[slot.id] = slot
    elif api.mode == "live" and not cfg.get("paused"):
        for index, spec in enumerate(specs):
            slot = Slot(spec, "live")
            live = LiveMax(
                slot.profile,
                make_handler(slot),
                lambda msg: None,
                on_tick=slot.flush_groups,
                window_shift=index,
            )
            slot.live = live
            api.slots[slot.id] = slot
            thread = threading.Thread(target=live.run, args=(slot.allow_send,), name="max-" + slot.id, daemon=True)
            threads.append(thread)
            thread.start()
    else:
        api.ok = False
        api.detail = "paused" if cfg.get("paused") else "bad_mode"
        for spec in specs:
            slot = Slot(spec, api.mode)
            slot.detail = api.detail
            api.slots[slot.id] = slot

    def pump_status() -> None:
        while not _STOP:
            current = load_config()
            by_id = {row["id"]: row for row in slots_from_config(current, PLUGIN_DIR)}
            for slot in api.slots.values():
                fresh = by_id.get(slot.id)
                if fresh is not None:
                    slot.allow_send = bool(fresh.get("allow_send"))
                    slot.token = str(fresh.get("token") or slot.token)
                    if slot.live is not None:
                        slot.live.set_state(allow_send=slot.allow_send)
            status = api.status()
            write_status(
                {
                    "plugin": "messages_max",
                    "ok": bool(status.get("ok")),
                    "updated_at": int(time.time()),
                    "activity": {"phase": status.get("phase"), "detail": status.get("detail")},
                    "messages": status,
                    "paused": bool(current.get("paused")),
                }
            )
            time.sleep(2)
        for slot in api.slots.values():
            if slot.live is not None:
                slot.live.stop()

    threading.Thread(target=pump_status, name="messages-status", daemon=True).start()
    while not _STOP:
        api.flush_groups()
        time.sleep(1)
    api.flush_groups(force=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
