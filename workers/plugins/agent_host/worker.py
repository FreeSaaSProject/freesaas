#!/usr/bin/env python3
"""FreeSaaS workers plugin: show the status of an external Hermes Agent install.

Status: on a timer (and on demand from the dashboard) it runs the Hermes CLI for
its own status and an MCP connectivity check, then writes the result to
logs/status.json. With push.enabled the timer stays local (no FreeSaaS connection).

Push (opt-in, see agent_push.py): FreeSaaS sends a task through the host gateway
(/v1/agent/tasks) and this plugin hands it to Hermes. Passive: it never polls
FreeSaaS and never calls an LLM. Secrets stay in the Hermes HERMES_HOME .env /
env vars; this process never prints or stores tokens.
"""
from __future__ import annotations

import argparse
import json
import logging
import os
import re
import subprocess
import sys
import time
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

PLUGIN_ROOT = Path(__file__).resolve().parent
_REPO_ROOT = PLUGIN_ROOT.parent.parent.parent
if str(_REPO_ROOT) not in sys.path:
    sys.path.insert(0, str(_REPO_ROOT))

try:
    from workers.core.status import StatusWriter
except ImportError:  # pragma: no cover
    StatusWriter = None  # type: ignore

try:
    from workers.core.i18n import t as _i18n_t
except ImportError:  # pragma: no cover
    def _i18n_t(key: str, **kwargs: Any) -> str:  # type: ignore
        return key

DEFAULT_CONFIG = PLUGIN_ROOT / "configs" / "local.json"
STATUS_PATH = PLUGIN_ROOT / "logs" / "status.json"
PROBE_REQUEST = PLUGIN_ROOT / "logs" / "probe.request"
PLUGIN_ID = "agent_host"

_log = logging.getLogger("agent_host.worker")
_STATUS: Any = None
_VERSION_CACHE: Dict[str, str] = {}

# Anything that looks like a credential is masked before it can reach status or logs.
_SECRET_RE = re.compile(r"(fsae_[0-9a-fA-F]+|sk-[A-Za-z0-9_\-]{8,}|Bearer\s+\S+)")
_VERSION_RE = re.compile(r"Hermes Agent\s+(v[\w.\-]+)")
_STATUS_FIELD_RE = re.compile(r"^\s*(Model|Provider|Gateway|Platforms|Jobs):\s*(.*?)\s*$", re.M)
_CONNECTED_RE = re.compile(r"Connected\s*\((\d+)ms\)")
_TOOLS_RE = re.compile(r"Tools discovered:\s*(\d+)")


def _t(key: str, **kwargs: Any) -> str:
    return _i18n_t(key, plugin=PLUGIN_ID, **kwargs)


def redact(text: str) -> str:
    return _SECRET_RE.sub("***", text or "")


def _load_json(path: Path) -> Dict[str, Any]:
    if not path.is_file():
        return {}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, json.JSONDecodeError):
        return {}


def load_config(path: Optional[Path] = None) -> Dict[str, Any]:
    cfg = _load_json(path or DEFAULT_CONFIG)
    if not cfg:
        cfg = _load_json(PLUGIN_ROOT / "configs" / "example.json")
    return cfg


def _expand(raw: str) -> str:
    return str(Path(os.path.expanduser(raw)))


def hermes_bin(cfg: Dict[str, Any]) -> str:
    return _expand(str(cfg.get("hermes_bin") or "~/.local/bin/hermes"))


def hermes_home(cfg: Dict[str, Any]) -> str:
    return _expand(str(cfg.get("hermes_home") or "~/.hermes"))


def mcp_server_name(cfg: Dict[str, Any]) -> str:
    return str(cfg.get("mcp_server") or "freesaas").strip()


def run_hermes(cfg: Dict[str, Any], args: List[str], timeout: float) -> Tuple[int, str]:
    """Run the Hermes CLI against the configured HERMES_HOME. Returns (code, redacted output)."""
    binp = hermes_bin(cfg)
    if not Path(binp).exists():
        return 127, binp
    env = os.environ.copy()
    env["HERMES_HOME"] = hermes_home(cfg)
    try:
        p = subprocess.run(
            [binp, *args],
            capture_output=True,
            text=True,
            timeout=timeout,
            env=env,
            check=False,
        )
    except subprocess.TimeoutExpired:
        return 124, "timeout"
    except OSError as e:
        return 1, redact(str(e))
    return int(p.returncode), redact((p.stdout or "") + (p.stderr or ""))


# --- parsers (pure, unit-tested) -------------------------------------------------

def parse_version(text: str) -> str:
    m = _VERSION_RE.search(text or "")
    return m.group(1) if m else ""


def parse_status(text: str) -> Dict[str, Any]:
    fields = {k.lower(): v for k, v in _STATUS_FIELD_RE.findall(text or "")}
    gw = fields.get("gateway", "")
    gw_low = gw.lower()
    return {
        "model": fields.get("model", ""),
        "provider": fields.get("provider", ""),
        "gateway_running": "running" in gw_low and "not" not in gw_low,
        "platforms": fields.get("platforms", ""),
        "jobs": fields.get("jobs", ""),
    }


def parse_mcp_list(text: str, name: str) -> Optional[bool]:
    """True = configured and enabled, False = configured but disabled, None = not configured."""
    for line in (text or "").splitlines():
        parts = line.split()
        if parts and parts[0] == name:
            return "disabled" not in line.lower()
    return None


def parse_mcp_test(text: str) -> Dict[str, Any]:
    m = _CONNECTED_RE.search(text or "")
    t = _TOOLS_RE.search(text or "")
    return {
        "connected": bool(m),
        "latency_ms": int(m.group(1)) if m else None,
        "tools": int(t.group(1)) if t else 0,
    }


def _tail(text: str, lines: int = 3) -> str:
    rows = [r.strip() for r in (text or "").splitlines() if r.strip()]
    return " | ".join(rows[-lines:])[:300]


# --- probe -----------------------------------------------------------------------

def probe(cfg: Dict[str, Any], test_mcp: bool = True) -> Dict[str, Any]:
    """`test_mcp=False` stays on this machine (no connection to FreeSaaS is made)."""
    name = mcp_server_name(cfg)
    result: Dict[str, Any] = {
        "checked_at": int(time.time()),
        "mcp_server": name,
        "ok": False,
    }

    if "version" not in _VERSION_CACHE:
        code, out = run_hermes(cfg, ["--version"], timeout=30)
        _VERSION_CACHE["version"] = parse_version(out) if code == 0 else ""
    result["hermes_version"] = _VERSION_CACHE.get("version", "")

    code, out = run_hermes(cfg, ["status"], timeout=60)
    if code == 127:
        result["error"] = _t("agent_host.hermes_missing", path=out)
        result["hermes_found"] = False
        return result
    result["hermes_found"] = True
    if code != 0:
        result["error"] = _tail(out) or f"hermes status exit {code}"
        return result
    result.update(parse_status(out))

    code, out = run_hermes(cfg, ["mcp", "list"], timeout=60)
    enabled = parse_mcp_list(out, name) if code == 0 else None
    result["mcp_configured"] = enabled is not None
    result["mcp_enabled"] = bool(enabled)
    if not enabled:
        result.update(connected=False, tools=0, latency_ms=None)
        result["error"] = _t("agent_host.link_off")
        return result
    if not test_mcp:
        result["ok"] = True
        result["mcp_tested"] = False
        return result

    code, out = run_hermes(cfg, ["mcp", "test", name], timeout=120)
    test = parse_mcp_test(out)
    result.update(test)
    if not test["connected"]:
        result["error"] = _tail(out)
    result["ok"] = bool(test["connected"])
    return result


# --- worker loop -----------------------------------------------------------------

def _status_update(**kwargs: Any) -> None:
    if _STATUS is None:
        return
    try:
        _STATUS.update(**kwargs)
    except Exception:  # noqa: BLE001
        pass


def _set_activity(phase: str, detail: str = "") -> None:
    if _STATUS is None:
        return
    try:
        _STATUS.set_activity(phase, detail)
    except Exception:  # noqa: BLE001
        pass


def setup_logging() -> None:
    logging.basicConfig(
        level=logging.INFO,
        format="%(asctime)s %(levelname)s %(message)s",
        handlers=[logging.StreamHandler(sys.stdout)],
    )


def _plugin_manifest() -> Dict[str, Any]:
    return _load_json(PLUGIN_ROOT / "plugin.json")


def start_push_mode(cfg: Dict[str, Any]) -> Optional[Any]:
    """Serve the push API on 127.0.0.1 (behind the host gateway /v1/agent/*). Opt-in via push.enabled.

    Passive: it only reacts to tasks FreeSaaS sends. It never contacts FreeSaaS and never polls Hermes.
    """
    push = cfg.get("push") if isinstance(cfg.get("push"), dict) else {}
    if not push.get("enabled"):
        return None
    from agent_push import AgentApi, StateStore
    from workers.core.gateway import local_api

    raw = Path(str(push.get("db") or "var/push/state.json")).expanduser()
    db_path = raw if raw.is_absolute() else (PLUGIN_ROOT / raw).resolve()
    api = AgentApi(
        cfg,
        StateStore(db_path),
        version=str(_plugin_manifest().get("version") or ""),
        hermes_ok=lambda: bool((_STATUS_SNAPSHOT.get("hermes") or {}).get("hermes_found", True)),
        log=_log.info,
    )
    port = int(_plugin_manifest().get("local_api_port") or 18480)
    local_api.serve(port, api.handle, log=_log.warning)
    _log.info("agent push API 127.0.0.1:%d transport=%s (behind /v1/agent/*)", port, api.kind)
    return api


_STATUS_SNAPSHOT: Dict[str, Any] = {}


def run_loop(cfg: Dict[str, Any]) -> int:
    global _STATUS
    every = max(60, int(cfg.get("probe_every_sec") or 300))
    push_api = start_push_mode(cfg)
    if StatusWriter is not None:
        _STATUS = StatusWriter(STATUS_PATH, plugin_id=PLUGIN_ID)
        _status_update(
            ok=False,
            meta={
                "hermes_bin": hermes_bin(cfg),
                "hermes_home": hermes_home(cfg),
                "mcp_server": mcp_server_name(cfg),
                "probe_every_sec": every,
            },
        )
    next_probe = 0.0
    last_push_status = 0.0
    while True:
        try:
            now = time.time()
            if PROBE_REQUEST.exists() or now >= next_probe:
                manual = PROBE_REQUEST.exists()
                try:
                    PROBE_REQUEST.unlink()
                except FileNotFoundError:
                    pass
                _set_activity("probe", _t("agent_host.probe_running"))
                # Push mode keeps timer probes local; the FreeSaaS MCP check runs only on the dashboard button.
                res = probe(cfg, test_mcp=manual or push_api is None)
                _STATUS_SNAPSHOT["hermes"] = res
                _status_update(hermes=res, ok=bool(res.get("ok")))
                _log.info(
                    "probe ok=%s gateway=%s connected=%s tools=%s",
                    res.get("ok"),
                    res.get("gateway_running"),
                    res.get("connected"),
                    res.get("tools"),
                )
                next_probe = time.time() + every
            if push_api is not None and time.time() - last_push_status >= 15:
                _status_update(push=push_api.status())
                last_push_status = time.time()
            left = max(1, int(next_probe - time.time()))
            _set_activity("idle", _t("agent_host.next_probe", sec=left))
            time.sleep(2)
        except KeyboardInterrupt:
            _set_activity("idle", "stopped")
            return 0
        except Exception as e:  # noqa: BLE001
            _log.exception("loop error: %s", e)
            _set_activity("error", redact(str(e))[:200])
            _status_update(ok=False, last_error=redact(str(e))[:400])
            time.sleep(15)


def main(argv: Optional[List[str]] = None) -> int:
    parser = argparse.ArgumentParser(description="Hermes agent status (read-only)")
    parser.add_argument("-c", "--config", type=Path, default=None, help="path to local.json")
    parser.add_argument("--once", action="store_true", help="run one probe, print JSON, exit")
    args = parser.parse_args(argv)
    setup_logging()
    cfg = load_config(args.config)
    if args.once:
        res = probe(cfg)
        print(json.dumps(res, ensure_ascii=False, indent=2))
        return 0 if res.get("ok") else 1
    if not DEFAULT_CONFIG.is_file() and not (args.config and Path(args.config).is_file()):
        _log.warning("configs/local.json missing — copy from example.json")
    return run_loop(cfg)


if __name__ == "__main__":
    raise SystemExit(main())
