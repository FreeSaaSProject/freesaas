"""Local test sign-in page. Not a MAX login and not a real QR code."""

from __future__ import annotations

import threading
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

PAGE = """<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Messages test sign-in</title></head>
<body>
<h1>Test sign-in</h1>
<p>This window is a local stand-in. It does not open MAX and does not show a real QR code.</p>
<p>Confirm on this page, then the worker continues with the simulator.</p>
<form method="post" action="/confirm"><button type="submit">Confirm test session</button></form>
</body></html>
"""


class _Handler(BaseHTTPRequestHandler):
    confirmed = False

    def log_message(self, _fmt: str, *_args: object) -> None:
        return

    def do_GET(self) -> None:  # noqa: N802
        body = PAGE.encode("utf-8")
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self) -> None:  # noqa: N802
        _Handler.confirmed = True
        self.do_GET()


def serve(host: str = "127.0.0.1", port: int = 0) -> tuple[HTTPServer, str]:
    httpd = HTTPServer((host, port), _Handler)
    thread = threading.Thread(target=httpd.serve_forever, daemon=True)
    thread.start()
    bound = httpd.server_address[1]
    return httpd, f"http://{host}:{bound}/"


def open_window(url: str, profile: Path) -> str:
    """Open a visible browser when Playwright is installed. Otherwise return the URL."""
    try:
        from playwright.sync_api import sync_playwright
    except ImportError:
        return "playwright_missing"
    profile.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as p:
        ctx = p.chromium.launch_persistent_context(str(profile), headless=False)
        page = ctx.pages[0] if ctx.pages else ctx.new_page()
        page.goto(url)
        page.wait_for_timeout(500)
        ctx.close()
    return "opened"
