#!/usr/bin/env bash
# Mirror this FreeSaaS tree to production FTP (put only — never --delete).
# Usage:
#   FREESAAS_FTP_HOST=… FREESAAS_FTP_USER=… FREESAAS_FTP_PASS=… bin/ftp-mirror.sh
# Optional: FREESAAS_FTP_INSECURE=1 skips TLS verification (self-signed host only).
# Optional: FREESAAS_FTP_PURGE_VENV=1 also tries to delete remote workers/.venv (slow).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
HOST="${FREESAAS_FTP_HOST:?set FREESAAS_FTP_HOST}"
USER="${FREESAAS_FTP_USER:?set FREESAAS_FTP_USER}"
PASS="${FREESAAS_FTP_PASS:?set FREESAAS_FTP_PASS}"
SCRIPT="$(mktemp -t freesaas-ftp.XXXXXX.lftp)"
cleanup() { rm -f "$SCRIPT"; }
trap cleanup EXIT
PURGE=''
if [[ "${FREESAAS_FTP_PURGE_VENV:-0}" == "1" ]]; then
  PURGE=$(cat <<'P'
set cmd:fail-exit no
rm -r workers/.venv
rm -r workers/plugins/whisper/.venv
rm -r workers/plugins/video/.venv
set cmd:fail-exit yes
P
)
fi
# TLS is verified by default (explicit FTPS, no plaintext fallback).
# Opt out only for a host with a self-signed cert: FREESAAS_FTP_INSECURE=1
if [[ "${FREESAAS_FTP_INSECURE:-0}" == "1" ]]; then
  echo "WARNING: FTP TLS verification disabled (FREESAAS_FTP_INSECURE=1)" >&2
  TLS_OPTS=$'set ftp:ssl-allow yes\nset ssl:verify-certificate no'
else
  TLS_OPTS=$'set ftp:ssl-allow yes\nset ftp:ssl-force yes\nset ftp:ssl-protect-data yes\nset ssl:verify-certificate yes'
fi
# Sparse overlay: do not upload product module folders that are absent on the host.
# core + updates always go up. MODULE_UPLOAD=id adds one new folder.
REMOTE_MODS=$(lftp -c "open -u ${USER},${PASS} ftp://${HOST}; cls -1 modules" 2>/dev/null || true)
MOD_EXCLUDES=''
if [[ -z "${REMOTE_MODS}" ]]; then
  echo "WARNING: cannot list remote modules; uploading all module folders" >&2
else
  for dir in "${ROOT}"/modules/*; do
    [[ -d "$dir" ]] || continue
    mid=$(basename "$dir")
    [[ "$mid" == "core" || "$mid" == "updates" ]] && continue
    if [[ -n "${MODULE_UPLOAD:-}" && "$mid" == "${MODULE_UPLOAD}" ]]; then
      continue
    fi
    if ! printf '%s\n' "$REMOTE_MODS" | grep -qx "modules/${mid}" && ! printf '%s\n' "$REMOTE_MODS" | grep -qx "${mid}"; then
      MOD_EXCLUDES="${MOD_EXCLUDES}  -X modules/${mid} -X modules/${mid}/** \\
"
    fi
  done
fi
cat > "$SCRIPT" << LFTP
${TLS_OPTS}
set net:timeout 60
set net:max-retries 3
set ftp:passive-mode true
set mirror:parallel-transfer-count 4
set xfer:clobber yes
open -u ${USER},${PASS} ftp://${HOST}
lcd ${ROOT}
cd /
${PURGE}
mirror -R --only-newer --verbose=1 \\
  -X .git -X .git/** \\
  -X .github -X .github/** \\
  -X dist -X dist/** \\
  -X var -X var/** \\
  -X log -X log/** \\
  -X .tmp -X .tmp/** \\
  -X .cursor -X .cursor/** \\
  -X .DS_Store \\
  -X .venv -X .venv/** \\
  -X workers/.venv -X workers/.venv/** \\
  -X workers/plugins/whisper/.venv -X workers/plugins/whisper/.venv/** \\
  -X workers/plugins/video/.venv -X workers/plugins/video/.venv/** \\
  -X workers/plugins/diarize/models -X workers/plugins/diarize/models/** \\
  -X workers/__pycache__ -X workers/__pycache__/** \\
  -X workers/plugins/diarize/__pycache__ -X workers/plugins/diarize/__pycache__/** \\
  -X workers/plugins/diarize/var -X workers/plugins/diarize/var/** \\
  -X workers/plugins/diarize/logs -X workers/plugins/diarize/logs/** \\
  -X cfg/config.ini \\
  -X cfg/updates.ini \\
  -X cfg/updates.state.json \\
  -X cfg/secret.key \\
  -X 'cfg/modules/*.ini' \\
  -X assets/uploads -X assets/uploads/** \\
  -X UserFiles -X UserFiles/** \\
  -X themes/likespa -X themes/likespa/** \\
  -X themes/balance -X themes/balance/** \\
  -X modules/fp_berd -X modules/fp_berd/** \\
  -X modules/likespa -X modules/likespa/** \\
${MOD_EXCLUDES}  -X workers/var -X workers/var/** \\
  -X workers/host.local.json \\
  -X 'workers/plugins/*/configs/local.json' \\
  . .
echo --- remote VERSION ---
cat VERSION
cls -l modules/notify/module.json
cls -l modules/mail/module.json
bye
LFTP
lftp -f "$SCRIPT"
echo FTP_MIRROR_OK
