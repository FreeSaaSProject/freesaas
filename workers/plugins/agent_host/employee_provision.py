"""Auto-provision a persistent HERMES_HOME for a FreeSaaS digital employee.

Called by AgentApi on `POST /v1/agent/employees/provision` (authenticated by the host gateway).
Never polls FreeSaaS, never logs or returns secrets.
"""
from __future__ import annotations

import json
import os
import re
import shutil
import tempfile
import time
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

_UID_RE = re.compile(r"^[A-Za-z0-9_\-]{1,64}$")
_ENV_KEY_RE = re.compile(r"^[A-Z][A-Z0-9_]{0,63}$")
_MCP_NAME_RE = re.compile(r"^[A-Za-z0-9_\-]{1,64}$")

_SHARED_ASSETS = ("hermes-agent", "installs", "tools", ".hermes")


def validate_provision(body: Any) -> Tuple[Optional[Dict[str, Any]], str]:
    """Validate POST /employees/provision payload. Returns (normalized, '') or (None, reason)."""
    if not isinstance(body, dict) or int(body.get("v") or 0) != 1:
        return None, "bad_version"
    uid = str(body.get("uid") or "").strip()
    if not _UID_RE.match(uid):
        return None, "bad_uid"
    name = str(body.get("name") or "").strip()[:120]
    runtime_token = str(body.get("runtime_token") or "").strip()
    if runtime_token and not re.match(r"^fsae_[A-Za-z0-9_\-]{8,256}$", runtime_token):
        return None, "bad_runtime_token"
    mcp_url = str(body.get("mcp_url") or "").strip()
    if mcp_url and not (mcp_url.startswith("https://") or mcp_url.startswith("http://")):
        return None, "bad_mcp_url"
    mcp_server = str(body.get("mcp_server") or "").strip()
    if mcp_server and not _MCP_NAME_RE.match(mcp_server):
        return None, "bad_mcp_server"
    raw_llm = body.get("llm_env")
    llm_env: Dict[str, str] = {}
    if raw_llm is not None:
        if not isinstance(raw_llm, dict):
            return None, "bad_llm_env"
        for k, v in raw_llm.items():
            ks = str(k or "").strip()
            if not _ENV_KEY_RE.match(ks):
                return None, "bad_llm_env_key"
            vs = str(v or "").strip()
            if "\n" in vs or "\r" in vs:
                return None, "bad_llm_env_value"
            if vs:
                llm_env[ks] = vs
    inference = body.get("inference") if isinstance(body.get("inference"), dict) else {}
    return {
        "uid": uid,
        "name": name,
        "runtime_token": runtime_token,
        "mcp_url": mcp_url,
        "mcp_server": mcp_server,
        "llm_env": llm_env,
        "inference": inference,
    }, ""


def load_auto_employees(auto_map_path: Path) -> Dict[str, Any]:
    """Read employees_auto.json safely; returns {} on missing or unreadable file."""
    try:
        if not auto_map_path.is_file():
            return {}
        data = json.loads(auto_map_path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def save_auto_employees(auto_map_path: Path, data: Dict[str, Any]) -> None:
    """Atomic write of employees_auto.json."""
    auto_map_path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=".emp-auto-", dir=str(auto_map_path.parent))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(data, fh, ensure_ascii=False, indent=2, sort_keys=True)
            fh.write("\n")
        os.replace(tmp_name, auto_map_path)
    finally:
        if os.path.exists(tmp_name):
            try:
                os.unlink(tmp_name)
            except OSError:
                pass


def _patch_env_file(path: Path, updates: Dict[str, str]) -> List[str]:
    """Upsert key=value pairs in a .env file and enforce 0600 permissions."""
    if not updates:
        if path.is_file():
            try:
                os.chmod(path, 0o600)
            except OSError:
                pass
        return []
    lines: List[str] = []
    if path.is_file():
        try:
            lines = path.read_text(encoding="utf-8").splitlines()
        except OSError:
            lines = []
    seen = {k: False for k in updates}
    out: List[str] = []
    for line in lines:
        replaced = False
        for k, v in updates.items():
            if re.match(rf"^\s*{re.escape(k)}\s*=", line):
                out.append(f"{k}={v}")
                seen[k] = True
                replaced = True
                break
        if not replaced:
            out.append(line)
    for k, v in updates.items():
        if not seen[k]:
            out.append(f"{k}={v}")
    path.write_text("\n".join(out) + "\n", encoding="utf-8")
    try:
        os.chmod(path, 0o600)
    except OSError:
        pass
    return sorted(updates.keys())


def _patch_mcp_url(config_path: Path, mcp_server: str, mcp_url: str) -> bool:
    """Update mcp_servers.<mcp_server>.url in config.yaml without touching unrelated sections."""
    if not mcp_url:
        return False
    text = config_path.read_text(encoding="utf-8") if config_path.is_file() else ""
    lines = text.splitlines()
    # Find `mcp_servers:` -> `<mcp_server>:` -> `url:`
    in_mcp = False
    in_srv = False
    srv_indent = -1
    srv_line_idx = -1
    for idx, line in enumerate(lines):
        stripped = line.lstrip()
        indent = len(line) - len(stripped)
        if not stripped or stripped.startswith("#"):
            continue
        if indent == 0:
            in_mcp = stripped.startswith("mcp_servers:")
            in_srv = False
            continue
        if in_mcp and not in_srv:
            if stripped.startswith(f"{mcp_server}:"):
                in_srv = True
                srv_indent = indent
                srv_line_idx = idx
            continue
        if in_srv:
            if indent <= srv_indent:
                # Left server block without finding url:
                lines.insert(srv_line_idx + 1, " " * (srv_indent + 2) + f'url: "{mcp_url}"')
                config_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
                return True
            if stripped.startswith("url:"):
                lines[idx] = " " * indent + f'url: "{mcp_url}"'
                config_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
                return True
    if in_srv and srv_line_idx >= 0:
        lines.insert(srv_line_idx + 1, " " * (srv_indent + 2) + f'url: "{mcp_url}"')
        config_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
        return True
    # Append minimal mcp_servers block if not present.
    block = [
        "",
        "mcp_servers:",
        f"  {mcp_server}:",
        f'    url: "{mcp_url}"',
        "    headers:",
        '      Authorization: "Bearer ${FREESAAS_EMPLOYEE_TOKEN}"',
    ]
    if text and not text.endswith("\n"):
        text += "\n"
    config_path.write_text(text + "\n".join(block) + "\n", encoding="utf-8")
    return True


def provision_employee(
    req: Dict[str, Any],
    *,
    template_home: str,
    employees_root: str,
    auto_map_path: Path,
    default_mcp_server: str = "freesaas",
) -> Dict[str, Any]:
    """Create or update a persistent HERMES_HOME for `req['uid']` and register it."""
    uid = req["uid"]
    root = Path(os.path.expanduser(employees_root)).resolve()
    root.mkdir(parents=True, exist_ok=True)
    target = (root / uid).resolve()
    if target.parent != root:
        raise ValueError("invalid_target_path")
    created = not target.exists()
    target.mkdir(parents=True, exist_ok=True)

    tpl = Path(os.path.expanduser(template_home)).resolve() if template_home else None
    if tpl is not None and tpl.is_dir():
        for name in (".env", "config.yaml"):
            src = tpl / name
            dst = target / name
            if src.is_file() and not dst.exists():
                shutil.copy2(src, dst)
        for name in _SHARED_ASSETS:
            src = tpl / name
            dst = target / name
            if src.exists() and not dst.exists():
                try:
                    os.symlink(src, dst, target_is_directory=src.is_dir())
                except OSError:
                    if src.is_dir():
                        shutil.copytree(src, dst, dirs_exist_ok=True, symlinks=True)
                    elif src.is_file():
                        shutil.copy2(src, dst)

    env_updates: Dict[str, str] = {}
    if req.get("runtime_token"):
        env_updates["FREESAAS_EMPLOYEE_TOKEN"] = req["runtime_token"]
        env_updates["FREESAAS_TOKEN"] = req["runtime_token"]
    for k, v in (req.get("llm_env") or {}).items():
        env_updates[k] = v
    updated_env_keys = _patch_env_file(target / ".env", env_updates)

    mcp_server = req.get("mcp_server") or default_mcp_server or "freesaas"
    mcp_updated = _patch_mcp_url(target / "config.yaml", mcp_server, req.get("mcp_url") or "")

    if req.get("inference"):
        try:
            from qa_ephemeral_home import _patch_config  # type: ignore

            _patch_config(target / "config.yaml", req["inference"])
        except Exception:  # noqa: BLE001
            pass

    auto_map = load_auto_employees(auto_map_path)
    auto_map[uid] = {
        "hermes_home": str(target),
        "name": req.get("name") or "",
        "updated_at": int(time.time()),
    }
    save_auto_employees(auto_map_path, auto_map)

    return {
        "ok": True,
        "uid": uid,
        "hermes_home": str(target),
        "created": created,
        "updated_env_keys": updated_env_keys,
        "mcp_url_updated": mcp_updated,
    }
