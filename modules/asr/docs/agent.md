# ASR / speech recognition

Product module `asr`: Enable for voice transcription (bots / external Whisper). Core only. Soft bots. Does not pull audio/workweeks. Catalog maturity: `beta`.

## Enable

```bash
php bin/freesaas.php module enable asr --accept-risk --format=json
```

Or `[modules] asr=1` in `cfg/config.ini`.

Permissions: `asr.view`.

## Dependencies

- Requires: `core` >=0.3.0
- Soft: `bots` >=0.1.0

## Human UI

- No own rail menu — Whisper voice-queue worker endpoints for bots / external workers.
- Soft `bots`: voice-transcribe BotPlugin when bots enabled.
- Worker auth: `X-Audio-Token` (shared with audio pipeline), not staff session.
- Token UI: `/audio/settings` — auto-generate if missing, regenerate with confirm; plaintext shown once. Persists to `cfg/modules/asr.ini` `[asr] worker_token`.
- Cabin Mac worker (claim → whisper.cpp → result → stem): [workers.md](workers.md), code in `workers/plugins/whisper/`.

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops` (1 ops).

| Op | Method | Path |
|----|--------|------|
| `asr.voice.worker` | GET | `/asr/voice-transcribe/worker` |
| `asr.voice_queue` | GET | `/agent/asr/voice-queue` (agent_token; `?job=<id>`) — counts, newest jobs, `last_dispatch` (why push did/did not send), `base_url_set` |
| `asr.voice_queue_requeue` | POST | `/agent/asr/voice-queue/requeue` (agent_token; `confirm=1`, `job=<id>` or `all=1`) |
| `asr.voice_queue_purge` | POST | `/agent/asr/voice-queue/purge` (agent_token; `confirm=1`, `job=<id>` or `all=1`; `done=1` also clears history) — deletes jobs + media, no chat reply |

Max webhooks have no `update_id`; `bots` dedups `message_created` by message `mid`, so a redelivery (slow large-video download) does not enqueue the same file twice.

```bash
curl -sS -b jar.txt 'https://example/asr/voice-transcribe/worker?format=json'
```

## Voice queue delivery

Queue: `var/voice_transcribe/{pending,processing,done,audio}` (`VoiceTranscribeQueue`). Two consumers, atomic claim (rename) keeps them apart:

- **Push** (preferred, edge host behind gateway): `audio_pipeline` `AsrPushDispatcher` sends voice jobs **before** cabin records on `/v1/asr/jobs` (`file_name = /voice/<job_id>.<ext>`, `source_url = /asr/voice-transcribe/file?job_id&job_token`). EventBus `asr.voice.enqueued` kicks one sync right after the webhook response (no wait for the 2-min cron) and then keeps polling the worker for that result up to `[asr] voice_follow_sec` (default 150) so the transcript arrives in seconds. Needs `app.base_url` for cron-driven retries (CLI cron has no Host header; `last_dispatch.skipped = no_base_url`). Results are pulled with the cabin results, stored, then acked.
- **Pull** (external clients): `GET /asr/voice-transcribe/worker?action=next`, `POST …?action=submit {job_id, job_token, text, error}`.

Processing jobs the edge host no longer holds go back to pending on the next sync; `voice_processing_ttl_sec` (default 3 h) is only a safety net so long visit recordings are not restarted.

### Result contract (`bots.voice.transcription_result`)

| Key | Value |
|-----|-------|
| `job` | Queue job incl. extra from `enqueueFromPath` (`consumer_module`, `event_id`, …) and `message_date` / `duration` from the messenger |
| `text` | Plain transcript (cue prefixes stripped) |
| `text_raw` | Whisper lines `[mm:ss->mm:ss] …` — same format as `base_records.TRANSCRIPTION` |
| `playtime` | Seconds (from worker) or null |
| `audio_path` | Absolute path while the file still exists |
| `error` | Worker error / failed job |
| `handled` | Set `true` to skip the default chat reply |
| `audio_taken` | Set `true` when the consumer moved `audio_path` away (e.g. import into audio analytics); otherwise the file is deleted after the event |

Consumer pattern: bot plugin with `BotChatState` → `VoiceTranscribeBotPlugin::enqueueFromPath(..., ['consumer_module' => '<id>', …])` → listener checks `job.consumer_module` (see wellness `FitFoodBotPlugin`, medcard `MedcardAudioBotPlugin`). Medical use: cabin path proposes via `docs.instance.propose` / `audio_llm`; messenger-only path is [`medcard-audio.md`](../../medcard_audio/docs/agent.md) (never reply clinical text into the chat).

Download failures are answered in the chat (`too_large`, `download_failed`). Telegram Bot API `getFile` refuses anything over 20 MB. Max attachments are fetched by URL up to 300 MB (`VoiceTranscribeBotPlugin`); the temp file is deleted after the job.

### Retention

Cron `asr.voice_retention` (daily 04:20): requeues stale processing jobs, fails `pending` jobs nobody took within `[asr] voice_pending_ttl_sec` (default 24 h; error `expired`, media deleted), drops `done/*.json` older than `[asr] voice_retention_days` (default 7) and orphan `audio/*` (no live job) older than 1 day. Voice may contain medical data — keep the window short.

### Video and timecodes

- The staff voice bot (`VoiceTranscribeBotPlugin`) also accepts Telegram `video` / `video_note` and Max `video`; the job gets `media_kind=video`. `extractAudioResult($ctx, $raw, true)` opts in (default `false` keeps other consumers voice-only).
- On the edge host the whisper plugin re-encodes every `/voice/<id>.<ext>` job that is not wav/mp3/flac (ogg/opus, mp4, mov, webm …) to mono 16 kHz mp3 with ffmpeg inside the job's temp directory, which is removed after the job (also on errors). The server-side video file is deleted by `VoiceTranscribeQueue::complete()` unless a consumer sets `audio_taken`.
- Default chat reply is one cue per line `MM:SS text` (`[asr] voice_reply_timecodes`). With 2+ speakers it reads `MM:SS S1: text`, `S2: …` by first appearance.
- Speakers come from the asr_dia pipeline (Nemotron3 turns + whisper-server ASR, no staff profiles) run inside the whisper push worker for `/voice/*` jobs (`workers/plugins/whisper/voice_diarize.py`). `FREESAAS_VOICE_DIARIZE=0` in the worker environment switches it off. Any failure falls back to the plain whisper transcript.
- Single-speaker audio gets no labels: a speaker with under 2 s of talk is folded into a neighbour, and only 2+ remaining speakers produce `S*` labels.
- `text` is the plain transcript and keeps `S1:` prefixes when labels exist; `text_raw` keeps the whisper timecodes.

## Notes

- Paths `/audio/voice-transcribe/*` are aliases of `/asr/voice-transcribe/*`.
- Enable before `audio_pipeline` if you need cabin ASR workers.
