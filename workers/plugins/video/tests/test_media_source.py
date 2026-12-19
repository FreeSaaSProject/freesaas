"""Local / RTSP source URL parsing for ffmpeg."""
from __future__ import annotations

import sys
import unittest
from pathlib import Path

PLUGIN = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(PLUGIN))

from batch_sampling import build_ffmpeg_cmd  # noqa: E402
from media_source import (  # noqa: E402
    build_input_args,
    parse_media_source,
    source_host,
    source_safe,
)


class MediaSourceTests(unittest.TestCase):
    def test_avfoundation_index(self) -> None:
        ms = parse_media_source("avfoundation:0")
        self.assertEqual(ms.kind, "avfoundation")
        self.assertEqual(ms.ffmpeg_input, "0:none")
        self.assertFalse(ms.needs_tunnel)
        self.assertEqual(source_host("avfoundation:0"), "local")
        args = build_input_args("avfoundation:0")
        self.assertEqual(args[:2], ["-f", "avfoundation"])
        self.assertIn("-framerate", args)
        self.assertEqual(args[-2:], ["-i", "0:none"])

    def test_avfoundation_named(self) -> None:
        ms = parse_media_source("avfoundation:FaceTime HD Camera")
        self.assertEqual(ms.ffmpeg_input, "FaceTime HD Camera")

    def test_dshow(self) -> None:
        ms = parse_media_source("dshow:USB Cam")
        self.assertEqual(ms.kind, "dshow")
        self.assertEqual(ms.ffmpeg_input, "video=USB Cam")

    def test_rtsp_strips_creds(self) -> None:
        self.assertEqual(
            source_safe("rtsp://user:secret@192.168.1.5:554/stream"),
            "rtsp://192.168.1.5:554/stream",
        )
        self.assertTrue(parse_media_source("rtsp://cam/x").needs_tunnel)

    def test_batch_cmd_avfoundation(self) -> None:
        cmd = build_ffmpeg_cmd("ffmpeg", "avfoundation:0", "tcp", 6)
        self.assertIn("-f", cmd)
        self.assertIn("avfoundation", cmd)
        self.assertNotIn("-rtsp_transport", cmd)
        self.assertIn("fps=1/6,scale='min(1280,iw)':-2", cmd)


if __name__ == "__main__":
    unittest.main()
