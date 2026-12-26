#!/usr/bin/env bash
# Tear down named macOS L2TP VPN used for camera RTSP.
set -euo pipefail

ENV_FILE="${VPN_ENV_FILE:-$HOME/video-tunnel/vpn.env}"
VPN_NAME="${VPN_NAME:-VPN VT}"
CAMERA_HOST="${CAMERA_HOST:-}"

if [[ -f "$ENV_FILE" ]]; then
  set -a
  # shellcheck source=/dev/null
  source "$ENV_FILE"
  set +a
fi

VPN_NAME="${VPN_NAME:-VPN VT}"
CAMERA_HOST="${CAMERA_HOST:-}"

# Remove host route if we added one
if [[ -n "$CAMERA_HOST" ]]; then
  route -n delete -host "$CAMERA_HOST" 2>/dev/null || true
fi

status="$(scutil --nc status "$VPN_NAME" 2>/dev/null | head -1 || true)"
if [[ "$status" == "Connected" || "$status" == "Connecting" ]]; then
  scutil --nc stop "$VPN_NAME" || true
fi

# If PPP delete left the box without a default, restore LAN gateway
LAN_GW="${LAN_GW:-${LAN_GW_FALLBACK:-192.168.1.1}}"
if ! route -n get default >/dev/null 2>&1; then
  echo "restoring LAN default via $LAN_GW" >&2
  sudo -n route -n add default "$LAN_GW" 2>/dev/null || true
fi

echo "VPN '$VPN_NAME' stopped"
