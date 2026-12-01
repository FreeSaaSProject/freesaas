"""agent_host widget: Hermes agent status. Read-only; «probe now» only queues a probe for the worker."""
from __future__ import annotations

import json
import time
from pathlib import Path
from typing import Any, Dict

ROOT = Path(__file__).resolve().parent
STATUS_PATH = ROOT / "logs" / "status.json"
PROBE_REQUEST = ROOT / "logs" / "probe.request"
PLUGIN_ID = "agent_host"

try:
    from workers.core.i18n import t as _i18n_t
except Exception:  # noqa: BLE001
    def _i18n_t(key: str, **kwargs: Any) -> str:  # type: ignore
        return key


def _t(key: str, **kwargs: Any) -> str:
    return _i18n_t(key, plugin=PLUGIN_ID, **kwargs)


def _load_json(path: Path) -> Dict[str, Any]:
    if not path.is_file():
        return {}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, json.JSONDecodeError):
        return {}


def _esc(s: Any) -> str:
    return (
        str("" if s is None else s)
        .replace("&", "&amp;")
        .replace("<", "&lt;")
        .replace(">", "&gt;")
        .replace('"', "&quot;")
    )


def _ago(ts: Any) -> str:
    try:
        sec = max(0, int(time.time()) - int(ts))
    except (TypeError, ValueError):
        return "—"
    if sec < 120:
        return f"{sec}s"
    if sec < 7200:
        return f"{sec // 60}m"
    return f"{sec // 3600}h"


def snapshot(ctx: Dict[str, Any]) -> Dict[str, Any]:
    return {"status": _load_json(STATUS_PATH)}


def render_html(snap: Dict[str, Any], ctx: Dict[str, Any]) -> str:
    st = snap.get("status") or {}
    hermes = st.get("hermes") if isinstance(st.get("hermes"), dict) else {}
    act = st.get("activity") if isinstance(st.get("activity"), dict) else {}
    meta = st.get("meta") if isinstance(st.get("meta"), dict) else {}
    btn = (
        f'<button type="button" data-act="probe_now" data-plugin="{PLUGIN_ID}">'
        f"{_esc(_t('agent_host.probe_now'))}</button>"
    )

    if not hermes:
        return (
            f'<div class="muted">{_esc(_t("agent_host.waiting"))}</div>'
            f'<div style="margin-top:8px">{btn}</div>'
        )

    if not hermes.get("hermes_found", False):
        return (
            f'<div class="bad">{_esc(hermes.get("error") or _t("agent_host.hermes_missing", path="?"))}</div>'
            f'<div style="margin-top:8px">{btn}</div>'
        )

    ok = bool(hermes.get("ok"))
    link_cls = "ok" if ok else "bad"
    if not hermes.get("mcp_enabled"):
        link_txt = _t("agent_host.link_off")
    elif ok:
        link_txt = _t("agent_host.link_ok", n=hermes.get("tools") or 0)
    else:
        link_txt = _t("agent_host.link_bad")

    gw_on = bool(hermes.get("gateway_running"))
    gw_cls = "ok" if gw_on else "muted"
    gw_txt = _t("agent_host.gateway_on") if gw_on else _t("agent_host.gateway_off")

    latency = hermes.get("latency_ms")
    latency_html = (
        f' · <span class="muted">{_esc(_t("agent_host.latency", ms=latency))}</span>' if latency else ""
    )
    error = hermes.get("error") or ""
    error_html = (
        f'<div class="bad" style="margin-top:4px;word-break:break-all">{_esc(error)}</div>' if error else ""
    )

    return f"""
<div class="muted">
  <span class="{link_cls}"><b>{_esc(link_txt)}</b></span>{latency_html}
  · <span class="{gw_cls}">{_esc(gw_txt)}</span>
</div>
<div class="muted" style="margin-top:4px">
  {_esc(_t("agent_host.model"))} <code>{_esc(hermes.get("model") or "—")}</code>
  · {_esc(_t("agent_host.version"))} <code>{_esc(hermes.get("hermes_version") or "—")}</code>
  · <code>{_esc(hermes.get("mcp_server") or "—")}</code>
</div>
<div class="activity" style="margin-top:4px"><span class="phase">{_esc(act.get("phase"))}</span>
  <span class="muted">{_esc(act.get("detail"))}</span></div>
<div class="muted" style="margin-top:2px">
  {_esc(_t("agent_host.checked", ago=_ago(hermes.get("checked_at"))))}
  · <span class="muted" style="word-break:break-all">{_esc(meta.get("hermes_home") or "")}</span>
</div>
{error_html}
<div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:6px">{btn}</div>
"""


def handle_action(action: str, payload: Dict[str, Any], ctx: Dict[str, Any]) -> str:
    if action == "probe_now":
        PROBE_REQUEST.parent.mkdir(parents=True, exist_ok=True)
        PROBE_REQUEST.write_text(str(int(time.time())) + "\n", encoding="utf-8")
        return _t("agent_host.probe_queued")
    return _t("agent_host.unknown_action", action=action)
