#!/usr/bin/env python3
"""Telegram slot farm. Each slot is one window or one TDLib session and one device token."""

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

from live import LiveTelegram  # noqa: E402
from live_web import LiveTelegramWeb  # noqa: E402
from workers.core.channel_farm import load_json, run_farm  # noqa: E402
from workers.core.channel_sim import ChannelSimulator  # noqa: E402

_STOP = False


def _stop(_signum: int, _frame: Any) -> None:
    global _STOP
    _STOP = True


def use_web(conf: dict) -> bool:
    transport = str(conf.get("transport") or "").strip().lower()
    if transport == "tdlib":
        return False
    if transport == "web":
        return True
    api_id = int(conf.get("api_id") or 0)
    api_hash = str(conf.get("api_hash") or "").strip()
    return api_id < 1 or api_hash == ""


def main() -> int:
    signal.signal(signal.SIGTERM, _stop)
    signal.signal(signal.SIGINT, _stop)
    manifest = json.loads((PLUGIN_DIR / "plugin.json").read_text(encoding="utf-8"))
    shift = {"n": 0}

    def cfg() -> dict:
        local = PLUGIN_DIR / "configs" / "local.json"
        example = PLUGIN_DIR / "configs" / "example.json"
        return load_json(local if local.is_file() else example)

    web = use_web(cfg())

    def make_live(slot: Any, conf: dict) -> Any:
        if use_web(conf):
            shift["n"] += 1
            return LiveTelegramWeb(slot.profile, slot.token, cfg, shift["n"])
        return LiveTelegram(slot.profile, conf, slot.token, cfg, slot.groups.add)

    return run_farm(
        PLUGIN_DIR,
        "messages_telegram",
        "tg-web-profile" if web else "td-profile",
        lambda: ChannelSimulator("tg", "Нина", "70001112233", "nina"),
        make_live,
        lambda: _STOP,
        int(manifest.get("local_api_port") or 18485),
        str(manifest.get("version") or "0"),
    )


if __name__ == "__main__":
    raise SystemExit(main())
