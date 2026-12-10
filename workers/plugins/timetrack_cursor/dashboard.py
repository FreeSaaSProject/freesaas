"""Dashboard action handlers for timetrack_cursor plugin."""

from __future__ import annotations

from pathlib import Path
import sys

PLUGIN_DIR = Path(__file__).resolve().parent
if str(PLUGIN_DIR) not in sys.path:
    sys.path.insert(0, str(PLUGIN_DIR))

from install_hooks import install_cursor_hooks  # noqa: E402
from worker import flush_once, load_config  # noqa: E402


def handle_action(action: str, _payload: dict | None = None) -> dict:
    if action == "install_hooks":
        return install_cursor_hooks()
    if action == "flush_now":
        cfg = load_config()
        return flush_once(cfg, {})
    return {"ok": False, "error": f"unknown_action:{action}"}
