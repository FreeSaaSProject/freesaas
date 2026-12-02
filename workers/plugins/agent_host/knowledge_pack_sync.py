"""Sync managed FreeSaaS Knowledge Pack into Hermes skills/ (adapter-only, not LLM).

Reads FREESAAS_BASE_URL + FREESAAS_EMPLOYEE_TOKEN (or FREESAAS_TOKEN) from the
employee HERMES_HOME .env, calls context.get, downloads the zip when version
changes, and atomically replaces skills/freesaas-knowledge/.
"""
from __future__ import annotations

import hashlib
import io
import json
import os
import shutil
import tempfile
import urllib.error
import urllib.request
import zipfile
from pathlib import Path
from typing import Any, Dict, Optional, Tuple

SKILL_SLUG = "freesaas-knowledge"
STATE_NAME = "freesaas_knowledge_pack.json"


def _load_dotenv(home: Path) -> Dict[str, str]:
    env: Dict[str, str] = {}
    path = home / ".env"
    if not path.is_file():
        return env
    try:
        for line in path.read_text(encoding="utf-8").splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, _, v = line.partition("=")
            env[k.strip()] = v.strip().strip('"').strip("'")
    except OSError:
        return env
    return env


def _request(url: str, token: str, timeout: float = 30.0) -> Tuple[int, bytes, Dict[str, str]]:
    req = urllib.request.Request(
        url,
        headers={
            "Authorization": f"Bearer {token}",
            "Accept": "application/json, application/zip, */*",
            "User-Agent": "freesaas-agent-host-knowledge-pack/1",
        },
        method="GET",
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            headers = {k.lower(): v for k, v in resp.headers.items()}
            return int(resp.status), resp.read(), headers
    except urllib.error.HTTPError as e:
        body = e.read() if hasattr(e, "read") else b""
        headers = {k.lower(): v for k, v in (e.headers.items() if e.headers else [])}
        return int(e.code), body, headers
    except Exception:
        return 0, b"", {}


def sync_knowledge_pack(hermes_home: str, *, base_url: str = "", token: str = "") -> Dict[str, Any]:
    """Return {ok, skipped?, updated?, version?, error?}."""
    home = Path(os.path.expanduser(hermes_home)).resolve()
    dotenv = _load_dotenv(home)
    base = (base_url or dotenv.get("FREESAAS_BASE_URL") or dotenv.get("FREESAAS_URL") or "").rstrip("/")
    tok = token or dotenv.get("FREESAAS_EMPLOYEE_TOKEN") or dotenv.get("FREESAAS_TOKEN") or ""
    if not base or not tok:
        return {"ok": True, "skipped": True, "reason": "no_base_or_token"}

    known_path = home / "state" / STATE_NAME
    known_int = 0
    if known_path.is_file():
        try:
            known = json.loads(known_path.read_text(encoding="utf-8"))
            known_int = int(known.get("version_int") or 0)
        except (OSError, ValueError, TypeError, json.JSONDecodeError):
            known_int = 0

    import urllib.parse

    ctx_url = (
        f"{base}/ai-employees/api/context?format=json&"
        + urllib.parse.urlencode({"known_versions": json.dumps({"knowledge_pack": known_int})})
    )
    code, body, _ = _request(ctx_url, tok)
    if code != 200:
        return {"ok": False, "error": f"context_http_{code}"}
    try:
        ctx = json.loads(body.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        return {"ok": False, "error": "context_bad_json"}

    versions = ctx.get("versions") if isinstance(ctx, dict) else None
    pack = ctx.get("knowledge_pack") if isinstance(ctx, dict) else None
    unchanged = ctx.get("unchanged") if isinstance(ctx, dict) else None
    if isinstance(unchanged, dict) and unchanged.get("knowledge_pack"):
        return {"ok": True, "skipped": True, "reason": "unchanged", "version_int": known_int}
    if not isinstance(pack, dict):
        # Version present but body truncated — fetch meta
        meta_url = f"{base}/ai-employees/api/knowledge/pack?meta=1&format=json"
        code, body, _ = _request(meta_url, tok)
        if code != 200:
            return {"ok": True, "skipped": True, "reason": "no_pack_meta"}
        try:
            pack = json.loads(body.decode("utf-8"))
        except (UnicodeDecodeError, json.JSONDecodeError):
            return {"ok": False, "error": "meta_bad_json"}

    version = str(pack.get("version") or "")
    version_int = int(pack.get("version_int") or (versions or {}).get("knowledge_pack") or 0)
    expect_sha = str(pack.get("sha256") or "")
    if version_int and version_int == known_int and expect_sha:
        return {"ok": True, "skipped": True, "reason": "same_version", "version_int": version_int}

    dl = str(pack.get("download") or "/ai-employees/api/knowledge/pack")
    if not dl.startswith("http"):
        dl = base + dl
    code, zbytes, headers = _request(dl, tok, timeout=120.0)
    if code != 200 or not zbytes:
        return {"ok": False, "error": f"download_http_{code}"}
    got_sha = hashlib.sha256(zbytes).hexdigest()
    hdr_sha = headers.get("x-knowledge-pack-sha256") or expect_sha
    if hdr_sha and got_sha != hdr_sha:
        return {"ok": False, "error": "checksum_mismatch"}

    skills = home / "skills"
    skills.mkdir(parents=True, exist_ok=True)
    target = skills / SKILL_SLUG
    tmp_root = Path(tempfile.mkdtemp(prefix="freesaas-kpack-"))
    try:
        with zipfile.ZipFile(io.BytesIO(zbytes)) as zf:
            zf.extractall(tmp_root)
        # zip contains freesaas-knowledge/...
        src = tmp_root / SKILL_SLUG
        if not src.is_dir():
            # flat extract fallback
            src = tmp_root
        staging = skills / (SKILL_SLUG + ".new")
        if staging.exists():
            shutil.rmtree(staging)
        shutil.copytree(src, staging)
        bak = skills / (SKILL_SLUG + ".bak")
        if bak.exists():
            shutil.rmtree(bak)
        if target.exists():
            target.rename(bak)
        staging.rename(target)
        if bak.exists():
            shutil.rmtree(bak)
    finally:
        shutil.rmtree(tmp_root, ignore_errors=True)

    known_path.parent.mkdir(parents=True, exist_ok=True)
    known_path.write_text(
        json.dumps({"version": version, "version_int": version_int, "sha256": got_sha}, ensure_ascii=False, indent=2)
        + "\n",
        encoding="utf-8",
    )
    return {"ok": True, "updated": True, "version": version, "version_int": version_int, "sha256": got_sha}
