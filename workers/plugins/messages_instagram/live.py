"""Instagram Direct uses the same covered web session as WhatsApp."""

from __future__ import annotations

import importlib.util
from pathlib import Path

_WA_LIVE = Path(__file__).resolve().parents[1] / "messages_whatsapp" / "live.py"
_SPEC = importlib.util.spec_from_file_location("messages_whatsapp_live", _WA_LIVE)
if _SPEC is None or _SPEC.loader is None:
    raise ImportError("messages_whatsapp live client missing")
_MOD = importlib.util.module_from_spec(_SPEC)
_SPEC.loader.exec_module(_MOD)

LiveWeb = _MOD.LiveWeb
