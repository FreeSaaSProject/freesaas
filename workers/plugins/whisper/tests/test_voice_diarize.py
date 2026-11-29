"""Speaker labels for messenger voice: only when the diarizer really finds 2+ speakers."""
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN))

from voice_diarize import label_cues  # noqa: E402


def _cues(*spans_and_speakers):
	lines, speakers = [], []
	for i, (t0, t1, text, spk) in enumerate(spans_and_speakers, start=1):
		lines.append(f"[{t0}->{t1}] {text}")
		speakers.append({"line": i, "speaker": spk, "confidence": 0.0})
	return lines, speakers


class LabelCuesTest(unittest.TestCase):
	def test_single_speaker_has_no_labels(self) -> None:
		lines, spk = _cues(
			("00:00", "00:04", "Здравствуйте", "S0"),
			("00:05", "00:09", "Хочу записаться", "S0"),
			("00:10", "00:14", "Спасибо", "S0"),
		)
		self.assertIsNone(label_cues(lines, spk))

	def test_two_speakers_get_labels_by_first_appearance(self) -> None:
		lines, spk = _cues(
			("00:00", "00:04", "Здравствуйте", "S1"),
			("00:05", "00:09", "Да, конечно", "S0"),
			("00:10", "00:14", "Спасибо", "S1"),
			("00:15", "00:20", "Ждём вас", "S0"),
		)
		out = label_cues(lines, spk)
		self.assertEqual(
			out,
			"[00:00->00:04] S1: Здравствуйте\n"
			"[00:05->00:09] S2: Да, конечно\n"
			"[00:10->00:14] S1: Спасибо\n"
			"[00:15->00:20] S2: Ждём вас",
		)

	def test_sliver_speaker_is_folded_and_not_labelled(self) -> None:
		# S9 talks for only 1 s in total: it must not create a second label.
		lines, spk = _cues(
			("00:00", "00:06", "Хочу записаться на массаж", "S0"),
			("00:06", "00:07", "а", "S9"),
			("00:07", "00:12", "на завтра утром", "S0"),
		)
		self.assertIsNone(label_cues(lines, spk))

	def test_sliver_at_start_takes_next_speaker(self) -> None:
		lines, spk = _cues(
			("00:00", "00:01", "Алло", "S5"),
			("00:02", "00:08", "Здравствуйте", "S0"),
			("00:09", "00:15", "Да, слушаю", "S1"),
		)
		out = label_cues(lines, spk)
		self.assertEqual(
			out,
			"[00:00->00:01] S1: Алло\n"
			"[00:02->00:08] S1: Здравствуйте\n"
			"[00:09->00:15] S2: Да, слушаю",
		)

	def test_empty_and_unparsed_lines(self) -> None:
		self.assertIsNone(label_cues([], []))
		self.assertIsNone(label_cues(["garbage"], []))
		self.assertIsNone(label_cues(["[00:00->00:03]   "], [{"line": 1, "speaker": "S0"}]))

	def test_missing_speaker_map_yields_no_labels(self) -> None:
		lines, _ = _cues(
			("00:00", "00:05", "а", "S0"),
			("00:05", "00:10", "б", "S1"),
		)
		self.assertIsNone(label_cues(lines, []))


if __name__ == "__main__":
	unittest.main()
