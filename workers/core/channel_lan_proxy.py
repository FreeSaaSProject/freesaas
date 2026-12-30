"""Local CONNECT proxy that leaves a VPN default route through the LAN.

Channel clients use this when the host default route cannot open the messenger.
The proxy listens on localhost only.
"""

from __future__ import annotations

import argparse
import os
import random
import select
import socket
import struct
import subprocess
import sys
import threading
import time
from pathlib import Path
from typing import Dict, List, Optional

from workers.core.paths import WORKERS_ROOT

DEFAULT_PORT = 18488


def _pid_path() -> Path:
    return WORKERS_ROOT / "var" / "run" / "channel_lan_proxy.pid"


def _port_open(port: int) -> bool:
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.settimeout(0.3)
    try:
        sock.connect(("127.0.0.1", port))
        return True
    except OSError:
        return False
    finally:
        sock.close()


def query_a(name: str, server: str, timeout: float = 3.0) -> List[str]:
    host = name.strip(".").lower()
    if not host:
        return []
    try:
        socket.inet_aton(host)
        return [host]
    except OSError:
        pass
    tid = random.randint(0, 65535)
    packet = struct.pack("!HHHHHH", tid, 0x0100, 1, 0, 0, 0)
    for part in host.split("."):
        raw = part.encode("idna")
        packet += bytes([len(raw)]) + raw
    packet += b"\x00" + struct.pack("!HH", 1, 1)
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.settimeout(timeout)
    try:
        sock.sendto(packet, (server, 53))
        data, _addr = sock.recvfrom(2048)
    except OSError:
        return []
    finally:
        sock.close()
    if len(data) < 12:
        return []
    _tid, flags, qd, an, _ns, _ar = struct.unpack("!HHHHHH", data[:12])
    if flags & 0x000F:
        return []
    offset = 12
    for _ in range(qd):
        offset = _skip_name(data, offset)
        offset += 4
    found: List[str] = []
    for _ in range(an):
        offset = _skip_name(data, offset)
        if offset + 10 > len(data):
            break
        rtype, _rclass, _ttl, rdlen = struct.unpack("!HHIH", data[offset : offset + 10])
        offset += 10
        chunk = data[offset : offset + rdlen]
        offset += rdlen
        if rtype == 1 and rdlen == 4:
            found.append(socket.inet_ntoa(chunk))
    return found


def _skip_name(data: bytes, offset: int) -> int:
    while offset < len(data):
        length = data[offset]
        if length == 0:
            return offset + 1
        if length & 0xC0 == 0xC0:
            return offset + 2
        offset += 1 + length
    return offset


def _splice(left: socket.socket, right: socket.socket) -> None:
    sockets = [left, right]
    try:
        while True:
            readable, _w, failed = select.select(sockets, [], sockets, 60)
            if failed or not readable:
                return
            for src in readable:
                dst = right if src is left else left
                chunk = src.recv(65536)
                if not chunk:
                    return
                dst.sendall(chunk)
    except OSError:
        return
    finally:
        for sock in sockets:
            try:
                sock.close()
            except OSError:
                pass


def _handle(client: socket.socket, lan_ip: str, dns_ip: str) -> None:
    client.settimeout(20)
    try:
        buf = b""
        while b"\r\n\r\n" not in buf and len(buf) < 8192:
            chunk = client.recv(1024)
            if not chunk:
                client.close()
                return
            buf += chunk
        first = buf.split(b"\r\n", 1)[0].decode("latin1", "replace")
        parts = first.split()
        if len(parts) < 2 or parts[0].upper() != "CONNECT":
            client.sendall(b"HTTP/1.1 405 Method Not Allowed\r\nConnection: close\r\n\r\n")
            client.close()
            return
        hostport = parts[1]
        if ":" not in hostport:
            client.close()
            return
        host, port_s = hostport.rsplit(":", 1)
        port = int(port_s)
        ips = query_a(host, dns_ip)
        if not ips:
            client.sendall(b"HTTP/1.1 502 Bad Gateway\r\nConnection: close\r\n\r\n")
            client.close()
            return
        upstream = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        upstream.settimeout(15)
        upstream.bind((lan_ip, 0))
        upstream.connect((ips[0], port))
        client.sendall(b"HTTP/1.1 200 Connection Established\r\n\r\n")
        client.settimeout(None)
        upstream.settimeout(None)
        _splice(client, upstream)
    except Exception:
        try:
            client.close()
        except OSError:
            pass


def serve(listen_port: int, lan_ip: str, dns_ip: str) -> None:
    server = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    server.bind(("127.0.0.1", listen_port))
    server.listen(64)
    while True:
        client, _addr = server.accept()
        threading.Thread(target=_handle, args=(client, lan_ip, dns_ip), daemon=True).start()


def ensure_from_config(cfg: Dict[str, object]) -> str:
    proxy = str(cfg.get("proxy") or "").strip()
    lan_ip = str(cfg.get("lan_bind") or "").strip()
    dns_ip = str(cfg.get("lan_dns") or "").strip()
    if not proxy or not lan_ip or not dns_ip:
        return proxy
    port = DEFAULT_PORT
    if proxy.rsplit(":", 1)[-1].isdigit():
        port = int(proxy.rsplit(":", 1)[-1])
    if _port_open(port):
        return proxy
    log_dir = WORKERS_ROOT / "var" / "log"
    run_dir = WORKERS_ROOT / "var" / "run"
    log_dir.mkdir(parents=True, exist_ok=True)
    run_dir.mkdir(parents=True, exist_ok=True)
    logf = open(log_dir / "channel_lan_proxy.log", "a", encoding="utf-8")  # noqa: SIM115
    proc = subprocess.Popen(
        [
            sys.executable,
            "-m",
            "workers.core.channel_lan_proxy",
            "--port",
            str(port),
            "--bind",
            lan_ip,
            "--dns",
            dns_ip,
        ],
        cwd=str(WORKERS_ROOT.parent),
        stdout=logf,
        stderr=logf,
        start_new_session=True,
        env={**os.environ, "PYTHONPATH": str(WORKERS_ROOT.parent)},
    )
    _pid_path().write_text(str(proc.pid) + "\n", encoding="utf-8")
    for _ in range(20):
        if _port_open(port):
            return proxy
        time.sleep(0.1)
    return proxy


def main(argv: Optional[List[str]] = None) -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--port", type=int, default=DEFAULT_PORT)
    parser.add_argument("--bind", required=True)
    parser.add_argument("--dns", required=True)
    args = parser.parse_args(argv)
    serve(args.port, args.bind, args.dns)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
