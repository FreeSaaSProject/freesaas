# FreeSaaS edge workers (modular host)

Canonical runbook for agents deploying edge plugins on **Mac or Windows**: cabin **whisper** / **diarize** / **asr_dia**, **video** (YOLO), **audioloader**, local **freesaas** stack, **agent_host** (Hermes), **timetrack_cursor**, **egisz** (N3 over OpenVPN). Code: [`workers/`](../../workers/) — shared **core** + **plugins**. Short index: [`workers/README.md`](../../workers/README.md).

Most plugins dial **out** to FreeSaaS (no inbound ports to the edge host). Exceptions: `whisper` (and related ASR push) in optional **push mode** opens one inbound HTTPS port (§ 6.1); host **gateway** (§ 12) for FreeSaaS→edge push (`agent_host`, asr jobs, …). Plugin `freesaas` instead drives a **local** FreeSaaS tree via PHP CLI. Local UI/API is **localhost only**.

Related product docs: [video.md](../../modules/video/docs/agent.md), [video-label.md](../../modules/video_label/docs/agent.md), [audio_pipeline.md](../../modules/audio_pipeline/docs/agent.md), [asr.md](../../modules/asr/docs/agent.md), [asr_dia.md](../../modules/audio_diarize/docs/agent.md), [audioloader.md](../../modules/audio/docs/audioloader.md), [standby.md](../../modules/backups/docs/standby.md), [backups.md](../../modules/backups/docs/agent.md), [ai-employees.md](../../modules/ai_employees/docs/agent.md), [timetrack.md](../../modules/timetrack/docs/agent.md), [egisz.md](../../modules/egisz/docs/agent.md).

| Plugin | Role | Typical OS (MVP) |
|--------|------|------------------|
| `video` | YOLO cameras | Mac |
| `whisper` | Cabin ASR claim/result/stem (no post-ASR file diarize) | Mac |
| `diarize` | WeSpeaker CAM++ **embed-only** vectorizer (voice samples → profiles) | Mac |
| `asr_dia` | Dia-first ASR-DIA (speech-swift Nemotron3 → ASR → CAM++ ID) when shift profiles ready; enrollment via record UI — [asr_dia.md](../../modules/audio_diarize/docs/agent.md) | Mac |
| `audioloader` | Badge USB → MP3 → FTP inbox → ingest GET | Windows |
| `web` | Internet search and page reading for `websearch` / `factcheck` (push only, answers in the same request) | Mac (window search needs a logged-in desktop) |
| `freesaas` | Local FreeSaaS supervise + standby-sync + doctor/update (opt-in) | Mac / Windows PC |
| `agent_host` | Hermes bridge: status probe + push tasks / employee provision via gateway (§ 12b, opt-in) — [ai-employees.md](../../modules/ai_employees/docs/agent.md) | Mac |
| `timetrack_cursor` | Cursor hooks + title poller → `POST /agent/timetrack/ingest` (opt-in) — [timetrack.md](../../modules/timetrack/docs/agent.md) | Mac |
| `messages_max` | MAX client for the messages hub; FreeSaaS pushes sends to `/v1/messages/jobs`; personal messages at once, groups in a two-minute batch — [messages.md](../../modules/messages/docs/agent.md) | Mac |
| `messages_telegram` | Personal Telegram Web, or TDLib when `transport=tdlib`; service `messages_telegram` on port 18485 — [messages.md](../../modules/messages/docs/agent.md) | Mac |
| `messages_whatsapp` | Personal WhatsApp Web; service `messages_whatsapp` on port 18486 — [messages.md](../../modules/messages/docs/agent.md) | Mac |
| `messages_instagram` | Personal Instagram Direct; service `messages_instagram` on port 18487 — [messages.md](../../modules/messages/docs/agent.md) | Mac |
| `egisz` | EGISZ / N3 IEMK SOAP via PHP after OpenVPN split-tunnel (opt-in; omit or `worker_enabled=0` to disable) — [egisz.md](../../modules/egisz/docs/agent.md) | Mac / VPS |
| `llm` | Embeddings for `memory` (push only, answers in the same request; own `ollama serve` on 127.0.0.1:11435; key scope `llm.jobs`) — [README](../../workers/plugins/llm/README.md) | Mac |

Enable only plugins the host needs (`host.local.json` → `enabled_plugins`); unused heavy ones still hold RAM.

**Roadmap (not MVP):** Mac `/Volumes` adapter for `audioloader`; `whisper` / `video` on Windows (CUDA/CPU notes + win autostart already shared).

---

## Layout

```
workers/
  host.example.json          → copy to host.local.json
  core/                      # supervisor, dashboard, install, CLI, autostart, gateway
  plugins/
    video/                   # YOLO + ffmpeg + optional camera VPN
    whisper/                 # claim → whisper.cpp → result → stem
    diarize/                 # CAM++ embed-only vectorizer (Mac)
    asr_dia/                 # ASR-DIA: Nemotron3 → ASR → CAM++ (when profiles ready)
    audioloader/             # badge USB → FTP → GET /audio/jobs/ingest
    freesaas/                # PC local stack + standby orchestrator (opt-in)
    agent_host/              # Hermes status + push tasks / provision (opt-in)
    timetrack_cursor/        # Cursor hooks + titles → timetrack ingest (opt-in, Mac)
    egisz/                   # N3 SOAP after OpenVPN (opt-in)
    llm/                     # embeddings for memory (opt-in, Mac)
  bin/freesaas-workers       # Unix
  bin/freesaas-workers.cmd   # Windows
  var/run/  var/log/         # pidfiles + captured stdout
```

CLI (from **repo root**, `PYTHONPATH=.` or use the bin wrapper):

```bash
./workers/bin/freesaas-workers install|doctor|download-models|start|stop|status|logs|dashboard
# Windows:
workers\bin\freesaas-workers.cmd install
# equivalent:
PYTHONPATH=. python3 -m workers.core …
```

---

## 1. Prefight — FreeSaaS

Pick plugins from the instance stack:

| Need | Enable modules | Token / config |
|------|----------------|----------------|
| Video / YOLO | `video` (+ optional `video_label`) | `video.worker_token` → header `X-Video-Token`. UI `/video/settings` or `POST /agent/video/setup` (`new_token`) |
| Cabin ASR | `asr`, `audio`, `audio_dicts`, `audio_pipeline` (risk ack if alpha/beta) | `[asr] worker_token` → `X-Audio-Token`. UI `/audio/settings` |
| Badge loader | `audio` + `audio_pipeline` (+ ASR stack to recognize) | Same audio token; FTP/`audio_inbox` on `/audio/settings`; paste **Ingest URL** into audioloader `post_upload_webhook_url` (or set `server`+`worker_token`) |

Never paste tokens into chat logs. Copy once into edge `plugins/<id>/configs/local.json`.

Smoke (server-side) before starting edge clients:

```bash
# Video
curl -sS -H "X-Video-Token: $VIDEO_TOKEN" -X POST "$HOST/video/worker/hello" \
  -H 'Content-Type: application/json' \
  -d '{"worker_key":"mac","hostname":"test","meta":{}}'

# Whisper
curl -sS -H "X-Audio-Token: $AUDIO_TOKEN" "$HOST/audio/asr/claim"
curl -sS -X POST -H "X-Audio-Token: $AUDIO_TOKEN" "$HOST/audio/jobs/stem"
```

Health: `php bin/freesaas.php health --module=video` / `--module=asr` / `--module=audio_pipeline`.

---

## 2. Prefight — edge host

| Need | Notes |
|------|--------|
| OS | Mac for video/whisper today; **Windows** for `audioloader` (USB badges) |
| Disk for models | YOLO `.pt`; whisper ggml tens of GB (Mac ASR) |
| Toolchain | Mac: Xcode CLT / Homebrew `ffmpeg`. Win: FFmpeg on PATH; optional **LAME** (`lame.exe`) for AudioLoader — not vendored ([`THIRD_PARTY.md`](../../workers/plugins/audioloader/THIRD_PARTY.md)) |
| Python 3.9+ | `python3 --version` / `py -3` |
| Outbound HTTPS | FreeSaaS + (whisper) HTTP file host; FTP to audio inbox for audioloader |
| whisper.cpp (if whisper) | Build `whisper-server`; models under `$WHISPER_CPP_DIR/models/` |

---

## 3. Install host

```bash
# Clone or rsync FreeSaaS; work from repo root
cd /path/to/freesaas
cp workers/host.example.json workers/host.local.json
# Edit enabled_plugins: ["video"], ["whisper"], ["audioloader"], or combinations
# Edit shared.server to the FreeSaaS base URL (no trailing slash)
# Set locale (see below) to match the FreeSaaS instance language

./workers/bin/freesaas-workers install
# Windows: workers\bin\freesaas-workers.cmd install
# creates workers/.venv, pip (core + enabled plugins), copies plugin configs/example → local.json,
# attempts model download where url/source allows, runs doctor
```

### Locale + ASR language (agent must set)

Two separate knobs:

| Knob | Where | Meaning |
|------|--------|---------|
| `locale` | `host.local.json` | Dashboard chrome + worker **log** language (`ru`\|`en`) |
| `whisper.form_params.language` | `plugins/whisper/configs/local.json` | Whisper.cpp **ASR** speech language |

**How to choose defaults for an instance:**

| FreeSaaS stand / UI | `locale` | ASR `language` |
|---------------------|----------|----------------|
| likespa.ru / demoru / Russian UI | `ru` | `ru` |
| demoen / English UI | `en` | `en` |
| Unknown | ask operator; example files use `ru` | same as UI unless operator wants otherwise |

Both are editable later from the dashboard header (UI + ASR selects). Changing ASR restarts the whisper plugin. Changing UI locale reloads the page; restart plugins to refresh log language.

Then edit secrets (**chmod 600**):

| File | Fields |
|------|--------|
| `workers/host.local.json` | `enabled_plugins`, `locale`, `dashboard.port`, `shared.server` / `tls`, optional `notify` (Max and/or Telegram ops alerts) |
| `workers/plugins/video/configs/local.json` | `server`, `worker_token`, `worker_key`, `models.*`, `ffmpeg.bin`, optional `tunnel.*`, `agent_token` |
| `workers/plugins/whisper/configs/local.json` | `server`, `ftp_server`, `worker_token`, `tls.*`, `whisper.form_params.language`, `analytics.stem_timeout_sec` (default 90); legacy `max.*` still read as notify fallback |

### Ops notify (Max / Telegram)

Optional alerts from the whisper plugin (server down, recognition summary, novad fallback). **Off by default** on new hosts (`notify.enabled=false`).

Configure in `host.local.json` → `notify` or the dashboard **Notifications** card (master switch, per-event flags, Max and/or Telegram channels). Saving from the dashboard restarts whisper so the worker reloads settings.

```json
"notify": {
  "enabled": true,
  "events": { "whisper_down": true, "recognition_summary": true, "novad_fallback": true },
  "channels": {
    "max": { "enabled": true, "token": "…", "chat_id": "…" },
    "telegram": { "enabled": false, "bot_token": "…", "chat_id": "…" }
  }
}
```

`install` migrates legacy `plugins/whisper/configs/local.json` → `max{}` into `notify.channels.max` when the host channel is empty. Both channels can be on at once.

`edit_last` (default **true**): soft events `recognition_summary` / `novad_fallback` **edit** the previous message in that chat (Max `PUT /messages`, Telegram `editMessageText`) instead of flooding. `whisper_down` always sends a new message. Last message ids live in `workers/var/notify_state.json`.

Whisper launcher:

```bash
cd workers/plugins/whisper
cp start_whisper_server.example.sh start_whisper_server.sh
chmod +x start_whisper_server.sh
export WHISPER_CPP_DIR="$HOME/whisper.cpp"   # build + models live here
./start_whisper_server.sh                    # health: http://127.0.0.1:17871/health
```

Re-run checks:

```bash
./workers/bin/freesaas-workers doctor
./workers/bin/freesaas-workers download-models
```

### Doctor checklist (interpret fails)

| Check | Fix |
|-------|-----|
| `venv` missing | `install` |
| `ffmpeg` | `brew install ffmpeg` |
| `*.token` CHANGE_ME | paste token into plugin `local.json` |
| `*.server` example.tld | set real FreeSaaS URL |
| `whisper.start_script` | copy example → `start_whisper_server.sh` |
| `whisper.depends.whisper-server` | build whisper.cpp; `WHISPER_CPP_DIR` |
| `video.model.*` ultralytics | first job downloads stock weights into `plugins/video/models/` |

---

## 4. Run & observe (replaces open Terminal)

```bash
./workers/bin/freesaas-workers start          # all enabled
./workers/bin/freesaas-workers start video   # one plugin
./workers/bin/freesaas-workers dashboard --open
```

Dashboard: `http://127.0.0.1:8766/` (localhost only).

| UI | Meaning |
|----|---------|
| Top bar | locale (RU/EN), ASR language (if whisper), host CPU/RAM, Start/Stop all |
| Plugins table | running, **CPU%**, **RSS MB**, **activity.phase + detail**, **stale** if no status heartbeat past idle+90s |
| Live log | tail of `workers/var/log/<plugin>.log` (stdout/stderr of supervised process) |
| Plugin widgets | video: VPN / cameras / jobs; whisper: server health / pending / ASR + requested/processed; diarize: mode + requested/processed |

Idle whisper: between claims the client sleeps `loop.sleep_seconds_idle` (default 180) with **heartbeat** every ~15s (`activity` countdown). A multi-minute gap in the log after “waiting Ns” is normal. Stem uses `analytics.stem_timeout_sec` (default **90**, not 600) so a dead host fails fast; inference uses `whisper.inference_timeout_sec` (default 1800).

### Agent observability (no HTML scraping)

```bash
# Structured status (activity + metrics)
./workers/bin/freesaas-workers status
./workers/bin/freesaas-workers status whisper

# Tail like an open terminal
./workers/bin/freesaas-workers logs whisper -f
./workers/bin/freesaas-workers logs video --tail 100

# Same via dashboard HTTP (dashboard must be running)
curl -sS 'http://127.0.0.1:8766/api/status'
curl -sS 'http://127.0.0.1:8766/api/status?plugin=whisper'
curl -sS 'http://127.0.0.1:8766/api/logs?plugin=whisper&tail=200'
```

`activity.phase` examples: `idle`, `claim`, `download`, `transcribe`, `infer`, `train`, `stem`, `hello`, `error`.

---

## 5. Plugin: video

Endpoints: `POST /video/worker/hello`, `GET …/claim`, `POST …/result`, `GET …/file`, optional `…/frame`, `…/dataset-ingest`. Header **`X-Video-Token`**.

Job types: `infer_image`, `infer_batch`, `monitor_tick`, `capture_frame`, `on_demand`, `train`, `train_session_tick`.

**Poll politeness (shared hosting):** `loop.sleep_seconds_idle≥60`, `hello_every_sec≥120–180`. Keep `live.push_enabled=false` on prod.

**Push mode** (`modes.push`, host with a public IP — § 14): FreeSaaS sends jobs to `/v1/video/jobs` (Cron `video.push_dispatch`, plus right after an on-demand / labeling / train enqueue), pulls `/v1/video/results` and acks; trained weights are fetched separately (`/v1/video/results/file`) instead of base64 in JSON. `/v1/video/frame` returns a fresh annotated frame for `/video/cameras/{id}/live` (1 s cache). With `modes.pull=false` the plugin skips `hello`/`claim` entirely; presence comes from the push status. Server switches: `/video/settings` → Job delivery (`dispatch_pull_enabled` / `dispatch_push_enabled`). Store: `plugins/video/var/push/`.

**Local webcam (Mac FaceTime / USB):** camera `rtsp_url` = `avfoundation:0` (or device name). Same worker path as RTSP. List: `ffmpeg -f avfoundation -list_devices true -i ""`. Windows: `dshow:Camera Name`. See [video.md](../../modules/video/docs/agent.md) § Camera source.

**Camera VPN (optional):** `plugins/video/scripts/camera_vpn_*.sh` + `~/video-tunnel/vpn.env` (`VPN_NAME`, `CAMERA_HOST` — required, optional `VPN_PUBLIC_IP` = exit address of the VPN for the full-tunnel check, …). Prefer camera-only route — **not** full-tunnel. Dashboard shows **FULL TUNNEL** when default if is `ppp*`.

**Dataset collect:** prefer local collect then one zip upload:

```bash
cd workers/plugins/video
../../.venv/bin/python dataset_collect.py -c configs/local.json rtsp \
  --slug pool_a --rtsp 'rtsp://…' --interval 2 --target-class-id 0 --classes 'staff,guest'
../../.venv/bin/python dataset_collect.py -c configs/local.json upload --slug pool_a --project-id 3
```

**License:** Ultralytics is AGPL — see root `THIRD_PARTY.md`. Commercial FreeSaaS license does not cover Ultralytics.

---

## 6. Plugin: whisper

Endpoints: `GET /audio/asr/claim`, `POST /audio/asr/result`, `POST /audio/jobs/stem`. Header **`X-Audio-Token`**. Audio bytes from `{ftp_server}{FILENAME}` (no token).

Result ack: HTTP 2xx **and** first body line JSON `true`. Failures keep `plugins/whisper/var/pending_results/` and retry without re-Whisper.

Idle: up to `analytics.max_runs_per_idle` stem runs (`day=today`); HTTP **202** = queued; **409** = lock busy.

Not part of `/cron/tick`. In pull mode the messenger voice queue (`/asr/voice-transcribe/*`) is a **different** client (same token family); in push mode voice rides `/v1/asr/*` (§ 6.1).

### 6.1 Push mode

With `modes.push` the whisper plugin takes jobs from the host gateway (§ 14) on `/v1/asr/*` instead of polling. FreeSaaS Cron `audio_pipeline.asr_push` (every `asr_push_every_min`, default 2 min) sends jobs, collects results and acks them; results stay in `plugins/whisper/var/push/queue.db` until acked; audio is deleted right after recognition. Pull and push may run together — server-side leases prevent double dispatch ([audio_pipeline.md](../../modules/audio_pipeline/docs/agent.md) § Dispatch channels).

Jobs carry `job_id` + `file_name` and optionally `source_url` (FreeSaaS `audio.asr_source_base_url`); without it the plugin downloads `{ftp_server}{file_name}` (`file_name` must start with `/`). If whisper-server dies the plugin stops accepting (`free_slots=0`), keeps serving results/acks and retries the server every 2 min.

Messenger voice (bot → `asr` voice queue) uses the same push channel: FreeSaaS sends those jobs first, as `file_name = /voice/<job_id>.<ext>` with `source_url` pointing to `/asr/voice-transcribe/file?job_id&job_token`, and kicks a sync right after the bot enqueues (no cron wait). No plugin change or extra config — only `app.base_url` on FreeSaaS ([asr.md](../../modules/asr/docs/agent.md)).

| `push.*` key (plugin) | Default | Notes |
|--------------|---------|-------|
| `capacity` / `max_unacked` | `50` / `2000` | Queue depth; stops accepting when results pile up unacked |
| `max_attempts` / `retry_delay_sec` | `5` / `120` | Download/transient retries before reporting `failed` |

Port, TLS cert, secrets and `allowed_ips` are host-level (`gateway{}`), not plugin keys.

Tests: `python3 -m unittest tests/test_push.py` (from the plugin dir).

---

## 7. Troubleshooting

| Symptom | Check |
|---------|--------|
| 401 / 503 claim | Token mismatch; regenerate UI → update `local.json` |
| TLS errors | `tls.verify` / `verify_ssl`; private CA → `tls.ca_bundle` |
| Plugin exits immediately | `logs <id>`; missing config; import error |
| No video jobs | Worker hello? Schedule? `POST /agent/video/enqueue` |
| Whisper exit 2 | whisper-server down — health URL; `restart` start script |
| FULL TUNNEL | VPN Down; uncheck “Send all traffic”; camera host route only |
| Claim always `None` (audio) | No rows `DT_TRANSCRIBED < 1`; ingest |
| Download 404 (audio) | `ftp_server` base vs `FILENAME` prefix |
| Push: `pin_mismatch` | Cert regenerated (`gateway init --force`) — paste new pin (`gateway pin`) on `/edge-hosts` |
| Push: `curl 7/28` on Test | Port forward / DHCP reservation / hosting blocks outbound port / dashboard (gateway) not running |
| Push: `asr_service_down` / `video_service_down` | Gateway up, plugin down or `modes.push` off — `status <plugin>`, restart |
| Push: `unauthorized` | Secret / key_id mismatch, clock skew >300 s, or IP banned after bad signatures (restart dashboard to clear) |
| High CPU / OOM | `status` RSS; stop other plugin; smaller YOLO / whisper model |
| Dashboard 403 | Must use 127.0.0.1, not LAN IP; POST `/action` needs CSRF from the page (`X-CSRF-Token`) + local Origin/Host |

Always start with: `status <plugin>` + `logs <plugin> --tail 80`.

---

## 8. Adding a plugin

1. `workers/plugins/<id>/` with `plugin.json`, `worker.py` (own process), `requirements.txt`, `configs/example.json`.
2. Optional `dashboard.py`: `snapshot(ctx)`, `render_html(snap, ctx)`, `handle_action(name, payload, ctx)`.
3. Worker writes `logs/status.json` via `workers.core.status` including **`activity`** (`phase`, `detail`, `started_at`); print important lines to stdout (supervisor captures → `var/log/<id>.log`).
4. Declare `models[]` for `download-models`.
5. Add `<id>` to `host.local.json` → `enabled_plugins`.
6. Document a section in this file.

`plugins/llm/` is a small complete example: push only, one operation, tests without a real model.

---

## 9. Secrets

- Gitignore: `host.local.json`, `plugins/*/configs/local.json`, `var/log/*`, models, `.venv`.
- Do not echo tokens in agent transcripts; refer to field names only.
- Rotating a token on FreeSaaS invalidates Mac until `local.json` is updated.

---

## 10. Autostart (login)

**macOS:** LaunchAgent `ru.freesaas.workers` runs `bin/freesaas-workers-boot.sh`: one-shot `start` of enabled plugins (skips intentional pauses), then keep **dashboard** in foreground (`KeepAlive`). If the dashboard port is already taken, boot **waits passively** — it does not re-`start` plugins every 45s (that used to undo Stop).

**Windows:** Task Scheduler task `FreeSaaSWorkers` runs `bin/freesaas-workers-boot.cmd` (same idea: `start` then `dashboard`).

**Stop vs pause:** dashboard/CLI **Stop** writes `var/run/<plugin>.paused` and kills the process. Host boot will not revive a paused plugin; **Start** (or `restart`) clears the marker. Status JSON includes `paused: true`.

**FreeSaaS HTTP backoff** (whisper + video): on connect timeout / refuse / 403 / 429 / 5xx the worker stops calling the host and waits **3m → 5m → 10m → 30m → 1h → 2h** (cap). Success resets the ladder. Activity phase `backoff`.

```bash
./workers/bin/freesaas-workers autostart status
./workers/bin/freesaas-workers autostart on    # install + load LaunchAgent / schtasks
./workers/bin/freesaas-workers autostart off
```

Same toggle in the dashboard **Autostart** card. State also stored in `host.local.json` → `autostart.enabled`. Logs: `var/log/boot.log` (+ `launchd.*.log` on Mac).

---

## 11. Plugin `audioloader` (badge loader)

Thin product pointer: [audioloader.md](../../modules/audio/docs/audioloader.md). Contract: drop MP3 into FreeSaaS audio inbox (FTP/`audio_inbox`) → `GET /audio/jobs/ingest?token=…` (copy-paste on `/audio/settings`).

```bash
# host.local.json → enabled_plugins includes "audioloader"
./workers/bin/freesaas-workers install
# edit plugins/audioloader/configs/local.json (ftp + server/token or post_upload_webhook_url)
./workers/bin/freesaas-workers start audioloader
./workers/bin/freesaas-workers status audioloader
# optional desktop UI:
PYTHONPATH=. python workers/plugins/audioloader/worker.py --gui
```

LAME is an **external** dependency (subprocess); do not commit `lame.exe`. FFmpeg required for Speechmate/CHINA3.

---

## 12. Plugin `freesaas` (local PC / warm standby)

**Opt-in.** Not in `host.example.json` `enabled_plugins` by default. Thin orchestrator for a FreeSaaS tree on the same machine: schedule `backups standby-sync`, `cron tick`, `doctor`, optional `update apply`, local `/health` probe, dashboard promote/demote (`app.standby`). Does **not** reimplement CDC/tar — calls `php bin/freesaas.php`.

Bring-up: [standby.md](../../modules/backups/docs/standby.md) (empty DB → `bootstrap-from-backup` → `app.standby=passive`), then:

```bash
# host.local.json → enabled_plugins includes "freesaas"
cp workers/plugins/freesaas/configs/example.json workers/plugins/freesaas/configs/local.json
# local_base_url = LAN URL of this PC; freesaas_root empty = repo root (parent of workers/)
# Windows: set php_bin to full path (e.g. C:/php/php.exe)
./workers/bin/freesaas-workers install          # Windows: workers\bin\freesaas-workers.cmd install
./workers/bin/freesaas-workers start freesaas
./workers/bin/freesaas-workers autostart on    # login agent: LaunchAgent (macOS) or Task Scheduler FreeSaaSWorkers (Windows)
./workers/bin/freesaas-workers status freesaas
```

### Dashboard (localhost only)

UI binds **127.0.0.1:8766** and rejects non-loopback clients (403). Open in a browser **on that machine** (AnyDesk/RDP OK): `http://127.0.0.1:8766/`. Tailscale/LAN IP will not work by design.

| OS | Keep plugins + dashboard after login |
|----|--------------------------------------|
| macOS | `autostart on` → LaunchAgent `ru.freesaas.workers` (boot script → `start` + `dashboard`) |
| Windows | `autostart on` → Task Scheduler **FreeSaaSWorkers** runs `freesaas-workers-boot.ps1` hidden (no CMD window); dashboard via `pythonw` so closing consoles does not kill it |

Do **not** rely on `dashboard` started over SSH/WinRM or from a visible `cmd` window: closing that window (or the remote session) kills the process. Prefer `autostart on` (or `schtasks /Run /TN FreeSaaSWorkers` once).

**Windows web stack (php-cgi + Caddy):** template [`workers/plugins/freesaas/scripts/start_freesaas_stack.ps1`](../../workers/plugins/freesaas/scripts/start_freesaas_stack.ps1) (optional copy → `var/start_freesaas_stack.ps1` for path tweaks). Register tasks once: `powershell -File workers/plugins/freesaas/scripts/register_stack_watchdog.ps1` → **FreeSaaSStack** (logon) + **FreeSaaSStackWatchdog** (every 5 min). Plugin `freesaas` also runs that script when `/health` fails (`heal_stack`, default on; rate-limit `heal_stack_every_sec`). Start php-cgi via `Win32_Process.Create` — not a long-lived `cmd` that `taskkill`s php-cgi/caddy (those wrappers leave the stack dead after the session ends).

**Windows `update check/apply` SSL:** if check fails with `unable to get local issuer certificate`, set `curl.cainfo` / `openssl.cafile` in `php.ini` to a CA bundle (e.g. [cacert.pem](https://curl.se/ca/cacert.pem) under `C:\php\extras\ssl\`). After apply, if many `conflicts` (light restore / local patches), `php bin/freesaas.php update resolve --take=ours --all` takes upstream.

Dashboard actions: Sync now, Doctor, Cron tick, Update (confirm), Promote active / Demote passive (confirm → edits `cfg/config.ini`). Autostart checkbox copy is OS-specific (macOS LaunchAgent vs Windows Task Scheduler).

Insurance without the plugin: PHP cron `backups.standby_sync` every 15 min on standby hosts (see [standby.md](../../modules/backups/docs/standby.md)).

---

## 12b. Plugin `agent_host` (Hermes status)

**Opt-in.** Two jobs for an external [Hermes Agent](https://github.com/NousResearch/hermes-agent) install (for example a FreeSaaS digital employee, see [ai-employees.md](../../modules/ai_employees/docs/agent.md)):

1. **Status.** On a timer it runs `hermes status` (and, unless push is enabled, `hermes mcp test <server>`, one MCP connect to FreeSaaS) with `HERMES_HOME` set and writes `logs/status.json`. With `push.enabled` the timer stays local; the MCP check runs only on the dashboard **Probe now** button.
2. **Push receiver** (`push.enabled`, service `agent`, local API `127.0.0.1:18480` behind the gateway `/v1/agent/*`, § 14). FreeSaaS sends a task when something needs the employee (manager chat, event, manager answer); the plugin hands it to Hermes. **Passive: it never polls FreeSaaS**, holds no FreeSaaS token and makes no LLM calls. The employee reports back by itself with the MCP tool `ai_employees__tasks__complete` (lease id is in the prompt).

| Endpoint (`/v1/agent/…`) | |
|--------------------------|--|
| `GET /status` | enabled, transport, free slots, employees served, counts, last task |
| `POST /tasks` | `{v:1, employee:{id,uid,name}, task:{id,title,source,priority,lease_id,lease_expires_at}, prompt}` → `{ok, accepted, reason?}` (`duplicate`, `busy`, `employee_unknown`, `disabled`, `route_missing`, `secret_missing`, `route_unknown`, `hermes_unreachable`, `hermes_missing`…). Domain refusals are HTTP 200 with `accepted:false`; FreeSaaS then returns the task to its queue |
| `POST /tasks/cancel` | `{employee_uid, task_id}` — stops a `cli` run (a webhook turn cannot be recalled) |

Transports (`push.transport`):

- `webhook` (default): POST to Hermes' **local webhook platform**, so the turn runs inside the Hermes gateway and its session/context accumulates there. Hermes answers 202 at once. Signature: `X-Webhook-Timestamp` + `X-Webhook-Signature-V2` = hex HMAC-SHA256 of `"<timestamp>.<body>"` with the route secret. The URL must be `http://127.0.0.1:<port>`. Hermes side (`~/.hermes/config.yaml`; `WEBHOOK_ENABLED=true`, `WEBHOOK_PORT=8644` in `.env`; key names follow the Hermes docs — check them against your Hermes version):

```yaml
platforms:
  webhook:
    enabled: true
    extra:
      routes:
        freesaas-task:
          secret: "<same value as FREESAAS_HERMES_WEBHOOK_SECRET>"
          signature: generic
          prompt: "{prompt}"
          deliver: log
```

- `cli`: spawns `hermes --oneshot <prompt>` (`push.cli_args`; `-z/--oneshot` verified on Hermes v0.23.5, approvals are auto-bypassed, MCP tools are loaded) with the employee's `hermes_home`; the process is watched (`cli_timeout_sec`, default 1200) and **stall-killed** when there is no `--usage-file`/CPU progress for `cli_stall_sec` (default 300) — covers gateway orphan reclaim and stalled provider streams that leave a zombie oneshot holding the install slot. On any exit (ok / 429 / timeout / stall / signal) agent_host POSTs `tasks.usage_report` with `process_finished` so FreeSaaS abandons the lease. FreeSaaS push lease TTL is 20 min (`AiEmpWake::LEASE_TTL`); expired running leases are requeued by cron `ai_employees.sweep`. Hermes starts its own local gateway for the turn and lets it idle-exit after 10 min — that gateway keeps the FreeSaaS MCP connection, so `/llm/mcp` must answer an SSE `GET` with 405 (`llm` ≥ 1.0.12); an older server made the client reopen the stream every second.

If Hermes dies mid-task nobody reports; the FreeSaaS lease (60 min, `tasks.renew` extends it) expires and the sweep requeues it, then the task is pushed again (at most 5 deliveries without a result).

```bash
# host.local.json → enabled_plugins includes "agent_host"
cp workers/plugins/agent_host/configs/example.json workers/plugins/agent_host/configs/local.json
# hermes_bin, hermes_home (HERMES_HOME with the employee .env, 0600), mcp_server, probe_every_sec (>= 60)
# push: enabled=true, transport, employees{ "<uid>" | "*": {route, secret_env|secret_file, hermes_home} }
export FREESAAS_HERMES_WEBHOOK_SECRET=…   # env of the plugin process (or secret_file); not in the repo
./workers/bin/freesaas-workers restart agent_host   # new plugin.json (service agent) → gateway picks it up
# FreeSaaS /edge-hosts → host → tick service «agent» (digital employees) + enable host; Test

./workers/bin/freesaas-workers status agent_host
python3 workers/plugins/agent_host/worker.py --once   # one probe, JSON to stdout
```

Dashboard widget: FreeSaaS link (connected / tools / latency), gateway state, model, Hermes version, last check age, last error. **Probe now** only queues a probe; the worker performs it. Tokens are never written to status or logs (masked by `redact()`). Tests: `python3 -m unittest discover -s workers/plugins/agent_host/tests` (parsing, signing, dedupe, transports with no real Hermes).

## 13. Follow-ups

- Answers of a local chat model through the plugin `llm` (today only embeddings)
- Single shared worker token across plugins
- Mac volume adapter for `audioloader`; Whisper/YOLO plugins on Windows

---

## 14. Push gateway (FreeSaaS → host, all plugins)

One inbound HTTPS endpoint per machine, inside the dashboard process (LaunchAgent `ru.freesaas.workers` / Windows task keeps it alive — `autostart on` is required). FreeSaaS registers the machine once under **`/edge-hosts`** (address, key, pin, secret, services `asr` / `video` / `agent`). Plugins serve plain handlers on `127.0.0.1:<local_api_port>` (from `plugin.json`); the gateway does TLS, signature, scopes, bans and forwards.

```
FreeSaaS ──https://IP:18443/v1/<service>/…──▶ gateway (dashboard process)
                                              ├─ /v1/status        host + per-service status
                                              ├─ /v1/asr/*   ──▶ whisper 127.0.0.1:18471
                                              ├─ /v1/video/* ──▶ video   127.0.0.1:18474
                                              ├─ /v1/agent/* ──▶ agent_host 127.0.0.1:18480 ──▶ Hermes (local)
                                              └─ /v1/host/*        reserved (remote control, later)
```

**Network prerequisites:**

| Need | Why |
|------|-----|
| Static public IP (or stable DNS) | FreeSaaS stores `https://IP:port` per host |
| DHCP reservation for the host on the LAN router | Port forward targets a LAN IP; without it push silently stops after a lease change |
| Router port forward `<public port> → <host LAN IP>:18443` (TCP) | Only this port; dashboard stays on 127.0.0.1 |
| Outbound from the FreeSaaS server to that port | Shared hosting may block non-standard ports — «Test» on `/edge-hosts`; if blocked forward public 443 → 18443 |
| Default route not via VPN | Full-tunnel VPN sends replies into the tunnel; doctor check `gateway.default_route` |
| macOS must not sleep | Disable system sleep in Energy settings |
| Stable Wi‑Fi / prefer Ethernet | AP deauth or beacon loss drops inbound push; FreeSaaS then backs off the host |

**Unreachable alerts (FreeSaaS → staff bot):** on the first `EdgeHosts::noteFailure` after a healthy period (and again on recovery) core can enqueue `bots.send`. Configure on `/edge-hosts` → «Bot alerts» (`cfg/modules/core.ini`: `edge_notify_enabled`, `edge_notify_chat_id`, `edge_notify_platform`, `edge_notify_staff_ids`). Needs `bots` enabled + drain.

**Setup (new host):**

```bash
# host.local.json → gateway{} (see host.example.json); existing whisper push config:
./workers/bin/freesaas-workers gateway migrate   # moves whisper push{} secret/port/allowlist + cert
./workers/bin/freesaas-workers gateway init      # cert (reuses whisper cert → pin unchanged) + prints pin
# FreeSaaS /edge-hosts → Add host (name, https://PUBLIC_IP:18443, key owner, pin, services)
#   → secret shown once → gateway.clients[].secret; gateway.allowed_ips = FreeSaaS egress IP
./workers/bin/freesaas-workers autostart on
./workers/bin/freesaas-workers restart whisper   # plugins with modes.push open their local API
./workers/bin/freesaas-workers gateway selftest  # signed GET /v1/status → services up?
./workers/bin/freesaas-workers doctor            # gateway.* checks
# FreeSaaS: Test → enable host + services → tick Push in /audio/settings and /video/settings
```

Same via agent_token (no UI): `GET /agent/edge-hosts`; `POST /agent/edge-hosts` with `confirm=1&action=create|update|service|test|rotate|promote|delete` (`service=video&service_enabled=1`); video switches `POST /agent/video/settings` `dispatch_push_enabled=1` / `dispatch_pull_enabled=0`; ASR switches `POST /agent/audio_pipeline/asr-push/config`.

| `gateway.*` key | Default | Notes |
|--------------|---------|-------|
| `enabled` / `bind` / `port` | `false` / `0.0.0.0` / `18443` | |
| `clients[]` | — | `key_id`, `secret`, `secret_next`, `scopes`, `allowed_ips`. Header `X-FS-Key` selects the client; no header = first `owner` (pre-gateway FreeSaaS) |
| `scopes` | `["owner"]` | `owner` = all services; `<service>.jobs` (e.g. `asr.jobs`) = only status/jobs/results/ack/cancel of that service — for foreign instances later |
| `allowed_ips` | `[]` | Host-wide CIDR list; per-client list in `clients[].allowed_ips` |
| `tls_cert` / `tls_key` | `var/gateway/tls/*.pem` | Self-signed; FreeSaaS pins SPKI sha256 |
| `clock_skew_sec` | `300` | |

Signature: HMAC-SHA256 over method, path+query, `X-FS-Ts`, `X-FS-Nonce`, sha256(body) (`workers/core/gateway/signing.py` ⇔ `app/EdgeHostClient.php`); nonce replay cache; 5 bad requests → 15 min IP ban. Rotation: «New secret» → `secret_next` → restart → «Apply new secret» → move to `secret`.

Contract for plugins: `plugin.json` → `service`, `local_api_port`, `capabilities`, `billing_units` (declared for future metering), `remote_actions` (declared for future remote control). Job submits pass `workers/core/gateway/admission.py` (always allows now). Legacy root paths `/v1/jobs|results|results/ack|jobs/cancel` alias to `/v1/asr/*`, and `/v1/status` repeats asr fields at the top level for FreeSaaS that predates `/v1/asr/*`.

Tests: `python3 -m unittest workers/core/tests/test_gateway.py` (repo root).

---

## Shortcut

```bash
# macOS: start dashboard in this terminal (Ctrl+C stops it) and open browser
./workers/bin/freesaas-workers dashboard --open

# Prefer durable run after login:
./workers/bin/freesaas-workers autostart on
```

Windows: `workers\bin\freesaas-workers.cmd autostart on`, then browser on the PC → `http://127.0.0.1:8766/`.

Optional: macOS `.command` that `cd`s to the repo and runs `dashboard --open` for a manual session.

## 15. Plugin `messages_max` (MAX client)

Push service `messages` on local port `18484`. FreeSaaS calls `POST /v1/messages/jobs` `{op: send}` and reads `GET /v1/messages/status`. The worker posts to `/agent/messages/events` when a personal or bot message arrives, and every two minutes if a group had new messages. Channels, unknown types and muted chats are not forwarded.

`configs/local.json`: `base_url`, device token `fsmg_*`, `mode` = `live`, `allow_send` false until sending is allowed. Private CA: `ca_bundle`. Keep `verify_ssl` on. Playwright opens `web.max.ru` in a visible window for QR sign-in.

The live client reads the current `web.max.ru` binary frames (protocol 10, MessagePack, LZ4). After QR sign-in the Chromium window stays running. Personal and bot names come from a profile request after login; the login snapshot itself carries only ids.

Tests: `python3 workers/plugins/messages_max/tests/test_filter.py`, `test_group_batch.py`, `test_simulator.py`, and `node workers/plugins/messages_max/tests/test_codec.js`.

Telegram, WhatsApp, and Instagram use the same slot farm on ports 18485, 18486, and 18487. Each plugin has its own `configs/local.json`, device token, and profile. Tests: `python3 workers/plugins/messages_telegram/tests/test_farm.py`, `workers/plugins/messages_whatsapp/tests/test_farm.py`, and `workers/plugins/messages_instagram/tests/test_farm.py`.

Telegram Web needs Playwright Chromium, like WhatsApp. The first sign-in is a QR code on the host screen. TDLib remains available with `"transport": "tdlib"`: on the Mac, `brew install tdlib`, then confirm `/opt/homebrew/lib/libtdjson.dylib`. Create the key at [https://my.telegram.org](https://my.telegram.org) → **API development tools** and copy `api_id` and `api_hash` into `workers/plugins/messages_telegram/configs/local.json` together with `libtdjson`. The device token comes from `/messages/settings`. After a TDLib restart, sign in there with the phone, the code from the Telegram app, and the cloud password. Full steps: [messages.md](../../modules/messages/docs/agent.md).

---

## 16. Plugin `web` (search and pages)

Push only: `POST /v1/web/jobs` `{op: search|open|research}` answers in the same request; key scope `web.jobs`. Stores no pages and no queries in the log.

- Install: add `web` to `enabled_plugins`, `freesaas-workers install`, then `workers/.venv/bin/playwright install chromium`. Start only it: `freesaas-workers start web`. Restart the dashboard after changing `gateway.clients` (plugins keep running).
- `configs/local.json`: `respect_robots` (default on), `min_interval_sec` per site, `render` (browser for pages that need JavaScript).
- `browser_search: ["startpage","yandex","ddg","bing"]` (default empty): without an API key search sites are opened in an ordinary visible browser window with its own profile (`logs/search-profile`), no accounts, no disguise. Rules of these sites may restrict automated queries, so the owner turns it on. A captcha is never solved: the site is paused for 30 min and longer each time (`sites` in `/v1/web/status`), the next one is used, then Wikipedia. Good for light personal use (a burst of about ten questions already brings a captcha); for steady work set an API key.
- Network: public addresses and ports 80/443 only, checked on every redirect; the browser goes through the same guard (`netguard.py`).
- Tests: `python workers/plugins/web/tests/test_web.py`.
