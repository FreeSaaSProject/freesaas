"""Ephemeral HERMES_HOME for QA oneshots: fresh state.db, patched inference, no shared memory."""
from __future__ import annotations

import os
import shutil
import tempfile
from pathlib import Path
from typing import Any, Dict, Tuple


def prepare_ephemeral_home(base_home: str, inference: Dict[str, Any] | None = None) -> Tuple[str, str]:
    """Return (hermes_home_path, ephemeral_dir_to_cleanup)."""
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
    # Symlink skills / installs / shared assets when present.
    for name in ("skills", "installs", "hermes-agent", ".hermes"):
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

    _patch_config(home / "config.yaml", inference or {})
    # Empty session DB: leave absent so Hermes creates a fresh one.
    return str(home), td


def cleanup_ephemeral_home(ephemeral_dir: str) -> None:
    if not ephemeral_dir:
        return
    p = Path(ephemeral_dir)
    if p.is_dir() and p.name.startswith("hermes-qa-"):
        shutil.rmtree(p, ignore_errors=True)


def _patch_config(path: Path, inference: Dict[str, Any]) -> None:
    if not path.is_file():
        return
    try:
        text = path.read_text(encoding="utf-8")
    except OSError:
        return
    # Minimal YAML surgery: append QA overlay block. Hermes merges model.* from file;
    # CLI --model/--provider already override for the run. We clear fallbacks and apply
    # temperature / tool loop caps when requested.
    lines = ["", "# --- FreeSaaS QA overlay (ephemeral) ---"]
    allow_fb = inference.get("allow_fallback")
    if allow_fb is False:
        lines.append("fallback:")
        lines.append("  providers: []")
    temp = inference.get("temperature")
    if isinstance(temp, (int, float)):
        lines.append("model:")
        lines.append(f"  temperature: {float(temp)}")
    max_out = inference.get("max_output_tokens")
    if isinstance(max_out, int) and max_out > 0:
        if "model:" not in "\n".join(lines):
            lines.append("model:")
        lines.append(f"  max_tokens: {int(max_out)}")
    max_tools = inference.get("max_tool_iterations")
    if isinstance(max_tools, int) and max_tools > 0:
        lines.append("tool_loop_guardrails:")
        lines.append("  hard_stop_enabled: true")
        lines.append("  non_interactive_hard_stop_enabled: true")
        lines.append("  hard_stop_after:")
        lines.append(f"    exact_failure: {int(max_tools)}")
        lines.append(f"    same_tool_failure: {int(max_tools)}")
        lines.append(f"    idempotent_no_progress: {int(max_tools)}")
    or_prov = str(inference.get("openrouter_provider") or "").strip()
    if or_prov:
        lines.append("openrouter:")
        lines.append("  provider:")
        lines.append(f"    order: [\"{or_prov.replace(chr(34), '')}\"]")
        lines.append("    allow_fallbacks: false")
    if len(lines) > 1:
        try:
            path.write_text(text.rstrip() + "\n" + "\n".join(lines) + "\n", encoding="utf-8")
        except OSError:
            pass
