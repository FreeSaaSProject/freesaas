"""Shared slot farm for personal channel clients.

Each slot has one device token and one profile. Jobs name the slot.
Personal messages post at once. Groups wait for a two-minute batch.
"""

from __future__ import annotations

import json
import os
import re
import ssl
import threading
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple

from workers.core.channel_policy import ChatPolicy, policy_path

SLOT_RE = re.compile(r"^[a-z0-9][a-z0-9_-]{0,31}$")
GROUP_WAIT = 120


def clean_slot(raw: Any) -> str:
    slot = str(raw or "").strip().lower()
    return slot if SLOT_RE.match(slot) else ""


def slots_from_config(cfg: Dict[str, Any], plugin_dir: Path, profile_name: str) -> List[Dict[str, Any]]:
    rows: List[Dict[str, Any]] = []
    seen = set()
    raw_slots = cfg.get("slots")
    if isinstance(raw_slots, list) and raw_slots:
        for item in raw_slots:
            if not isinstance(item, dict):
                continue
            slot = clean_slot(item.get("id"))
            if not slot or slot in seen:
                continue
            seen.add(slot)
            profile = str(item.get("profile") or "").strip()
            if not profile:
                profile = f"logs/{profile_name}" if slot == "default" else f"logs/slots/{slot}/{profile_name}"
            rows.append(
                {
                    "id": slot,
                    "token": str(item.get("token") or "").strip(),
                    "allow_send": bool(item.get("allow_send", False)),
                    "profile": plugin_dir / profile,
                    "label": str(item.get("label") or slot),
                }
            )
        return rows
    rows.append(
        {
            "id": "default",
            "token": str(cfg.get("token") or "").strip(),
            "allow_send": bool(cfg.get("allow_send", False)),
            "profile": plugin_dir / "logs" / profile_name,
            "label": "default",
        }
    )
    return rows


def load_json(path: Path) -> dict:
    if not path.is_file():
        return {}
    data = json.loads(path.read_text(encoding="utf-8"))
    return data if isinstance(data, dict) else {}


def write_status(plugin_dir: Path, status: dict) -> None:
    logs = plugin_dir / "logs"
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


class GroupBatch:
    def __init__(self, path: Path):
        self.path = path
        self.lock = threading.Lock()
        self.chats: Dict[str, dict] = {}
        self.due_at = 0.0
        self._load()

    def pending(self) -> int:
        with self.lock:
            return sum(len(chat.get("messages") or []) for chat in self.chats.values())

    def add(self, chat: dict) -> None:
        ext = str(chat.get("ext_id") or "")
        if not ext:
            return
        with self.lock:
            current = self.chats.get(ext)
            if current is None:
                self.chats[ext] = chat
            else:
                current.setdefault("messages", []).extend(chat.get("messages") or [])
            if self.due_at <= 0:
                self.due_at = time.time() + GROUP_WAIT
            self._save()

    def due(self) -> bool:
        with self.lock:
            return bool(self.chats) and self.due_at > 0 and time.time() >= self.due_at

    def take(self) -> List[dict]:
        with self.lock:
            rows = list(self.chats.values())
            self.chats = {}
            self.due_at = 0.0
            self._save()
            return rows

    def restore(self, chats: List[dict]) -> None:
        with self.lock:
            for chat in chats:
                ext = str(chat.get("ext_id") or "")
                if not ext:
                    continue
                current = self.chats.get(ext)
                if current is None:
                    self.chats[ext] = chat
                else:
                    current.setdefault("messages", []).extend(chat.get("messages") or [])
            if self.chats and self.due_at <= 0:
                self.due_at = time.time() + 15
            self._save()

    def _load(self) -> None:
        if not self.path.is_file():
            return
        try:
            data = json.loads(self.path.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return
        if isinstance(data, dict):
            self.chats = {str(k): v for k, v in data.items() if isinstance(v, dict)}
            if self.chats:
                self.due_at = time.time() + GROUP_WAIT

    def _save(self) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self.path.write_text(json.dumps(self.chats, ensure_ascii=False), encoding="utf-8")


class Slot:
    def __init__(self, spec: Dict[str, Any], mode: str, plugin_dir: Path, sim: Any, live: Any = None):
        self.id = str(spec["id"])
        self.token = str(spec.get("token") or "")
        self.allow_send = bool(spec.get("allow_send"))
        self.profile = Path(spec["profile"])
        self.label = str(spec.get("label") or self.id)
        self.mode = mode
        self.sim = sim
        self.live = live
        self.detail = "starting"
        self.last_post = ""
        buffer = plugin_dir / "logs" / "group-buffer.json"
        if self.id != "default":
            buffer = plugin_dir / "logs" / "slots" / self.id / "group-buffer.json"
        self.groups = GroupBatch(buffer)
        self.policy = ChatPolicy(policy_path(plugin_dir, self.id))

    def snapshot(self) -> Dict[str, Any]:
        live = self.live.snapshot() if self.live is not None else {}
        phase = str(live.get("phase") or self.detail)
        ready = bool(live.get("session_ready")) if self.mode == "live" else self.mode == "simulator"
        return {
            "id": self.id,
            "label": self.label,
            "phase": phase,
            "need_login": bool(live.get("need_login") or live.get("need_qr")),
            "need_qr": bool(live.get("need_qr")),
            "session_ready": ready,
            "allow_send": self.allow_send,
            "detail": str(live.get("detail") or self.detail),
            "last_post": self.last_post,
            "covered": bool(live.get("covered")),
            "group_pending": self.groups.pending(),
            **self.policy.snapshot(),
        }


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
        return {
            "ok": self.ok,
            "version": self.version,
            "mode": self.mode,
            "phase": str(first.get("phase") or self.detail),
            "need_login": any(bool(row.get("need_login")) for row in rows),
            "need_qr": any(bool(row.get("need_qr")) for row in rows),
            "session_ready": any(bool(row.get("session_ready")) for row in rows),
            "allow_send": any(bool(row.get("allow_send")) for row in rows),
            "detail": str(first.get("detail") or self.detail),
            "slots": rows,
            "slot_count": len(rows),
        }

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
        if op == "login":
            return 200, self._login(slot, data)
        if op == "history":
            return 200, self._call(slot, "history", data)
        if op == "search":
            return 200, self._call(slot, "search", data)
        if op == "open":
            return 200, self._call(slot, "open", data)
        if op != "send":
            return 400, {"ok": False, "error": "bad_op"}
        if not slot.allow_send:
            return 200, {"ok": False, "error": "send_disabled"}
        return 200, self._call(slot, "send", data)

    def _login(self, slot: Slot, data: Dict[str, Any]) -> Dict[str, Any]:
        if slot.mode == "simulator":
            out = slot.sim.login(data)
            out["slot"] = slot.id
            return out
        if slot.live is None:
            return {"ok": False, "error": "not_signed_in"}
        out = slot.live.submit_login(data)
        out["slot"] = slot.id
        return out

    def _call(self, slot: Slot, kind: str, data: Dict[str, Any]) -> Dict[str, Any]:
        if slot.mode == "simulator":
            try:
                if kind == "history":
                    out = slot.sim.history(str(data.get("chat_ext") or ""), int(data.get("from_ms") or 0), int(data.get("limit") or 30))
                elif kind == "search":
                    out = slot.sim.search(str(data.get("query") or ""))
                elif kind == "open":
                    out = slot.sim.open_dialog(str(data.get("peer_ext") or ""))
                else:
                    ack = slot.sim.send(
                        str(data.get("chat_ext") or ""),
                        str(data.get("text") or ""),
                        str(data.get("reply_to") or ""),
                        str(data.get("op_id") or ""),
                    )
                    out = {"ok": True, "provider_msg_id": str(ack.get("provider_msg_id") or "")}
            except (KeyError, PermissionError, ValueError) as exc:
                return {"ok": False, "error": str(exc)}
            out["slot"] = slot.id
            return out
        if slot.live is None:
            return {"ok": False, "error": "not_signed_in"}
        method = getattr(slot.live, "submit_" + kind)
        out = method(data)
        if isinstance(out, dict):
            out["slot"] = slot.id
            return out
        return {"ok": False, "error": kind + "_failed"}


def run_farm(
    plugin_dir: Path,
    plugin_id: str,
    profile_name: str,
    make_sim: Callable[[], Any],
    make_live: Callable[[Slot, Dict[str, Any]], Any],
    stop_flag: Callable[[], bool],
    port: int,
    version: str,
) -> int:
    from workers.core.gateway import local_api

    api = Api(version)
    local_api.serve(port, api.handle)
    cfg_path = plugin_dir / "configs" / "local.json"
    example = plugin_dir / "configs" / "example.json"

    def current() -> dict:
        return load_json(cfg_path if cfg_path.is_file() else example)

    cfg = current()
    if str(cfg.get("mode") or "live") == "live":
        from workers.core.channel_lan_proxy import ensure_from_config

        ensure_from_config(cfg)
    api.mode = str(cfg.get("mode") or "live")
    specs = slots_from_config(cfg, plugin_dir, profile_name)
    threads: List[threading.Thread] = []
    if api.mode == "simulator":
        api.detail = "simulator"
        for spec in specs:
            slot = Slot(spec, "simulator", plugin_dir, make_sim())
            slot.detail = "simulator"
            api.slots[slot.id] = slot
    elif api.mode == "live" and not cfg.get("paused"):
        for spec in specs:
            slot = Slot(spec, "live", plugin_dir, make_sim())
            live = make_live(slot, cfg)
            live.policy = slot.policy
            slot.live = live
            api.slots[slot.id] = slot
            thread = threading.Thread(target=live.run, args=(slot.allow_send,), name=plugin_id + "-" + slot.id, daemon=True)
            threads.append(thread)
            thread.start()
    else:
        api.ok = False
        api.detail = "paused" if cfg.get("paused") else "bad_mode"
        for spec in specs:
            slot = Slot(spec, api.mode, plugin_dir, make_sim())
            slot.detail = api.detail
            api.slots[slot.id] = slot

    def pump() -> None:
        while not stop_flag():
            fresh_cfg = current()
            by_id = {row["id"]: row for row in slots_from_config(fresh_cfg, plugin_dir, profile_name)}
            for slot in api.slots.values():
                fresh = by_id.get(slot.id)
                if fresh is not None:
                    slot.allow_send = bool(fresh.get("allow_send"))
                    slot.token = str(fresh.get("token") or slot.token)
                    if slot.live is not None:
                        slot.live.set_state(allow_send=slot.allow_send)
                if slot.mode == "live":
                    slot.flush_groups(fresh_cfg)
            status = api.status()
            write_status(
                plugin_dir,
                {
                    "plugin": plugin_id,
                    "ok": bool(status.get("ok")),
                    "updated_at": int(time.time()),
                    "activity": {"phase": status.get("phase"), "detail": status.get("detail")},
                    "messages": status,
                    "paused": bool(fresh_cfg.get("paused")),
                },
            )
            time.sleep(2)

    def flush_groups(self: Slot, fresh_cfg: dict, force: bool = False) -> None:
        if not force and not self.groups.due():
            return
        chats = self.policy.keep(self.groups.take())
        if not chats:
            return
        res = post_events(fresh_cfg, self.token, chats, False)
        if res.get("ok"):
            self.last_post = "groups ok"
            return
        self.groups.restore(chats)
        self.last_post = "groups " + str(res.get("error") or "fail")

    Slot.flush_groups = flush_groups  # type: ignore[attr-defined]
    threading.Thread(target=pump, name=plugin_id + "-status", daemon=True).start()
    while not stop_flag():
        time.sleep(1)
    for slot in api.slots.values():
        if slot.live is not None:
            slot.live.stop()
        if slot.mode == "live":
            slot.flush_groups(current(), True)
    return 0
