"""Post Hermes session usage to FreeSaaS after a task attempt (any exit code).

Reads FREESAAS_BASE_URL + FREESAAS_EMPLOYEE_TOKEN from the employee HERMES_HOME .env
(same as knowledge_pack_sync). Idempotent on the FreeSaaS side.
"""
from __future__ import annotations

import json
import os
import re
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Dict, Optional, Tuple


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


def outcome_from_exit(code: int, tail: str = "") -> Tuple[str, str, str]:
    """Return (outcome, error_class, error_summary).

    For process_exit, summarize the *end* of stdout (oneshot answer); the start is often
    Hermes install/update noise from ephemeral HOME.
    """
    low = (tail or "").lower()
    if code == 0:
        return "completed", "", ""
    if code == 124:
        return "timeout", "timeout", "cli_timeout"
    if "429" in low or "quota" in low or "rate limit" in low or "exceeded_current_quota" in low:
        return "quota_exhausted", "rate_limit_429", "exceeded_current_quota_error"
    # Shared-checkout update fence / unfinished source-update — infrastructure, not the model.
    if (
        "update_paused" in low
        or "an update is still running" in low
        or "source-update completion failed" in low
        or "gateway draining" in low
    ):
        text = tail or ""
        summary = text[-220:] if len(text) > 220 else text
        return "process_exit", "infra_update_paused", summary
    if code < 0:
        return "cancelled", "signal", f"signal_{-code}"
    text = tail or ""
    summary = text[-220:] if len(text) > 220 else text
    return "process_exit", f"exit_{code}", summary


def _norm_id(value: str) -> str:
    return re.sub(r"\s+", "", (value or "").strip().lower())


def models_match(requested: str, actual: str) -> bool:
    """Loose equality: exact, or actual endswith requested (OpenRouter id variants)."""
    r = _norm_id(requested)
    a = _norm_id(actual)
    if not r or not a:
        return not r  # no request → no mismatch
    if r == a:
        return True
    # openai/gpt-oss-20b vs gpt-oss-20b
    if a.endswith("/" + r) or r.endswith("/" + a) or a.endswith(r) or r.endswith(a):
        return True
    return False


def _allow_fallback_false(value: Any) -> bool:
    if value is False:
        return True
    if isinstance(value, (int, float)) and int(value) == 0:
        return True
    if isinstance(value, str) and value.strip().lower() in ("0", "false", "no"):
        return True
    return False


def enforce_model_match(usage: Dict[str, Any], *, exit_code: int = 0) -> Dict[str, Any]:
    """If allow_fallback is false and actual provider/model ≠ requested, force error outcome.

    Does not invent actual from requested. Call after Hermes usage is parsed.
    """
    del exit_code  # reserved for future empty-usage heuristics
    if not _allow_fallback_false(usage.get("allow_fallback")):
        return usage

    req_p = str(usage.get("requested_provider") or "").strip()
    req_m = str(usage.get("requested_model") or "").strip()
    act_p = str(usage.get("provider") or "").strip()
    act_m = str(usage.get("model") or "").strip()
    if not req_p and not req_m:
        return usage
    if not act_p and not act_m:
        return usage

    reasons: list[str] = []
    if req_p and act_p and not models_match(req_p, act_p):
        reasons.append(f"provider:{act_p}!={req_p}")
    if req_m and act_m and not models_match(req_m, act_m):
        reasons.append(f"model:{act_m}!={req_m}")
    if not reasons:
        return usage

    usage["outcome"] = "error"
    usage["error_class"] = "model_mismatch"
    usage["error_summary"] = ("model_mismatch:" + ",".join(reasons))[:255]
    usage["model_mismatch"] = True
    try:
        print(
            f"model_mismatch requested={req_p}/{req_m} actual={act_p}/{act_m}",
            flush=True,
        )
    except Exception:  # noqa: BLE001
        pass
    return usage


def _split_prompt_buckets(out: Dict[str, Any], total_tokens: int) -> None:
    """Make input_tokens the uncached prompt bucket (FreeSaaS stores input / cache_* separately).

    Hermes ``--usage-file`` reports ``input_tokens`` as the whole prompt: the per-call line
    ``in=… out=… total=…`` has total == input + output, and cache_read is a subset of input
    (state.db ``session_model_usage`` stores the uncached remainder). Without the split the
    Resources tab double-counts every cached token. Applied only when the identity
    total == input + output holds, so a source that already reports uncached input is left alone.
    """
    inp = int(out.get("input_tokens") or 0)
    cache = int(out.get("cache_read_tokens") or 0) + int(out.get("cache_write_tokens") or 0)
    if cache <= 0 or inp < cache or total_tokens <= 0:
        return
    if total_tokens == inp + int(out.get("output_tokens") or 0):
        out["input_tokens"] = inp - cache


def parse_usage_file(path: Path) -> Dict[str, Any]:
    """Normalize hermes --usage-file JSON into FreeSaaS usage fields."""
    if not path.is_file():
        return {}
    try:
        raw = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError, UnicodeError):
        return {}
    if not isinstance(raw, dict):
        return {}

    def _i(*keys: str) -> int:
        for k in keys:
            if k in raw and raw[k] is not None:
                try:
                    return max(0, int(raw[k]))
                except (TypeError, ValueError):
                    pass
        return 0

    session_id = str(raw.get("session_id") or raw.get("session") or "")[:128]
    provider = str(raw.get("provider") or raw.get("billing_provider") or "")[:64]
    model = str(raw.get("model") or "")[:128]
    api_calls = _i("api_calls", "api_call_count", "calls")
    api_err: Optional[int] = None
    if raw.get("api_calls_error") is not None or raw.get("failed_api_calls") is not None:
        try:
            api_err = max(0, int(raw.get("api_calls_error") if raw.get("api_calls_error") is not None else raw.get("failed_api_calls")))
        except (TypeError, ValueError):
            api_err = None

    out: Dict[str, Any] = {
        "schema": 1,
        "session_id": session_id,
        "provider": provider,
        "model": model,
        "api_calls": api_calls,
        "input_tokens": _i("input_tokens", "input", "prompt_tokens_uncached"),
        "output_tokens": _i("output_tokens", "output", "completion_tokens"),
        "cache_read_tokens": _i("cache_read_tokens", "cache_read"),
        "cache_write_tokens": _i("cache_write_tokens", "cache_write"),
        "reasoning_tokens": _i("reasoning_tokens", "reasoning"),
    }
    if api_err is not None:
        out["api_calls_error"] = api_err
    _split_prompt_buckets(out, _i("total_tokens"))
    # Hermes oneshot usage-file cost fields
    for src_key, dst_key in (
        ("estimated_cost_usd", "cost_usd"),
        ("cost_usd", "cost_usd"),
        ("cost_status", "cost_status"),
        ("cost_source", "cost_source"),
        ("requested_model", "requested_model"),
        ("requested_provider", "requested_provider"),
    ):
        if raw.get(src_key) is not None and raw.get(src_key) != "":
            if dst_key == "cost_usd":
                try:
                    out["cost_usd"] = max(0.0, float(raw[src_key]))
                except (TypeError, ValueError):
                    pass
            else:
                out[dst_key] = str(raw[src_key])[:128]
    if session_id or provider or model:
        out["idempotency_key"] = f"{session_id or 'nosession'}:{provider or 'provider'}:{model or 'model'}"[:191]
    return out


def usage_from_hermes_home(hermes_home: str, since: float = 0.0) -> Dict[str, Any]:
    """Best-effort read of the latest session_model_usage row from HERMES_HOME/state.db.

    ``since`` (epoch seconds, > 0): only a row touched at/after that moment counts. Use it for a
    long-lived employee HOME, where the newest row may belong to an earlier run. state.db keeps
    the uncached input bucket, so no cache split is needed here.
    """
    import sqlite3

    db = Path(os.path.expanduser(hermes_home)) / "state.db"
    if not db.is_file():
        return {}
    where = "WHERE last_seen >= ?" if since and since > 0 else ""
    params: tuple = (float(since),) if where else ()
    try:
        con = sqlite3.connect(f"file:{db}?mode=ro", uri=True)
        row = con.execute(
            f"""
            SELECT session_id, model, billing_provider, api_call_count,
                   input_tokens, output_tokens, cache_read_tokens, cache_write_tokens,
                   reasoning_tokens, estimated_cost_usd, actual_cost_usd, cost_status, cost_source
            FROM session_model_usage
            {where}
            ORDER BY last_seen DESC, first_seen DESC
            LIMIT 1
            """,
            params,
        ).fetchone()
        con.close()
    except Exception:  # noqa: BLE001
        return {}
    if not row:
        return {}
    cost = row[10] if row[10] not in (None, 0) else row[9]
    out: Dict[str, Any] = {
        "session_id": str(row[0] or "")[:128],
        "model": str(row[1] or "")[:128],
        "provider": str(row[2] or "")[:64],
        "api_calls": int(row[3] or 0),
        "input_tokens": int(row[4] or 0),
        "output_tokens": int(row[5] or 0),
        "cache_read_tokens": int(row[6] or 0),
        "cache_write_tokens": int(row[7] or 0),
        "reasoning_tokens": int(row[8] or 0),
    }
    if cost is not None:
        try:
            out["cost_usd"] = max(0.0, float(cost))
        except (TypeError, ValueError):
            pass
    if row[11]:
        out["cost_status"] = str(row[11])[:32]
    if row[12]:
        out["cost_source"] = str(row[12])[:64]
    if out.get("session_id") or out.get("provider") or out.get("model"):
        out["idempotency_key"] = (
            f"{out.get('session_id') or 'nosession'}:{out.get('provider') or 'provider'}:"
            f"{out.get('model') or 'model'}"
        )[:191]
    return out


def post_usage_report(
    hermes_home: str,
    task_id: int,
    usage: Dict[str, Any],
    *,
    base_url: str = "",
    token: str = "",
    timeout: float = 20.0,
) -> Dict[str, Any]:
    """POST /ai-employees/api/tasks/{id}/usage. Returns {ok, skipped?, status?, error?}."""
    if task_id < 1:
        return {"ok": False, "error": "bad_task_id"}
    home = Path(os.path.expanduser(hermes_home)).resolve()
    dotenv = _load_dotenv(home)
    base = (base_url or dotenv.get("FREESAAS_BASE_URL") or dotenv.get("FREESAAS_URL") or "").rstrip("/")
    tok = token or dotenv.get("FREESAAS_EMPLOYEE_TOKEN") or dotenv.get("FREESAAS_TOKEN") or ""
    if not base or not tok:
        return {"ok": True, "skipped": True, "reason": "no_base_or_token"}
    if not usage:
        return {"ok": True, "skipped": True, "reason": "empty_usage"}

    url = f"{base}/ai-employees/api/tasks/{int(task_id)}/usage"
    body = json.dumps(usage, ensure_ascii=False).encode("utf-8")
    req = urllib.request.Request(
        url,
        data=body,
        headers={
            "Authorization": f"Bearer {tok}",
            "Content-Type": "application/json",
            "Accept": "application/json",
            "User-Agent": "freesaas-agent-host-usage/1",
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return {"ok": True, "status": int(resp.status), "body": resp.read()[:500]}
    except urllib.error.HTTPError as e:
        err_body = e.read()[:300] if hasattr(e, "read") else b""
        return {"ok": False, "status": int(e.code), "error": err_body.decode("utf-8", "replace")}
    except Exception as e:  # noqa: BLE001
        return {"ok": False, "error": str(e)[:200]}
