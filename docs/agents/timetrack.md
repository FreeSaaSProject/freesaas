# Module `timetrack` — Agent & Ops Guide

## Overview

`modules/timetrack/` tracks human, AI agent, and subagent time per project (`requires`: `core`, `projects`). Sources:

- **Cursor** via worker plugin `workers/plugins/timetrack_cursor/` → `POST /agent/timetrack/ingest`
- **ChatGPT / MCP** via `POST /timetrack/entries/new` (supports `context_key` and `idempotency_key`)
- **Manual UI** via `/timetrack/entries/new`

## Ingest authentication

`POST /agent/timetrack/ingest` and `GET /agent/timetrack/status` authenticate exclusively via per-device tokens (`Authorization: Bearer fstt_*` or `X-Timetrack-Token: fstt_*`), stored as SHA-256 hashes in `base_timetrack_devices`. They do not accept `app.agent_token` or staff sessions.

## Classification & calculation

- **Title rule**: `Project: Work title` (prefix before the first `:`) is matched case-insensitively against active projects (`NAME`, `CODE`, `ALIASES_JSON`).
- **Folder fallback**: workspace path prefix matched against `base_timetrack_project_settings.FOLDER_RULES_JSON`.
- **Intervals**:
  - `agent`: `prompt_start` → `turn_end` by `generation_id` (`exact` / `incomplete`).
  - `subagent`: `subagent_start` → `subagent_end` by `subagent_id` (`exact` / `incomplete`).
  - `human` (Cursor): gap `prev_turn_end` → `next_prompt_start` in the same chat when `0 < gap <= idle_gap_min * 60` (`estimated`).

## Worker plugin (`workers/plugins/timetrack_cursor/`)

1. Copy `workers/plugins/timetrack_cursor/configs/example.json` → `configs/local.json`, set `base_url` and `token` (`fstt_*` issued on `/timetrack/settings`).
2. Add `"timetrack_cursor"` to `enabled_plugins` in `workers/host.local.json`.
3. Run `python3 workers/plugins/timetrack_cursor/install_hooks.py` (or trigger `install_hooks` in the worker dashboard `http://127.0.0.1:8766/`).
4. Start/autostart workers (`./workers/bin/freesaas-workers autostart on`) and monitor status at `http://127.0.0.1:8766/`.

## Daily chart on the projects list

- `TimetrackDailyChart` adds a chart above the projects list (`/projects`, via the list's `top_html`): hours per local day for the last 30 days, ending today (the last bar is partial). Sums cover the projects shown on the page.
- Two series: human time and AI time (agent + subagent).
- Rendering: ECharts through the `bi` chart engine when `bi` is enabled; otherwise an inline SVG, so `timetrack` does not require `bi`.
