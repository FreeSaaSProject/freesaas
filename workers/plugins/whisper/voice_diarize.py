"""Messenger voice/video: speaker turns via the asr_dia pipeline, labels only for 2+ speakers.

The whisper push worker keeps its own ASR path; this module is tried first for ``/voice/*`` jobs and
the caller falls back to the plain whisper transcript on any failure.

Label rule: ``S1``, ``S2``… are assigned by first appearance. If the diarizer finds a single speaker
(or every extra speaker is only a sliver of talk), the text carries no labels at all.
"""
from __future__ import annotations

import json
import os
import re
import sys
from pathlib import Path
from typing import Any, Dict, List, Optional, Sequence

PLUGIN_ROOT = Path(__file__).resolve().parent
ASR_DIA_ROOT = PLUGIN_ROOT.parent / "asr_dia"
ASR_DIA_CONFIGS = (ASR_DIA_ROOT / "configs" / "local.json", ASR_DIA_ROOT / "configs" / "example.json")

# A speaker needs at least this much talk in the cues to earn a label (guards against 1-2 s blips).
MIN_SPEAKER_SEC = 2.0

_CUE = re.compile(r"^\s*\[(\d{2}):(\d{2})->(\d{2}):(\d{2})\]\s*(.*?)\s*$")


def enabled() -> bool:
	return os.environ.get("FREESAAS_VOICE_DIARIZE", "1").strip().lower() not in ("0", "false", "off", "no")


def _cue_span(line: str) -> Optional[tuple[float, float, str]]:
	m = _CUE.match(line)
	if not m:
		return None
	t0 = int(m.group(1)) * 60 + int(m.group(2))
	t1 = int(m.group(3)) * 60 + int(m.group(4))
	return float(t0), float(max(t1, t0 + 1)), m.group(5)


def label_cues(lines: Sequence[str], cue_speakers: Sequence[Dict[str, Any]]) -> Optional[str]:
	"""Return timecoded lines with ``S<n>: `` prefixes, or None when fewer than two speakers remain.

	``lines`` are ``[MM:SS->MM:SS] text`` rows from the pipeline; ``cue_speakers`` maps the 1-based
	``line`` number to the diarizer's speaker id (e.g. ``S0``, ``S1``).
	"""
	by_line: Dict[int, str] = {}
	for c in cue_speakers:
		try:
			by_line[int(c.get("line") or 0)] = str(c.get("speaker") or "")
		except (TypeError, ValueError):
			continue

	rows: List[Dict[str, Any]] = []
	for i, raw in enumerate(lines, start=1):
		span = _cue_span(raw)
		if span is None:
			continue
		t0, t1, text = span
		if not text:
			continue
		rows.append({"t0": t0, "t1": t1, "text": text, "speaker": by_line.get(i, "")})

	talk: Dict[str, float] = {}
	for r in rows:
		if r["speaker"]:
			talk[r["speaker"]] = talk.get(r["speaker"], 0.0) + (r["t1"] - r["t0"])

	# Slivers are folded into the speaker of the previous labelled cue (or the next one at the start).
	keep = {spk for spk, sec in talk.items() if sec >= MIN_SPEAKER_SEC}
	for idx, r in enumerate(rows):
		if r["speaker"] and r["speaker"] not in keep:
			r["speaker"] = _neighbour_speaker(rows, idx, keep)

	order: List[str] = []
	for r in rows:
		spk = r["speaker"]
		if spk and spk not in order:
			order.append(spk)
	if len(order) < 2:
		return None

	label = {spk: f"S{n}" for n, spk in enumerate(order, start=1)}
	out: List[str] = []
	for r in rows:
		tc = _mmss(r["t0"]) + "->" + _mmss(r["t1"])
		prefix = f"{label[r['speaker']]}: " if r["speaker"] in label else ""
		out.append(f"[{tc}] {prefix}{r['text']}")
	return "\n".join(out)


def _neighbour_speaker(rows: List[Dict[str, Any]], idx: int, keep: set) -> str:
	for j in range(idx - 1, -1, -1):
		if rows[j]["speaker"] in keep:
			return str(rows[j]["speaker"])
	for j in range(idx + 1, len(rows)):
		if rows[j]["speaker"] in keep:
			return str(rows[j]["speaker"])
	return ""


def _mmss(sec: float) -> str:
	s = max(0, int(sec))
	m, s = divmod(s, 60)
	return f"{m:02d}:{s:02d}"


def _load_asr_dia_config() -> Optional[Dict[str, Any]]:
	for path in ASR_DIA_CONFIGS:
		if path.is_file():
			data = json.loads(path.read_text(encoding="utf-8"))
			return data if isinstance(data, dict) else None
	return None


def transcribe_diarized(audio_path: Path) -> Optional[str]:
	"""Run asr_dia (Nemotron turns + whisper-server ASR, no profiles) and return labelled text.

	Returns None when the feature is off, the pipeline fails, or there is no speech; the caller then
	uses the regular whisper transcript. Heavy imports stay inside the function.
	"""
	if not enabled():
		return None
	cfg = _load_asr_dia_config()
	if cfg is None:
		return None
	if str(ASR_DIA_ROOT) not in sys.path:
		sys.path.insert(0, str(ASR_DIA_ROOT))
	from asr_dia.pipeline import run_pipeline  # type: ignore

	result = run_pipeline(Path(audio_path), cfg, profiles=[])
	if not result.ok:
		raise RuntimeError(f"asr_dia: {result.error or 'pipeline_failed'}")
	lines = [ln for ln in (result.transcription or "").splitlines() if ln.strip()]
	if not lines:
		return None
	labelled = label_cues(lines, result.cue_speakers or [])
	return labelled if labelled is not None else "\n".join(lines)
