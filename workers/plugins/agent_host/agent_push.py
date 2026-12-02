"""Push API of the agent_host plugin: FreeSaaS hands a task to the local Hermes Agent.

FreeSaaS calls https://<host>:<gateway port>/v1/agent/<path>; the gateway does TLS, signature,
scopes and bans, then forwards here (127.0.0.1). Nothing in this module polls FreeSaaS or Hermes:
it acts only when a task arrives.

  GET  /status         what this host can do right now
  POST /tasks          {v, employee:{id,uid,name}, task:{id,title,source,priority,lease_id,
                        lease_expires_at}, prompt}  ->  {ok, accepted, reason?}
  POST /tasks/cancel   {employee_uid, task_id}

Two transports to Hermes, chosen per config (`push.transport`):

  webhook  POST the prompt to Hermes' own local webhook platform (127.0.0.1:8644). Hermes answers
           202 at once and runs the turn inside its gateway, so the session/context lives there.
  cli      spawn `hermes --oneshot <prompt>` (HERMES_HOME of the employee) and watch the process.

The runtime normally finishes via MCP `ai_employees__tasks__complete`. Independently, the CLI
transport posts `tasks.usage_report` after every oneshot exit (ok / 429 / timeout) using the
employee token from HERMES_HOME/.env — same credentials as knowledge_pack_sync.
"""
from __future__ import annotations

import hashlib
import hmac
import json
import os
import re
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple

API_VERSION = 1
MAX_PROMPT_BYTES = 64 * 1024
KEEP_TASKS = 200
WEBHOOK_TIMEOUT = 7.0  # FreeSaaS waits 10 s for our answer

_SECRET_RE = re.compile(r"(fsae_[0-9a-fA-F]+|sk-[A-Za-z0-9_\-]{8,}|Bearer\s+\S+)")
_UID_RE = re.compile(r"^[A-Za-z0-9_\-]{1,64}$")
_ROUTE_RE = re.compile(r"^[A-Za-z0-9_\-]{1,64}$")


def redact(text: str) -> str:
    return _SECRET_RE.sub("***", text or "")


# --- pure helpers (unit-tested) ---------------------------------------------------

def webhook_signature(secret: str, timestamp: str, body: bytes) -> str:
    """Hermes webhook `generic` signature (V2): hex HMAC-SHA256 of '<timestamp>.<body>'."""
    return hmac.new(secret.encode("utf-8"), timestamp.encode("utf-8") + b"." + body, hashlib.sha256).hexdigest()


def resolve_secret(entry: Dict[str, Any]) -> str:
    """Secret from env var / file; a literal `secret` works but is discouraged (local.json is not for git)."""
    env = str(entry.get("secret_env") or "").strip()
    if env and os.environ.get(env):
        return str(os.environ[env]).strip()
    file_ = str(entry.get("secret_file") or "").strip()
    if file_:
        try:
            return Path(os.path.expanduser(file_)).read_text(encoding="utf-8").strip()
        except OSError:
            return ""
    return str(entry.get("secret") or "").strip()


def resolve_employee(employees: Dict[str, Any], uid: str) -> Optional[Dict[str, Any]]:
    """Per-employee mapping with a `*` fallback. Unknown employee (no `*`) -> None."""
    entry = employees.get(uid)
    if not isinstance(entry, dict):
        entry = employees.get("*")
    return entry if isinstance(entry, dict) else None


def validate_task(body: Any) -> Tuple[Optional[Dict[str, Any]], str]:
    """Shape check of POST /tasks. Returns (normalized, '') or (None, reason)."""
    if not isinstance(body, dict) or int(body.get("v") or 0) != API_VERSION:
        return None, "bad_version"
    emp = body.get("employee")
    task = body.get("task")
    if not isinstance(emp, dict) or not isinstance(task, dict):
        return None, "bad_request"
    uid = str(emp.get("uid") or "")
    if not _UID_RE.match(uid):
        return None, "bad_employee"
    try:
        task_id = int(task.get("id") or 0)
    except (TypeError, ValueError):
        task_id = 0
    lease_id = str(task.get("lease_id") or "")
    if task_id < 1 or not re.match(r"^[A-Za-z0-9]{8,64}$", lease_id):
        return None, "bad_task"
    prompt = body.get("prompt")
    if not isinstance(prompt, str) or not prompt.strip():
        return None, "prompt_required"
    if len(prompt.encode("utf-8")) > MAX_PROMPT_BYTES:
        return None, "prompt_too_large"
    inference = body.get("inference") if isinstance(body.get("inference"), dict) else {}
    qa = body.get("qa") if isinstance(body.get("qa"), dict) else {}
    return {
        "uid": uid,
        "employee_id": int(emp.get("id") or 0),
        "name": str(emp.get("name") or "")[:120],
        "task_id": task_id,
        "title": str(task.get("title") or "")[:200],
        "source": str(task.get("source") or "")[:32],
        "lease_id": lease_id,
        "lease_expires_at": int(task.get("lease_expires_at") or 0),
        "attempts": max(0, int(task.get("attempts") or 0)),
        "prompt": prompt,
        "inference": inference,
        "qa": qa,
    }, ""


def task_key(uid: str, task_id: int) -> str:
    return f"{uid}:{task_id}"


# --- state (what was accepted; survives a restart) --------------------------------

class StateStore:
    """Tiny JSON file: last accepted tasks, for idempotency and the status view."""

    def __init__(self, path: Path):
        self.path = path
        self._lock = threading.Lock()
        self._tasks: Dict[str, Dict[str, Any]] = {}
        self._load()

    def _load(self) -> None:
        try:
            data = json.loads(self.path.read_text(encoding="utf-8"))
            tasks = data.get("tasks") if isinstance(data, dict) else {}
            self._tasks = tasks if isinstance(tasks, dict) else {}
        except (OSError, json.JSONDecodeError):
            self._tasks = {}
        # A process that was running when we stopped is gone: FreeSaaS' lease sweep requeues it.
        for rec in self._tasks.values():
            if rec.get("state") == "running":
                rec["state"] = "lost"
                rec["finished_at"] = int(time.time())

    def _save(self) -> None:
        if len(self._tasks) > KEEP_TASKS:
            keep = sorted(self._tasks.items(), key=lambda kv: kv[1].get("accepted_at", 0))[-KEEP_TASKS:]
            self._tasks = dict(keep)
        try:
            self.path.parent.mkdir(parents=True, exist_ok=True)
            tmp = self.path.with_suffix(".tmp")
            tmp.write_text(json.dumps({"tasks": self._tasks}, ensure_ascii=False), encoding="utf-8")
            os.replace(tmp, self.path)
        except OSError:
            pass

    def get(self, key: str) -> Optional[Dict[str, Any]]:
        with self._lock:
            rec = self._tasks.get(key)
            return dict(rec) if rec else None

    def put(self, key: str, rec: Dict[str, Any]) -> None:
        with self._lock:
            self._tasks[key] = rec
            self._save()

    def update(self, key: str, **fields: Any) -> None:
        with self._lock:
            rec = self._tasks.get(key)
            if rec is not None:
                rec.update(fields)
                self._save()

    def counts(self) -> Dict[str, int]:
        with self._lock:
            out: Dict[str, int] = {}
            for rec in self._tasks.values():
                s = str(rec.get("state") or "")
                out[s] = out.get(s, 0) + 1
            return out

    def last(self) -> Optional[Dict[str, Any]]:
        with self._lock:
            if not self._tasks:
                return None
            rec = max(self._tasks.values(), key=lambda r: r.get("accepted_at", 0))
            return {k: rec.get(k) for k in ("uid", "task_id", "state", "accepted_at", "finished_at", "transport", "error")}


# --- transports -------------------------------------------------------------------

HttpPost = Callable[[str, bytes, Dict[str, str], float], Tuple[int, str]]


def _http_post(url: str, body: bytes, headers: Dict[str, str], timeout: float) -> Tuple[int, str]:
    req = urllib.request.Request(url, data=body, headers=headers, method="POST")
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 (127.0.0.1 only, see _local_url)
            return int(resp.status), resp.read(2048).decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return int(e.code), e.read(2048).decode("utf-8", "replace")
    except (urllib.error.URLError, OSError) as e:
        return 0, str(e)


def _local_url(base: str) -> str:
    """Hermes' webhook endpoint must be on this machine: the prompt carries business data."""
    base = base.rstrip("/")
    m = re.match(r"^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$", base)
    if not m:
        raise ValueError("webhook_url must be http://127.0.0.1:<port>")
    return base


class WebhookTransport:
    name = "webhook"

    def __init__(self, base_url: str, post: HttpPost = _http_post, now: Callable[[], float] = time.time):
        self.base = _local_url(base_url)
        self.post = post
        self.now = now

    def deliver(self, task: Dict[str, Any], entry: Dict[str, Any]) -> Tuple[bool, str]:
        route = str(entry.get("route") or "").strip()
        if not _ROUTE_RE.match(route):
            return False, "route_missing"
        secret = resolve_secret(entry)
        if not secret:
            return False, "secret_missing"
        body = json.dumps(
            {
                "prompt": task["prompt"],
                "employee": {"id": task["employee_id"], "uid": task["uid"], "name": task["name"]},
                "task": {
                    "id": task["task_id"],
                    "title": task["title"],
                    "source": task["source"],
                    "lease_id": task["lease_id"],
                },
            },
            ensure_ascii=False,
        ).encode("utf-8")
        ts = str(int(self.now()))
        headers = {
            "Content-Type": "application/json",
            "X-Webhook-Timestamp": ts,
            "X-Webhook-Signature-V2": webhook_signature(secret, ts, body),
            "X-Request-ID": f"freesaas-{task['uid']}-{task['task_id']}-{task['lease_id'][:8]}",
        }
        code, text = self.post(f"{self.base}/webhooks/{route}", body, headers, WEBHOOK_TIMEOUT)
        if 200 <= code < 300:
            return True, ""
        if code == 0:
            return False, "hermes_unreachable"
        if code == 404:
            return False, "route_unknown"  # unknown route OR bad signature: Hermes does not tell which
        return False, f"hermes_http_{code}"


class CliTransport:
    """`hermes --oneshot <prompt>` + `--usage-file`. Watched process; usage posted on any exit."""

    name = "cli"

    def __init__(
        self,
        hermes_bin: str,
        args_template: List[str],
        default_home: str,
        timeout_sec: int,
        popen: Callable[..., Any] = subprocess.Popen,
    ):
        self.bin = hermes_bin
        self.args = args_template or ["--oneshot", "{prompt}"]
        self.default_home = default_home
        self.timeout = max(60, int(timeout_sec))
        self.popen = popen
        self._procs: Dict[str, Any] = {}
        self._meta: Dict[str, Dict[str, Any]] = {}
        self._lock = threading.Lock()

    def running(self) -> int:
        with self._lock:
            return sum(1 for p in self._procs.values() if p.poll() is None)

    def start(self, key: str, task: Dict[str, Any], entry: Dict[str, Any], on_exit: Callable[[str, int, str], None]) -> Tuple[bool, str]:
        if not Path(self.bin).exists():
            return False, "hermes_missing"
        base_home = os.path.expanduser(str(entry.get("hermes_home") or self.default_home))
        inference = task.get("inference") if isinstance(task.get("inference"), dict) else {}
        qa = task.get("qa") if isinstance(task.get("qa"), dict) else {}
        ephemeral = bool(qa.get("ephemeral_home")) or str(task.get("source") or "") == "qa_sandbox"
        home = base_home
        ephemeral_dir = ""
        model = str(inference.get("model") or "").strip()
        provider = str(inference.get("provider") or "").strip()
        reasoning = str(inference.get("reasoning_effort") or "").strip()
        api_base = str(inference.get("api_base") or "").strip()
        max_tools = inference.get("max_tool_iterations")
        allow_fb = inference.get("allow_fallback")
        forbid_fb = allow_fb is False or str(allow_fb).lower() in ("0", "false", "no")
        # QA with an explicit model and fallback forbidden: never start without overrides
        # (empty inference used to silently run the employee default / kimi).
        if ephemeral and forbid_fb and not model and not provider:
            return False, "inference_required_no_fallback"
        if ephemeral:
            try:
                from qa_ephemeral_home import prepare_ephemeral_home, verify_inference_config  # type: ignore

                home, ephemeral_dir = prepare_ephemeral_home(base_home, inference)
                if model or provider:
                    ok_cfg, cfg_why = verify_inference_config(home, model=model, provider=provider)
                    if not ok_cfg:
                        try:
                            from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                            cleanup_ephemeral_home(ephemeral_dir)
                        except Exception:  # noqa: BLE001
                            pass
                        return False, "ephemeral_config_mismatch:" + cfg_why[:60]
            except Exception as e:  # noqa: BLE001
                return False, "ephemeral_home_failed:" + redact(str(e))[:80]
        env = os.environ.copy()
        env["HERMES_HOME"] = home
        # Hermes reads HERMES_INFERENCE_MODEL for -z/--oneshot; keep legacy aliases as belt.
        if provider:
            env["HERMES_PROVIDER"] = provider
        if model:
            env["HERMES_MODEL"] = model
            env["HERMES_INFERENCE_MODEL"] = model
        usage_path = ""
        try:
            fd, usage_path = tempfile.mkstemp(prefix=f"hermes-usage-{task.get('task_id', 0)}-", suffix=".json")
            os.close(fd)
        except OSError:
            usage_path = ""
        argv = [self.bin]
        if usage_path:
            argv.extend(["--usage-file", usage_path])
        # Per-run model/provider/reasoning (does not rewrite prod config.yaml).
        # Ephemeral QA also rewrites config.yaml model.* — CLI is belt-and-suspenders.
        # Do NOT pass --max-turns: Hermes has no such top-level flag; unknown option makes
        # the numeric value the <command> ("'8' is not a hermes command"). Cap via
        # config.yaml agent.max_turns (+ tool_loop_guardrails) only.
        if model:
            argv.extend(["--model", model])
        if provider:
            argv.extend(["--provider", provider])
        if reasoning:
            argv.extend(["--reasoning", reasoning])
        if api_base and provider == "custom":
            # Hermes top-level custom endpoint flag (when supported).
            argv.extend(["--base-url", api_base])
        if forbid_fb and (model or provider) and ("--model" not in argv and "--provider" not in argv):
            if ephemeral_dir:
                try:
                    from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                    cleanup_ephemeral_home(ephemeral_dir)
                except Exception:  # noqa: BLE001
                    pass
            return False, "cli_override_missing"
        argv.extend([a.replace("{prompt}", task["prompt"]) for a in self.args])
        bits = [f"home={home}", f"ephemeral={bool(ephemeral_dir)}", f"allow_fallback={allow_fb}"]
        for flag, val in (("--model", model), ("--provider", provider), ("--reasoning", reasoning)):
            if val:
                bits.append(f"{flag}={val}")
        if isinstance(max_tools, int) and max_tools > 0:
            bits.append(f"config.max_turns={int(max_tools)}")
        print(f"hermes_launch task={task.get('task_id')} " + " ".join(bits), flush=True)
        try:
            proc = self.popen(argv, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL, text=True)
        except OSError as e:
            if usage_path:
                try:
                    os.unlink(usage_path)
                except OSError:
                    pass
            if ephemeral_dir:
                try:
                    from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                    cleanup_ephemeral_home(ephemeral_dir)
                except Exception:  # noqa: BLE001
                    pass
            return False, "spawn_failed:" + redact(str(e))[:80]
        with self._lock:
            self._procs[key] = proc
            self._meta[key] = {
                "task_id": int(task.get("task_id") or 0),
                "hermes_home": base_home,  # usage_report credentials from prod home .env
                "usage_path": usage_path,
                "attempt": int(task.get("attempts") or 0) or 1,
                "ephemeral_dir": ephemeral_dir,
                "requested_provider": provider,
                "requested_model": model,
                "allow_fallback": allow_fb,
            }
        threading.Thread(target=self._watch, args=(key, proc, on_exit), name=f"agent-run-{key}", daemon=True).start()
        return True, ""

    def _watch(self, key: str, proc: Any, on_exit: Callable[[str, int, str], None]) -> None:
        try:
            out, _ = proc.communicate(timeout=self.timeout)
            code = int(proc.returncode or 0)
        except subprocess.TimeoutExpired:
            proc.kill()
            out, _ = proc.communicate()
            code = 124
        with self._lock:
            self._procs.pop(key, None)
            meta = self._meta.pop(key, {}) or {}
        try:
            self._report_usage(meta, code, str(out or ""))
        except Exception:  # noqa: BLE001 — never hide process exit from store
            pass
        on_exit(key, code, redact(str(out or ""))[-400:])

    def _report_usage(self, meta: Dict[str, Any], code: int, out: str) -> None:
        from usage_report import (  # type: ignore
            enforce_model_match,
            outcome_from_exit,
            parse_usage_file,
            post_usage_report,
            usage_from_hermes_home,
        )

        usage_path = str(meta.get("usage_path") or "")
        task_id = int(meta.get("task_id") or 0)
        home = str(meta.get("hermes_home") or self.default_home)
        eph = str(meta.get("ephemeral_dir") or "")
        eph_home = str(Path(eph) / "home") if eph else ""
        usage: Dict[str, Any] = {}
        if usage_path:
            usage = parse_usage_file(Path(usage_path))
            try:
                os.unlink(usage_path)
            except OSError:
                pass
        # Ephemeral QA: usage-file may be empty; fall back to the temp state.db before delete.
        if (not usage.get("api_calls") and not usage.get("input_tokens")) and eph_home:
            try:
                usage = {**usage_from_hermes_home(eph_home), **{k: v for k, v in usage.items() if v}}
            except Exception:  # noqa: BLE001
                pass
        outcome, err_class, err_sum = outcome_from_exit(code, out)
        usage["outcome"] = outcome
        # Marks this report as post-process (CLI watcher). Mid-flight MCP usage_report omits it
        # so FreeSaaS does not abandon a still-working lease.
        usage["process_finished"] = True
        usage["exit_code"] = int(code)
        # Crash / fence / no-inference exits often omit cost: send explicit 0 so QA settle
        # refunds the reserve instead of treating missing cost as "charge the reserve".
        if "cost_usd" not in usage:
            usage["cost_usd"] = 0.0
            if not usage.get("cost_status"):
                usage["cost_status"] = "none"
            if not usage.get("cost_source"):
                usage["cost_source"] = "process_exit"
        if err_class:
            usage["error_class"] = err_class
        if err_sum:
            usage["error_summary"] = err_sum[:255]
        # Salvage oneshot stdout for FreeSaaS when Hermes exits without tasks.complete
        # (including exit=0 / outcome=completed).
        out_s = str(out or "")
        if out_s.strip():
            usage["stdout_tail"] = out_s[-4000:]
        if int(meta.get("attempt") or 0) > 0:
            usage["attempt"] = int(meta["attempt"])
        if meta.get("requested_provider") and not usage.get("requested_provider"):
            usage["requested_provider"] = str(meta["requested_provider"])[:64]
        if meta.get("requested_model") and not usage.get("requested_model"):
            usage["requested_model"] = str(meta["requested_model"])[:128]
        if "allow_fallback" in meta and "allow_fallback" not in usage:
            usage["allow_fallback"] = meta.get("allow_fallback")
        # Never copy requested → actual: empty actual must stay empty (fail-fast / telemetry).
        usage = enforce_model_match(usage, exit_code=code)
        if not usage.get("idempotency_key"):
            # Distinct key per process even when Hermes wrote no session_id (failed early).
            usage["idempotency_key"] = f"cli:{task_id}:{int(time.time())}:{code}"[:191]
        result = post_usage_report(home, task_id, usage)
        if not result.get("ok") or result.get("skipped"):
            # Visible in agent_host.log — silent CSRF/skips were the telemetry outage root cause.
            try:
                print(
                    f"usage_report task={task_id} ok={result.get('ok')} skipped={result.get('skipped')} "
                    f"status={result.get('status')} reason={result.get('reason') or result.get('error')}",
                    flush=True,
                )
            except Exception:  # noqa: BLE001
                pass
        if eph:
            try:
                from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                cleanup_ephemeral_home(eph)
            except Exception:  # noqa: BLE001
                pass

    def cancel(self, key: str) -> bool:
        with self._lock:
            proc = self._procs.get(key)
        if proc is None or proc.poll() is not None:
            return False
        proc.terminate()
        return True


# --- API --------------------------------------------------------------------------

class AgentApi:
    def __init__(
        self,
        cfg: Dict[str, Any],
        store: StateStore,
        *,
        version: str,
        hermes_ok: Callable[[], bool] = lambda: True,
        transport_override: Any = None,
        log: Callable[..., None] = print,
    ):
        push = cfg.get("push") if isinstance(cfg.get("push"), dict) else {}
        self.enabled = bool(push.get("enabled", False))
        self.kind = str(push.get("transport") or "webhook")
        self.employees: Dict[str, Any] = push.get("employees") if isinstance(push.get("employees"), dict) else {}
        self.max_parallel = max(1, int(push.get("max_parallel") or 2))
        self.default_hermes_home = str(cfg.get("hermes_home") or "~/.hermes")
        self.store = store
        self.version = version
        self.hermes_ok = hermes_ok
        self.log = log
        self.last_contact = 0.0
        self.transport: Any = transport_override
        if self.transport is None and self.enabled:
            if self.kind == "cli":
                bin_ = os.path.expanduser(str(cfg.get("hermes_bin") or "~/.local/bin/hermes"))
                self.transport = CliTransport(
                    bin_,
                    [str(a) for a in (push.get("cli_args") or [])],
                    self.default_hermes_home,
                    int(push.get("cli_timeout_sec") or 3600),
                )
            else:
                self.transport = WebhookTransport(str(push.get("webhook_url") or "http://127.0.0.1:8644"))

    def _inflight(self) -> int:
        return self.transport.running() if isinstance(self.transport, CliTransport) else 0

    def _default_home(self) -> str:
        return self.default_hermes_home

    def status(self) -> Dict[str, Any]:
        inflight = self._inflight()
        return {
            "ok": True,
            "api": API_VERSION,
            "version": self.version,
            "enabled": self.enabled,
            "transport": self.kind,
            "hermes_ok": bool(self.hermes_ok()),
            "accepting": self.enabled and inflight < self.max_parallel,
            "free_slots": max(0, self.max_parallel - inflight) if self.enabled else 0,
            "at": int(time.time()),
            "inflight": inflight,
            "max_parallel": self.max_parallel,
            "employees": sorted(k for k in self.employees if k != "*"),
            "any_employee": "*" in self.employees,
            "counts": self.store.counts(),
            "last": self.store.last(),
            "time": int(time.time()),
        }

    def _on_exit(self, key: str, code: int, tail: str) -> None:
        self.store.update(key, state="done" if code == 0 else "failed", finished_at=int(time.time()), error="" if code == 0 else f"exit {code}: {tail}")
        self.log(f"agent run {key} exit={code}")

    def accept(self, body: Any) -> Dict[str, Any]:
        """Core of POST /tasks (pure enough to test). Domain outcomes are 200 + accepted flag."""
        task, why = validate_task(body)
        if task is None:
            return {"ok": False, "accepted": False, "reason": why}
        if not self.enabled or self.transport is None:
            return {"ok": True, "accepted": False, "reason": "disabled"}
        entry = resolve_employee(self.employees, task["uid"])
        if entry is None:
            return {"ok": True, "accepted": False, "reason": "employee_unknown"}
        key = task_key(task["uid"], task["task_id"])
        prev = self.store.get(key)
        if prev and prev.get("lease_id") == task["lease_id"] and prev.get("state") in ("running", "delivered"):
            return {"ok": True, "accepted": False, "reason": "duplicate"}
        if self._inflight() >= self.max_parallel:
            return {"ok": True, "accepted": False, "reason": "busy"}
        # Adapter sync of managed Knowledge Pack (not the LLM): best-effort before the turn.
        try:
            from knowledge_pack_sync import sync_knowledge_pack  # type: ignore

            home = os.path.expanduser(str(entry.get("hermes_home") or self.default_hermes_home))
            sync_res = sync_knowledge_pack(home)
            if not sync_res.get("ok"):
                self.log(f"knowledge pack sync warn {task['uid']}: {sync_res.get('error')}")
            elif sync_res.get("updated"):
                self.log(f"knowledge pack updated {task['uid']} v={sync_res.get('version_int')}")
        except Exception as e:  # noqa: BLE001 — never block task delivery on sync
            self.log(f"knowledge pack sync skipped: {redact(str(e))[:120]}")
        rec = {
            "uid": task["uid"],
            "task_id": task["task_id"],
            "lease_id": task["lease_id"],
            "transport": self.kind,
            "accepted_at": int(time.time()),
            "finished_at": 0,
            "error": "",
        }
        if isinstance(self.transport, CliTransport):
            rec["state"] = "running"
            self.store.put(key, rec)  # before start: a process that exits at once updates this record
            ok, reason = self.transport.start(key, task, entry, self._on_exit)
        else:
            rec["state"] = "delivered"  # Hermes owns the turn from here; there is no process to watch
            ok, reason = self.transport.deliver(task, entry)
            if ok:
                self.store.put(key, rec)
        if not ok:
            self.store.update(key, state="rejected", error=reason, finished_at=int(time.time()))
            self.log(f"agent push refused {key}: {reason}")
            return {"ok": True, "accepted": False, "reason": reason}
        self.log(f"agent task accepted {key} via {self.kind}")
        return {"ok": True, "accepted": True}

    def handle(self, req: Any) -> Tuple[int, Dict[str, Any]]:
        """req: workers.core.gateway.local_api.LocalRequest."""
        self.last_contact = time.time()
        if req.method == "GET" and req.path == "/status":
            return 200, self.status()
        if req.method == "POST" and req.path == "/tasks":
            return 200, self.accept(req.json())
        if req.method == "POST" and req.path == "/tasks/cancel":
            body = req.json()
            uid = str(body.get("employee_uid") or "") if isinstance(body, dict) else ""
            try:
                tid = int(body.get("task_id") or 0) if isinstance(body, dict) else 0
            except (TypeError, ValueError):
                tid = 0
            key = task_key(uid, tid)
            done = isinstance(self.transport, CliTransport) and self.transport.cancel(key)
            return 200, {"ok": True, "cancelled": bool(done)}
        return 404, {"ok": False, "error": "not_found"}
