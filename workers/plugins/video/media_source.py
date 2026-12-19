"""Parse camera source URLs for ffmpeg: RTSP, Mac avfoundation, Windows dshow."""
from __future__ import annotations

from dataclasses import dataclass
from typing import List
from urllib.parse import urlparse


@dataclass(frozen=True)
class MediaSource:
    kind: str  # rtsp | avfoundation | dshow | unknown
    raw: str
    ffmpeg_pre: List[str]
    ffmpeg_input: str
    needs_tunnel: bool
    label: str


def parse_media_source(raw: str, *, framerate: str = "30") -> MediaSource:
    """
    Supported forms (stored in camera RTSP_URL / job payload rtsp_url):

    - rtsp://… / rtsps://…
    - avfoundation:0          → Mac FaceTime / USB index 0, no audio
    - avfoundation:0:none     → same, explicit
    - avfoundation:1:0        → video index 1, audio 0
    - avfoundation:FaceTime HD Camera
    - dshow:USB Camera        → Windows DirectShow (video=…)
    - dshow:video=USB Camera

    List Mac devices: ffmpeg -f avfoundation -list_devices true -i ""
    List Win devices: ffmpeg -list_devices true -f dshow -i dummy
    """
    s = (raw or "").strip()
    if not s:
        return MediaSource("unknown", "", [], "", False, "")

    low = s.lower()
    fr = str(framerate or "30").strip() or "30"

    if low.startswith("avfoundation:"):
        rest = s.split(":", 1)[1].strip()
        if not rest:
            rest = "0:none"
        elif ":" not in rest and rest.isdigit():
            rest = f"{rest}:none"
        return MediaSource(
            kind="avfoundation",
            raw=s,
            ffmpeg_pre=["-f", "avfoundation", "-framerate", fr],
            ffmpeg_input=rest,
            needs_tunnel=False,
            label=f"avfoundation:{rest}",
        )

    if low.startswith("dshow:"):
        rest = s.split(":", 1)[1].strip()
        if not rest.lower().startswith("video="):
            rest = f"video={rest}"
        return MediaSource(
            kind="dshow",
            raw=s,
            ffmpeg_pre=["-f", "dshow", "-framerate", fr],
            ffmpeg_input=rest,
            needs_tunnel=False,
            label=f"dshow:{rest}",
        )

    # RTSP (default): bare host/path → treat as rtsp://
    url = s if "://" in s else "rtsp://" + s
    try:
        u = urlparse(url)
        host = u.hostname or ""
        if u.port:
            host = f"{host}:{u.port}"
        label = f"{u.scheme}://{host}{u.path or ''}"
    except Exception:  # noqa: BLE001
        label = "rtsp://?"
    return MediaSource(
        kind="rtsp",
        raw=s,
        ffmpeg_pre=[],
        ffmpeg_input=s if "://" in s else url,
        needs_tunnel=True,
        label=label or "rtsp://?",
    )


def source_safe(raw: str) -> str:
    """Log / error label without RTSP credentials."""
    return parse_media_source(raw).label or "source:?"


def source_host(raw: str) -> str:
    """Host for status UI; local devices → 'local'."""
    ms = parse_media_source(raw)
    if ms.kind in ("avfoundation", "dshow"):
        return "local"
    if ms.kind != "rtsp":
        return ""
    try:
        u = urlparse(ms.ffmpeg_input if "://" in ms.ffmpeg_input else "rtsp://" + ms.ffmpeg_input)
        return (u.hostname or "").strip()
    except Exception:  # noqa: BLE001
        return ""


def build_input_args(raw: str, *, transport: str = "tcp", framerate: str = "30") -> List[str]:
    """ffmpeg args from start of input options through -i VALUE (inclusive of -i)."""
    ms = parse_media_source(raw, framerate=framerate)
    args: List[str] = list(ms.ffmpeg_pre)
    if ms.kind == "rtsp":
        args += ["-rtsp_transport", str(transport or "tcp")]
    args += ["-i", ms.ffmpeg_input]
    return args
