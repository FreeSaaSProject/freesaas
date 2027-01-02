# FreeSaaS edge workers

Modular host for **Mac and Windows**: shared **core** (supervisor, dashboard, install, autostart) + **plugins** under `workers/plugins/`.

**Canonical agent / ops runbook:** [`docs/agents/workers.md`](../docs/agents/workers.md)  
Also: [audioloader](../modules/audio/docs/audioloader.md) · [asr_dia](../modules/audio_diarize/docs/agent.md) · [egisz](../modules/egisz/docs/agent.md) · [timetrack](../modules/timetrack/docs/agent.md) · [ai-employees](../modules/ai_employees/docs/agent.md) (agent_host)

```bash
# from repo root (macOS / Linux)
python3 -m venv workers/.venv
workers/.venv/bin/pip install -r workers/core/requirements.txt
cp workers/host.example.json workers/host.local.json
# enable plugins in host.local.json, then:
PYTHONPATH=. python3 -m workers.core install
./workers/bin/freesaas-workers autostart on   # durable: LaunchAgent (macOS)
# manual session: ./workers/bin/freesaas-workers dashboard --open
```

Windows: `workers\bin\freesaas-workers.cmd install` then `autostart on` (Task Scheduler **FreeSaaSWorkers**). Dashboard is **localhost-only** — open `http://127.0.0.1:8766/` in a browser on that PC (AnyDesk/RDP OK; Tailscale IP → 403). Processes started over SSH often die with the session; prefer autostart / `schtasks /Run /TN FreeSaaSWorkers`.

Or: `./workers/bin/freesaas-workers doctor`

| Plugin | Role | Typical OS |
|--------|------|------------|
| `whisper` | Cabin ASR claim/result/stem | Mac (Windows later) |
| `diarize` | CAM++ **embed-only** voice vectorizer (samples → profiles) | Mac |
| `asr_dia` | Dia-first speakers+text (Nemotron3 → ASR → CAM++ ID) when shift profiles ready — [asr_dia.md](../modules/audio_diarize/docs/agent.md) | Mac |
| `video` | YOLO cameras | Mac (Windows later) |
| `audioloader` | Badge USB → FTP → ingest | Windows (Mac volumes later) |
| `freesaas` | Local FreeSaaS supervise + standby-sync + doctor/update (opt-in) | Mac / Windows PC |
| `agent_host` | Hermes bridge: status probe + push tasks / provision (opt-in) — [workers.md](../docs/agents/workers.md) § 12b | Mac |
| `timetrack_cursor` | Cursor hooks + title poller → `/agent/timetrack/ingest` — [timetrack.md](../modules/timetrack/docs/agent.md) | Mac |
| `messages_max` | MAX client for the messages hub — [messages.md](../modules/messages/docs/agent.md) | Mac |
| `messages_telegram` | Personal Telegram client (TDLib) for the messages hub — [messages.md](../modules/messages/docs/agent.md) | Mac |
| `messages_whatsapp` | Personal WhatsApp Web client for the messages hub — [messages.md](../modules/messages/docs/agent.md) | Mac |
| `messages_instagram` | Personal Instagram Direct client for the messages hub — [messages.md](../modules/messages/docs/agent.md) | Mac |
| `egisz` | EGISZ / N3 IEMK SOAP after OpenVPN (opt-in, disableable) — [egisz.md](../modules/egisz/docs/agent.md) | Mac / VPS |
| `llm` | Embeddings for `memory` (search by meaning in personal chats), own Ollama — [README](plugins/llm/README.md) | Mac |

Enable only what the host needs in `host.local.json` → `enabled_plugins` (heavy plugins hold RAM). Full install, gateway push, notify, and per-plugin setup live in the runbook above.
