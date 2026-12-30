"""MAX farm slots. One window and one device token per FreeSaaS account."""

from __future__ import annotations

import re
from pathlib import Path
from typing import Any, Dict, List

SLOT_RE = re.compile(r"^[a-z0-9][a-z0-9_-]{0,31}$")


def clean_slot(raw: Any) -> str:
    slot = str(raw or "").strip().lower()
    return slot if SLOT_RE.match(slot) else ""


def slots_from_config(cfg: Dict[str, Any], plugin_dir: Path) -> List[Dict[str, Any]]:
    """Return slot rows. A legacy config with one token becomes slot default."""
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
                profile = "logs/max-profile" if slot == "default" else f"logs/slots/{slot}/max-profile"
            rows.append(
                {
                    "id": slot,
                    "token": str(item.get("token") or "").strip(),
                    "allow_send": bool(item.get("allow_send", cfg.get("allow_send"))),
                    "profile": plugin_dir / profile,
                    "label": str(item.get("label") or slot),
                }
            )
        return rows
    rows.append(
        {
            "id": "default",
            "token": str(cfg.get("token") or "").strip(),
            "allow_send": bool(cfg.get("allow_send")),
            "profile": plugin_dir / "logs" / "max-profile",
            "label": "default",
        }
    )
    return rows
