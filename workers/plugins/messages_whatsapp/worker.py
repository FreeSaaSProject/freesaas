#!/usr/bin/env python3
"""WhatsApp Web slot farm. Each slot is one window and one device token."""

from __future__ import annotations

import json
import signal
import sys
from pathlib import Path
from typing import Any

PLUGIN_DIR = Path(__file__).resolve().parent
REPO = PLUGIN_DIR.parents[2]
for path in (str(PLUGIN_DIR), str(REPO)):
    if path not in sys.path:
        sys.path.insert(0, path)

from live import LiveWeb  # noqa: E402
from workers.core.channel_farm import load_json, run_farm  # noqa: E402
from workers.core.channel_sim import ChannelSimulator  # noqa: E402

_STOP = False


def _stop(_signum: int, _frame: Any) -> None:
    global _STOP
    _STOP = True


def main() -> int:
    signal.signal(signal.SIGTERM, _stop)
    signal.signal(signal.SIGINT, _stop)
    manifest = json.loads((PLUGIN_DIR / "plugin.json").read_text(encoding="utf-8"))
    shift = {"n": 0}

    def cfg() -> dict:
        local = PLUGIN_DIR / "configs" / "local.json"
        example = PLUGIN_DIR / "configs" / "example.json"
        return load_json(local if local.is_file() else example)

    def make_live(slot: Any, conf: dict) -> LiveWeb:
        shift["n"] += 1
        return LiveWeb("whatsapp", "https://web.whatsapp.com", slot.profile, slot.token, cfg, shift["n"])

    return run_farm(
        PLUGIN_DIR,
        "messages_whatsapp",
        "wa-profile",
        lambda: ChannelSimulator("wa", "Нина", "70001112233"),
        make_live,
        lambda: _STOP,
        int(manifest.get("local_api_port") or 18486),
        str(manifest.get("version") or "0"),
    )


if __name__ == "__main__":
    raise SystemExit(main())
