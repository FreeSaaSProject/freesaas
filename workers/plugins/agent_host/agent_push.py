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
    """`hermes --oneshot <prompt>` + `--usage-file`. Watched process; usage posted on any exit.

    Parallel oneshots that share one ``hermes-agent`` checkout (common when Anna→Ivan
    symlink + ephemeral QA HOMEs) must not race Hermes' ``hermes-update.lock``. We queue
    per install root and skip lazy source-update completion on ephemeral launches.
    """

    name = "cli"

    def __init__(
        self,
        hermes_bin: str,
        args_template: List[str],
        default_home: str,
        timeout_sec: int,
        popen: Callable[..., Any] = subprocess.Popen,
        *,
        max_per_install: int = 1,
        queue_wait_sec: int = 3600,
        infra_retries: int = 2,
        stall_sec: int = 300,
    ):
        from hermes_install import InstallSlotGate  # type: ignore

        self.bin = hermes_bin
        self.args = args_template or ["--oneshot", "{prompt}"]
        self.default_home = default_home
        self.timeout = max(60, int(timeout_sec))
        # Kill hung oneshots that stay alive with no usage/CPU progress (gateway orphan,
        # stalled provider stream). Hard timeout still applies separately.
        # Floor 15s in production configs; tests may pass lower values.
        self.stall_sec = max(1, int(stall_sec))
        self.popen = popen
        self.queue_wait_sec = max(0, int(queue_wait_sec))
        self.infra_retries = max(0, int(infra_retries))
        self.gate = InstallSlotGate(max_per_install=max_per_install)
        self._procs: Dict[str, Any] = {}
        self._meta: Dict[str, Dict[str, Any]] = {}
        self._queued: Dict[str, Dict[str, Any]] = {}
        self._lock = threading.Lock()
        self._dispatch = threading.Condition(self._lock)
        self._dispatcher_started = False

    def running(self) -> int:
        with self._lock:
            live = sum(1 for p in self._procs.values() if p.poll() is None)
            return live + len(self._queued)

    def inflight_processes(self) -> int:
        with self._lock:
            return sum(1 for p in self._procs.values() if p.poll() is None)

    def start(self, key: str, task: Dict[str, Any], entry: Dict[str, Any], on_exit: Callable[[str, int, str], None]) -> Tuple[bool, str]:
        if not Path(self.bin).exists():
            return False, "hermes_missing"
        from hermes_install import resolve_install_root  # type: ignore

        base_home = os.path.expanduser(str(entry.get("hermes_home") or self.default_home))
        install_root = resolve_install_root(base_home)
        with self._lock:
            if key in self._procs or key in self._queued:
                return False, "duplicate"
            self._queued[key] = {
                "task": task,
                "entry": entry,
                "on_exit": on_exit,
                "base_home": base_home,
                "install_root": install_root,
                "queued_at": time.time(),
            }
            if not self._dispatcher_started:
                self._dispatcher_started = True
                threading.Thread(target=self._dispatch_loop, name="agent-cli-dispatch", daemon=True).start()
            self._dispatch.notify_all()
        print(
            f"hermes_queue task={task.get('task_id')} install={install_root} "
            f"queued={len(self._queued)} active={self.gate.active(install_root)}",
            flush=True,
        )
        return True, ""

    def _dispatch_loop(self) -> None:
        while True:
            job: Optional[Dict[str, Any]] = None
            key = ""
            with self._dispatch:
                while True:
                    for k, item in list(self._queued.items()):
                        install = str(item.get("install_root") or "")
                        if self.gate.active(install) < self.gate.max_per_install:
                            key = k
                            job = self._queued.pop(k)
                            break
                    if job is not None:
                        break
                    self._dispatch.wait(timeout=1.0)
            if job is None:
                continue
            install = str(job.get("install_root") or "")
            ok_slot, waited = self.gate.acquire(install, timeout_sec=float(self.queue_wait_sec) or 0.1)
            if not ok_slot:
                on_exit = job["on_exit"]
                try:
                    on_exit(key, 1, "queue_timeout: install slot not free")
                except Exception:  # noqa: BLE001
                    pass
                continue
            queued_at = float(job.get("queued_at") or time.time())
            job["queue_wait_sec"] = round(max(waited, time.time() - queued_at), 3)
            try:
                self._run_job(key, job)
            except Exception as e:  # noqa: BLE001
                self.gate.release(install)
                try:
                    job["on_exit"](key, 1, "dispatch_error:" + redact(str(e))[:120])
                except Exception:  # noqa: BLE001
                    pass

    def _run_job(self, key: str, job: Dict[str, Any]) -> None:
        from hermes_install import reclaim_dead_update_locks  # type: ignore

        task = job["task"]
        entry = job["entry"]
        on_exit = job["on_exit"]
        base_home = str(job["base_home"])
        install_root = str(job["install_root"])
        cleared = reclaim_dead_update_locks(install_root)
        if cleared:
            print(f"hermes_lock_reclaim task={task.get('task_id')} cleared={cleared}", flush=True)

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
        if ephemeral and forbid_fb and not model and not provider:
            self.gate.release(install_root)
            on_exit(key, 1, "inference_required_no_fallback")
            return
        if ephemeral:
            try:
                from qa_ephemeral_home import prepare_ephemeral_home, verify_inference_config  # type: ignore

                runtime_token = str(qa.get("runtime_token") or "").strip()
                if str(task.get("source") or "") == "qa_sandbox" and not runtime_token:
                    self.gate.release(install_root)
                    on_exit(key, 1, "qa_scoped_token_required")
                    return
                home, ephemeral_dir = prepare_ephemeral_home(
                    base_home, inference, runtime_token=runtime_token
                )
                if model or provider:
                    ok_cfg, cfg_why = verify_inference_config(home, model=model, provider=provider)
                    if not ok_cfg:
                        try:
                            from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                            cleanup_ephemeral_home(ephemeral_dir)
                        except Exception:  # noqa: BLE001
                            pass
                        self.gate.release(install_root)
                        on_exit(key, 1, "ephemeral_config_mismatch:" + cfg_why[:60])
                        return
            except Exception as e:  # noqa: BLE001
                self.gate.release(install_root)
                on_exit(key, 1, "ephemeral_home_failed:" + redact(str(e))[:80])
                return

        meta_base = {
            "task_id": int(task.get("task_id") or 0),
            "employee_id": int(task.get("employee_id") or 0),
            "qa_session_id": int((qa or {}).get("session_id") or 0),
            "hermes_home": base_home,
            "install_root": install_root,
            "attempt": int(task.get("attempts") or 0) or 1,
            "ephemeral_dir": ephemeral_dir,
            "requested_provider": provider,
            "requested_model": model,
            "allow_fallback": allow_fb,
            "queue_wait_sec": float(job.get("queue_wait_sec") or 0),
            "queued_at": float(job.get("queued_at") or 0),
            "launch_at": time.time(),
            "infra_attempt": 0,
        }
        self._spawn_attempt(
            key,
            task=task,
            home=home,
            ephemeral=ephemeral,
            ephemeral_dir=ephemeral_dir,
            model=model,
            provider=provider,
            reasoning=reasoning,
            api_base=api_base,
            max_tools=max_tools,
            allow_fb=allow_fb,
            forbid_fb=forbid_fb,
            install_root=install_root,
            meta=meta_base,
            on_exit=on_exit,
        )

    def _spawn_attempt(
        self,
        key: str,
        *,
        task: Dict[str, Any],
        home: str,
        ephemeral: bool,
        ephemeral_dir: str,
        model: str,
        provider: str,
        reasoning: str,
        api_base: str,
        max_tools: Any,
        allow_fb: Any,
        forbid_fb: bool,
        install_root: str,
        meta: Dict[str, Any],
        on_exit: Callable[[str, int, str], None],
    ) -> None:
        env = os.environ.copy()
        env["HERMES_HOME"] = home
        # Ephemeral HOMEs are "borrowed" data roots: Hermes would otherwise sync deps under
        # the shared checkout lock on every launch. Prod employee HOME already has a current venv.
        if ephemeral:
            env["HERMES_DISABLE_LAZY_INSTALLS"] = "1"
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
        if model:
            argv.extend(["--model", model])
        if provider:
            argv.extend(["--provider", provider])
        if reasoning:
            argv.extend(["--reasoning", reasoning])
        if api_base and provider == "custom":
            argv.extend(["--base-url", api_base])
        if forbid_fb and (model or provider) and ("--model" not in argv and "--provider" not in argv):
            if ephemeral_dir:
                try:
                    from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                    cleanup_ephemeral_home(ephemeral_dir)
                except Exception:  # noqa: BLE001
                    pass
            self.gate.release(install_root)
            on_exit(key, 1, "cli_override_missing")
            return
        argv.extend([a.replace("{prompt}", task["prompt"]) for a in self.args])
        bits = [
            f"home={home}",
            f"ephemeral={bool(ephemeral_dir)}",
            f"allow_fallback={allow_fb}",
            f"queue_wait_s={meta.get('queue_wait_sec')}",
            f"infra_attempt={meta.get('infra_attempt')}",
            f"disable_lazy={env.get('HERMES_DISABLE_LAZY_INSTALLS')}",
        ]
        for flag, val in (("--model", model), ("--provider", provider), ("--reasoning", reasoning)):
            if val:
                bits.append(f"{flag}={val}")
        if isinstance(max_tools, int) and max_tools > 0:
            bits.append(f"config.max_turns={int(max_tools)}")
        print(f"hermes_launch task={task.get('task_id')} " + " ".join(bits), flush=True)
        try:
            proc = self.popen(
                argv,
                env=env,
                stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT,
                stdin=subprocess.DEVNULL,
                text=True,
            )
        except OSError as e:
            if usage_path:
                try:
                    os.unlink(usage_path)
                except OSError:
                    pass
            if ephemeral_dir and int(meta.get("infra_attempt") or 0) >= self.infra_retries:
                try:
                    from qa_ephemeral_home import cleanup_ephemeral_home  # type: ignore

                    cleanup_ephemeral_home(ephemeral_dir)
                except Exception:  # noqa: BLE001
                    pass
            self.gate.release(install_root)
            on_exit(key, 1, "spawn_failed:" + redact(str(e))[:80])
            return
        meta = {
            **meta,
            "usage_path": usage_path,
            "ephemeral_dir": ephemeral_dir,
            "home_run": home,
            "ephemeral": ephemeral,
            "model": model,
            "provider": provider,
            "reasoning": reasoning,
            "api_base": api_base,
            "max_tools": max_tools,
            "allow_fb": allow_fb,
            "forbid_fb": forbid_fb,
            "task": task,
            "first_llm_at": 0.0,
        }
        with self._lock:
            self._procs[key] = proc
            self._meta[key] = meta
        threading.Thread(
            target=self._watch,
            args=(key, proc, on_exit, install_root),
            name=f"agent-run-{key}",
            daemon=True,
        ).start()

    @staticmethod
    def _usage_progress_sig(usage_path: str) -> Tuple[int, int]:
        """(size, mtime_ns) of Hermes --usage-file; (0, 0) when missing/empty."""
        if not usage_path:
            return (0, 0)
        try:
            st = os.stat(usage_path)
            if st.st_size <= 0:
                return (0, 0)
            mtime_ns = int(getattr(st, "st_mtime_ns", int(st.st_mtime * 1e9)))
            return (int(st.st_size), mtime_ns)
        except OSError:
            return (0, 0)

    @staticmethod
    def _home_progress_sig(home: str) -> int:
        """Newest mtime_ns among the Hermes HOME activity files (0 when none exist)."""
        if not home:
            return 0
        base = Path(os.path.expanduser(home))
        newest = 0
        for rel in ("logs/agent.log", "state.db", "state.db-wal"):
            try:
                st = os.stat(base / rel)
            except OSError:
                continue
            newest = max(newest, int(getattr(st, "st_mtime_ns", int(st.st_mtime * 1e9))))
        return newest

    @staticmethod
    def _proc_tree_busy(pid: int) -> bool:
        """True when the oneshot or a child used CPU recently (best-effort)."""
        try:
            import psutil  # type: ignore
        except Exception:  # noqa: BLE001
            return False
        try:
            root = psutil.Process(pid)
            procs = [root] + root.children(recursive=True)
            # Prime counters, then sample.
            for p in procs:
                try:
                    p.cpu_percent(interval=None)
                except (psutil.Error, OSError):
                    pass
            time.sleep(0.4)
            total = 0.0
            for p in procs:
                try:
                    total += float(p.cpu_percent(interval=None) or 0.0)
                except (psutil.Error, OSError):
                    pass
            return total >= 1.0
        except (psutil.Error, OSError):  # type: ignore[name-defined]
            return False

    def _watch(
        self,
        key: str,
        proc: Any,
        on_exit: Callable[[str, int, str], None],
        install_root: str,
    ) -> None:
        from hermes_install import is_update_paused_output, reclaim_dead_update_locks  # type: ignore

        # Poll instead of one long communicate(): detect zombie oneshots that stay
        # alive after gateway orphan reclaim / stalled provider streams (0% CPU,
        # empty usage-file) and kill them so FreeSaaS gets process_finished + abandon.
        started = time.monotonic()
        deadline = started + float(self.timeout)
        last_progress = started
        last_sig = (0, 0)
        # Poll often enough to notice stalls; keep ≤5s for normal runs.
        poll = min(5.0, max(0.5, float(self.stall_sec) / 4.0))
        grace = min(float(self.stall_sec), 120.0)
        out_s = ""
        code = 1
        stall_hit = False
        with self._lock:
            _m = self._meta.get(key) or {}
            usage_path = str(_m.get("usage_path") or "")
            run_home = str(_m.get("home_run") or _m.get("hermes_home") or "")
        # Hermes runs the agent loop inside a separate gateway process, so the oneshot we spawned
        # is an idle thin client (0% CPU, empty usage-file until exit). Real progress shows up in
        # the employee HOME: agent.log lines and state.db writes. Baseline = state at launch.
        last_home_sig = self._home_progress_sig(run_home)
        while True:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                try:
                    proc.kill()
                except OSError:
                    pass
                try:
                    out, _ = proc.communicate(timeout=15)
                except (subprocess.TimeoutExpired, OSError):
                    out = ""
                out_s = str(out or "")
                code = 124
                break
            try:
                out, _ = proc.communicate(timeout=min(poll, max(0.5, remaining)))
                out_s = str(out or "")
                code = int(proc.returncode or 0)
                break
            except subprocess.TimeoutExpired:
                now = time.monotonic()
                sig = self._usage_progress_sig(usage_path)
                progressed = sig != (0, 0) and sig != last_sig
                hsig = self._home_progress_sig(run_home)
                home_progressed = hsig > last_home_sig
                if home_progressed:
                    last_home_sig = hsig
                if progressed:
                    last_sig = sig
                    last_progress = now
                elif home_progressed:
                    last_progress = now
                elif self._proc_tree_busy(int(getattr(proc, "pid", 0) or 0)):
                    last_progress = now
                elif (now - started) >= grace and (now - last_progress) >= float(self.stall_sec):
                    stall_hit = True
                    try:
                        proc.kill()
                    except OSError:
                        pass
                    try:
                        out, _ = proc.communicate(timeout=15)
                    except (subprocess.TimeoutExpired, OSError):
                        out = ""
                    out_s = str(out or "") + (
                        f"\nstall_timeout: no usage/CPU progress for {self.stall_sec}s"
                    )
                    code = 124
                    break
        with self._lock:
            self._procs.pop(key, None)
            meta = self._meta.pop(key, {}) or {}
        if stall_hit:
            print(
                f"hermes_stall_kill task={meta.get('task_id')} stall_sec={self.stall_sec}",
                flush=True,
            )
        # Transient infra: update fence / stale source-update — retry without burning the QA turn.
        infra_n = int(meta.get("infra_attempt") or 0)
        if code != 0 and is_update_paused_output(out_s) and infra_n < self.infra_retries:
            reclaim_dead_update_locks(install_root)
            meta["infra_attempt"] = infra_n + 1
            backoff = min(30.0, 2.0 * (2 ** infra_n))
            print(
                f"hermes_infra_retry task={meta.get('task_id')} attempt={meta['infra_attempt']} "
                f"backoff_s={backoff}",
                flush=True,
            )
            time.sleep(backoff)
            self._spawn_attempt(
                key,
                task=meta.get("task") or {},
                home=str(meta.get("home_run") or meta.get("hermes_home") or self.default_home),
                ephemeral=bool(meta.get("ephemeral")),
                ephemeral_dir=str(meta.get("ephemeral_dir") or ""),
                model=str(meta.get("model") or ""),
                provider=str(meta.get("provider") or ""),
                reasoning=str(meta.get("reasoning") or ""),
                api_base=str(meta.get("api_base") or ""),
                max_tools=meta.get("max_tools"),
                allow_fb=meta.get("allow_fb"),
                forbid_fb=bool(meta.get("forbid_fb")),
                install_root=install_root,
                meta=meta,
                on_exit=on_exit,
            )
            return
        try:
            self._report_usage(meta, code, out_s)
        except Exception:  # noqa: BLE001 — never hide process exit from store
            pass
        self.gate.release(install_root)
        with self._dispatch:
            self._dispatch.notify_all()
        on_exit(key, code, redact(out_s)[-400:])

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
        # Long-lived employee HOME (non-ephemeral): a killed/stalled oneshot never writes its
        # usage-file, but the gateway kept recording the session in state.db — read the rows
        # touched since this launch so spend is not reported as zero.
        launch_at = float(meta.get("launch_at") or 0)
        if (not usage.get("api_calls") and not usage.get("input_tokens")) and not eph_home and launch_at > 0:
            try:
                run_home = str(meta.get("home_run") or home)
                salvaged = usage_from_hermes_home(run_home, since=launch_at - 2.0)
                if salvaged.get("api_calls") or salvaged.get("input_tokens"):
                    usage = {**salvaged, **{k: v for k, v in usage.items() if v}}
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
        # Concurrency / timing telemetry (no secrets).
        launch_at = float(meta.get("launch_at") or 0)
        finished_at = time.time()
        usage["telemetry"] = {
            "employee_id": int(meta.get("employee_id") or 0),
            "qa_session_id": int(meta.get("qa_session_id") or 0),
            "install_root": str(meta.get("install_root") or "")[-120:],
            "queue_wait_sec": float(meta.get("queue_wait_sec") or 0),
            "launch_at": int(launch_at) if launch_at else 0,
            "finished_at": int(finished_at),
            "runtime_sec": round(finished_at - launch_at, 3) if launch_at else None,
            "infra_attempts": int(meta.get("infra_attempt") or 0) + 1,
            "ephemeral": bool(meta.get("ephemeral")),
            "pid": os.getpid(),
        }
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
        # Soft global cap (queued + running). Per shared hermes-agent checkout we serialize
        # oneshots (max_parallel_per_install, default 1) so Hermes update locks never race.
        self.max_parallel = max(1, int(push.get("max_parallel") or 8))
        self.max_parallel_per_install = max(1, int(push.get("max_parallel_per_install") or 1))
        self.default_hermes_home = str(cfg.get("hermes_home") or "~/.hermes")
        self.default_mcp_server = str(cfg.get("mcp_server") or "freesaas")
        self.template_home = str(push.get("template_home") or self.default_hermes_home)
        self.employees_root = str(push.get("employees_root") or "~/.hermes-employees")
        self.auto_map_path = Path(store.path).parent / "employees_auto.json"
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
                    int(push.get("cli_timeout_sec") or 1200),
                    max_per_install=self.max_parallel_per_install,
                    queue_wait_sec=int(push.get("cli_queue_wait_sec") or 3600),
                    infra_retries=int(push.get("cli_infra_retries") or 2),
                    stall_sec=int(push.get("cli_stall_sec") or 300),
                )
            else:
                self.transport = WebhookTransport(str(push.get("webhook_url") or "http://127.0.0.1:8644"))

    def _inflight(self) -> int:
        return self.transport.running() if isinstance(self.transport, CliTransport) else 0

    def _default_home(self) -> str:
        return self.default_hermes_home

    def _effective_employees(self) -> Dict[str, Any]:
        """Merge auto-provisioned employees with local.json (manual local.json entries win)."""
        try:
            from employee_provision import load_auto_employees  # type: ignore

            auto = load_auto_employees(self.auto_map_path)
        except Exception:  # noqa: BLE001
            auto = {}
        merged: Dict[str, Any] = dict(auto)
        merged.update(self.employees)
        return merged

    def provision(self, body: Any) -> Dict[str, Any]:
        """Core of POST /employees/provision."""
        from employee_provision import provision_employee, validate_provision  # type: ignore

        req, why = validate_provision(body)
        if req is None:
            return {"ok": False, "error": why}
        if not self.enabled:
            return {"ok": False, "error": "disabled"}
        try:
            res = provision_employee(
                req,
                template_home=self.template_home,
                employees_root=self.employees_root,
                auto_map_path=self.auto_map_path,
                default_mcp_server=self.default_mcp_server,
            )
            self.log(f"agent provisioned uid={req['uid']} created={res.get('created')} env={res.get('updated_env_keys')}")
            return res
        except Exception as e:  # noqa: BLE001
            err = redact(str(e))
            self.log(f"agent provision failed uid={req['uid']}: {err[:160]}")
            return {"ok": False, "error": err[:160]}

    def status(self) -> Dict[str, Any]:
        inflight = self._inflight()
        procs = (
            self.transport.inflight_processes()
            if isinstance(self.transport, CliTransport)
            else inflight
        )
        gates = self.transport.gate.snapshot() if isinstance(self.transport, CliTransport) else {}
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
            "inflight_processes": procs,
            "max_parallel": self.max_parallel,
            "max_parallel_per_install": self.max_parallel_per_install,
            "install_gates": gates,
            "employees": sorted(k for k in self._effective_employees() if k != "*"),
            "any_employee": "*" in self._effective_employees(),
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
        entry = resolve_employee(self._effective_employees(), task["uid"])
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
        if req.method == "POST" and req.path == "/employees/provision":
            return 200, self.provision(req.json())
        return 404, {"ok": False, "error": "not_found"}
