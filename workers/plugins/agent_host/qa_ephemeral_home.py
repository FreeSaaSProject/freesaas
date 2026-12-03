"""Ephemeral HERMES_HOME for QA oneshots: fresh state.db, patched inference, no shared memory."""
from __future__ import annotations

import os
import re
import shutil
import tempfile
from pathlib import Path
from typing import Any, Dict, Tuple


def prepare_ephemeral_home(
    base_home: str,
    inference: Dict[str, Any] | None = None,
    *,
    runtime_token: str = "",
) -> Tuple[str, str]:
    """Return (hermes_home_path, ephemeral_dir_to_cleanup).

    When runtime_token is set (QA-scoped fsae_*), rewrite FREESAAS_EMPLOYEE_TOKEN in the
    ephemeral .env so MCP calls bind to that session/task only.
    """
    base = Path(os.path.expanduser(base_home)).resolve()
    if not base.is_dir():
        raise FileNotFoundError(f"hermes_home_missing:{base}")
    td = tempfile.mkdtemp(prefix="hermes-qa-")
    home = Path(td) / "home"
    home.mkdir(parents=True, exist_ok=True)

    # Copy secrets + config; do not copy state.db / journals (comparability).
    for name in (".env", "config.yaml"):
        src = base / name
        if src.is_file():
            shutil.copy2(src, home / name)
    # Symlink shared install assets. hermes-agent / installs / tools are owned by the
    # employee HOME (often shared across Anna/Ivan via symlink) — never copy them.
    # Do NOT copy state.db: comparability + no memory bleed between QA sessions.
    for name in ("skills", "installs", "hermes-agent", ".hermes", "tools"):
        src = base / name
        dst = home / name
        if src.exists() and not dst.exists():
            try:
                os.symlink(src, dst, target_is_directory=src.is_dir())
            except OSError:
                if src.is_dir():
                    shutil.copytree(src, dst, dirs_exist_ok=True, symlinks=True)
                elif src.is_file():
                    shutil.copy2(src, dst)

    tok = (runtime_token or "").strip()
    if tok:
        _patch_env_token(home / ".env", tok)

    _patch_config(home / "config.yaml", inference or {})
    # Empty session DB: leave absent so Hermes creates a fresh one.
    return str(home), td


def _patch_env_token(path: Path, token: str) -> None:
    """Force FREESAAS_EMPLOYEE_TOKEN / FREESAAS_TOKEN to the QA-scoped value."""
    lines: list[str] = []
    if path.is_file():
        try:
            lines = path.read_text(encoding="utf-8").splitlines()
        except OSError:
            lines = []
    keys = ("FREESAAS_EMPLOYEE_TOKEN", "FREESAAS_TOKEN")
    seen = {k: False for k in keys}
    out: list[str] = []
    for line in lines:
        replaced = False
        for key in keys:
            if re.match(rf"^\s*{re.escape(key)}\s*=", line):
                out.append(f"{key}={token}")
                seen[key] = True
                replaced = True
                break
        if not replaced:
            out.append(line)
    if not seen["FREESAAS_EMPLOYEE_TOKEN"]:
        out.append(f"FREESAAS_EMPLOYEE_TOKEN={token}")
    if not seen["FREESAAS_TOKEN"]:
        out.append(f"FREESAAS_TOKEN={token}")
    try:
        path.write_text("\n".join(out) + "\n", encoding="utf-8")
    except OSError:
        pass


def cleanup_ephemeral_home(ephemeral_dir: str) -> None:
    if not ephemeral_dir:
        return
    p = Path(ephemeral_dir)
    if p.is_dir() and p.name.startswith("hermes-qa-"):
        shutil.rmtree(p, ignore_errors=True)


def verify_inference_config(
    hermes_home: str,
    *,
    model: str = "",
    provider: str = "",
) -> Tuple[bool, str]:
    """Confirm the primary model: block matches requested overrides (pre-API fail-fast)."""
    path = Path(os.path.expanduser(hermes_home)) / "config.yaml"
    if not path.is_file():
        return False, "config_missing"
    try:
        text = path.read_text(encoding="utf-8")
    except OSError as e:
        return False, f"config_unreadable:{e}"
    m = re.search(r"(?m)^model:\n((?:^[ \t]+.*\n)*)", text)
    if not m:
        return False, "model_block_missing"
    block = m.group(0)
    if model:
        dm = re.search(r"(?m)^\s*default:\s*(.+)\s*$", block)
        got = (dm.group(1).strip().strip("\"'") if dm else "")
        if got != model:
            return False, f"default={got or 'missing'}!={model}"
    if provider:
        pm = re.search(r"(?m)^\s*provider:\s*(.+)\s*$", block)
        got_p = (pm.group(1).strip().strip("\"'") if pm else "")
        if got_p != provider:
            return False, f"provider={got_p or 'missing'}!={provider}"
    return True, "ok"


def _replace_model_block(
    text: str,
    *,
    model: str = "",
    provider: str = "",
    temperature: float | None = None,
    max_tokens: int | None = None,
) -> str:
    """Force fields in the primary top-level model: block (never append a second model:)."""

    def upsert(block: str, key: str, value: str) -> str:
        if re.search(rf"(?m)^\s*{re.escape(key)}:\s*", block):
            # Use a callable: replacement `\1openai/gpt-oss-20b` would treat `\20` as a group ref.
            return re.sub(
                rf"(?m)^(\s*{re.escape(key)}:\s*).*$",
                lambda m: m.group(1) + value,
                block,
                count=1,
            )
        return block.rstrip() + f"\n  {key}: {value}\n"

    def repl(m: re.Match[str]) -> str:
        block = m.group(0)
        if model:
            block = upsert(block, "default", model)
        if provider:
            block = upsert(block, "provider", provider)
        if temperature is not None:
            block = upsert(block, "temperature", str(float(temperature)))
        if max_tokens is not None and max_tokens > 0:
            block = upsert(block, "max_tokens", str(int(max_tokens)))
        return block

    patched, n = re.subn(r"(?m)^model:\n(?:^[ \t]+.*\n)*", repl, text, count=1)
    if n:
        return patched
    lines = ["model:"]
    if model:
        lines.append(f"  default: {model}")
    if provider:
        lines.append(f"  provider: {provider}")
    if temperature is not None:
        lines.append(f"  temperature: {float(temperature)}")
    if max_tokens is not None and max_tokens > 0:
        lines.append(f"  max_tokens: {int(max_tokens)}")
    return "\n".join(lines) + "\n" + text


def _set_agent_max_turns(text: str, max_turns: int) -> str:
    if max_turns < 1:
        return text

    def repl(m: re.Match[str]) -> str:
        block = m.group(0)
        if re.search(r"(?m)^\s*max_turns:\s*", block):
            return re.sub(
                r"(?m)^(\s*max_turns:\s*).*$",
                lambda mm: mm.group(1) + str(max_turns),
                block,
                count=1,
            )
        return block.rstrip() + f"\n  max_turns: {max_turns}\n"

    patched, n = re.subn(r"(?m)^agent:\n(?:^[ \t]+.*\n)*", repl, text, count=1)
    if n:
        return patched
    return text.rstrip() + f"\nagent:\n  max_turns: {max_turns}\n"


def _replace_top_level_block(text: str, key: str, body_lines: list[str]) -> str:
    """Replace the first top-level `key:` mapping (or append). Avoids duplicate YAML keys."""
    body = "\n".join(body_lines).rstrip() + "\n"
    block = f"{key}:\n{body}"
    patched, n = re.subn(
        rf"(?m)^{re.escape(key)}:\n(?:^[ \t]+.*\n)*",
        block,
        text,
        count=1,
    )
    if n:
        return patched
    return text.rstrip() + "\n" + block


def _patch_config(path: Path, inference: Dict[str, Any]) -> None:
    if not path.is_file():
        return
    try:
        text = path.read_text(encoding="utf-8")
    except OSError:
        return

    model = str(inference.get("model") or "").strip()
    provider = str(inference.get("provider") or "").strip()
    temp = inference.get("temperature")
    temp_f = float(temp) if isinstance(temp, (int, float)) else None
    max_out = inference.get("max_output_tokens")
    max_out_i = int(max_out) if isinstance(max_out, int) and max_out > 0 else None
    if model or provider or temp_f is not None or max_out_i is not None:
        text = _replace_model_block(
            text,
            model=model,
            provider=provider,
            temperature=temp_f,
            max_tokens=max_out_i,
        )

    max_tools = inference.get("max_tool_iterations")
    if isinstance(max_tools, int) and max_tools > 0:
        text = _set_agent_max_turns(text, int(max_tools))
        # Upsert (never append a second tool_loop_guardrails — Hermes marks YAML corrupt).
        text = _replace_top_level_block(
            text,
            "tool_loop_guardrails",
            [
                "  warnings_enabled: true",
                "  hard_stop_enabled: true",
                "  non_interactive_hard_stop_enabled: true",
                "  hard_stop_after:",
                f"    exact_failure: {int(max_tools)}",
                f"    same_tool_failure: {int(max_tools)}",
                f"    idempotent_no_progress: {int(max_tools)}",
            ],
        )

    allow_fb = inference.get("allow_fallback")
    if allow_fb is False:
        text = _replace_top_level_block(text, "fallback", ["  providers: []"])

    or_prov = str(inference.get("openrouter_provider") or "").strip()
    if or_prov:
        safe = or_prov.replace('"', "")
        text = _replace_top_level_block(
            text,
            "openrouter",
            [
                "  provider:",
                f'    order: ["{safe}"]',
                "    allow_fallbacks: false",
            ],
        )

    try:
        path.write_text(text, encoding="utf-8")
    except OSError:
        pass
