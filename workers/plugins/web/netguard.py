"""Outbound connections for untrusted URLs: public addresses only, the checked address is the one we connect to.

The headless browser gets the same rules through `GuardProxy`, so neither a redirect, nor a script on a page,
nor DNS rebinding can reach this machine or the local network.
"""
from __future__ import annotations

import ipaddress
import select
import socket
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any, List
from urllib.parse import urlsplit

PORTS = (80, 443)
TUNNEL_IDLE_SEC = 20
TUNNEL_MAX_SEC = 60


class Blocked(Exception):
    """Address refused by policy."""


def is_public(ip: str) -> bool:
    try:
        a = ipaddress.ip_address(ip.split("%", 1)[0])
    except ValueError:
        return False
    if a.version == 6:
        if a.ipv4_mapped is not None:
            return is_public(str(a.ipv4_mapped))
        # Transition formats can carry a private IPv4 address inside.
        if a.sixtofour is not None or a.teredo is not None or a in ipaddress.ip_network("64:ff9b::/96"):
            return False
    return a.is_global and not a.is_multicast and not a.is_reserved


def resolve(host: str, port: int) -> List[str]:
    """Addresses of a public host. One private answer refuses the whole name."""
    if port not in PORTS:
        raise Blocked("port")
    host = host.strip("[]").rstrip(".")
    if not host:
        raise Blocked("host")
    try:
        info = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    except (OSError, UnicodeError):
        raise Blocked("dns") from None
    ips = list(dict.fromkeys(str(i[4][0]) for i in info))
    if not ips or not all(is_public(ip) for ip in ips):
        raise Blocked("private_address")
    return sorted(ips, key=lambda x: ":" in x)


def connect(host: str, port: int, timeout: float) -> socket.socket:
    last: Exception = Blocked("dns")
    for ip in resolve(host, port)[:3]:
        try:
            return socket.create_connection((ip, port), timeout=timeout)
        except OSError as e:
            last = e
    raise last


class _Proxy(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    timeout = 30

    def log_message(self, fmt: str, *args: Any) -> None:  # noqa: D401
        return

    def _refuse(self) -> None:
        self.close_connection = True
        try:
            self.wfile.write(b"HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
        except OSError:
            pass

    def _pump(self, up: socket.socket) -> None:
        self.close_connection = True
        down = self.connection
        end = time.monotonic() + TUNNEL_MAX_SEC
        try:
            while time.monotonic() < end:
                ready, _, _ = select.select([down, up], [], [], TUNNEL_IDLE_SEC)
                if not ready:
                    return
                for s in ready:
                    data = s.recv(65536)
                    if not data:
                        return
                    (up if s is down else down).sendall(data)
        except OSError:
            return
        finally:
            up.close()

    def do_CONNECT(self) -> None:  # noqa: N802
        host, _, port = self.path.rpartition(":")
        try:
            up = connect(host, int(port or 0), 8)
        except (Blocked, OSError, ValueError):
            self._refuse()
            return
        self.wfile.write(b"HTTP/1.1 200 OK\r\n\r\n")
        self._pump(up)

    def do_GET(self) -> None:  # noqa: N802
        u = urlsplit(self.path)
        try:
            if u.scheme != "http" or not u.hostname:
                raise Blocked("scheme")
            up = connect(u.hostname, u.port or 80, 8)
        except (Blocked, OSError, ValueError):
            self._refuse()
            return
        head = [f"GET {(u.path or '/') + ('?' + u.query if u.query else '')} HTTP/1.1", f"Host: {u.netloc}", "Connection: close"]
        for k, v in self.headers.items():
            if k.lower() not in ("host", "connection", "proxy-connection", "proxy-authorization"):
                head.append(f"{k}: {v}")
        try:
            up.sendall(("\r\n".join(head) + "\r\n\r\n").encode("latin-1", "ignore"))
        except OSError:
            up.close()
            return
        self._pump(up)


class GuardProxy(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self) -> None:
        super().__init__(("127.0.0.1", 0), _Proxy)
        threading.Thread(target=self.serve_forever, name="web-proxy", daemon=True).start()

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.server_address[1]}"

    def handle_error(self, request: Any, client_address: Any) -> None:
        return
