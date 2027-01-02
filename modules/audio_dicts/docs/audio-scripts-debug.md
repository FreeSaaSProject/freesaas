# Audio scripts remote debug (agent_token)

Shared-hosting agents cannot rely on a staff browser session to diagnose why script triggers fire (or not). Use **Surface A** `/agent/*` with `X-FreeSaaS-Agent-Token` (same secret as bootstrap / doctor). Product UI JSON (`/audio/…?format=json`) still needs a session — these endpoints do not.

**When to use:** prod vs local drift, “same scripts but no collections”, missing key hits, day reparse after editing parts/dicts.

**Modules:** `audio_dicts` (defs), `audio_pipeline` (records / instances / collections / reparse), `audio_reports` (day rating report).

## Auth

```bash
export TOKEN='…'   # app.agent_token — never put in query string
export BASE='https://example.com'
H=(-H "X-FreeSaaS-Agent-Token: $TOKEN" -H "Accept: application/json")
```

Catalog: `curl -sS "${H[@]}" "$BASE/agent" | jq '.ops[]|select(.path|test("audio_"))'`

## Quick triage (admin + day)

```bash
# 1) Counts + script fingerprint (default probe script=32, override ?script=)
curl -sS "${H[@]}" "$BASE/agent/audio_pipeline/day-diag?admin=58&date=2026-10-16"

# 2) Day rating rows (UI twin, no HTML)
curl -sS "${H[@]}" "$BASE/agent/audio_reports/day-report?admin=58&date=2026-10-16"

# 3) Script tree on this instance
curl -sS "${H[@]}" "$BASE/agent/audio_dicts/script?id=32"
```

Compare `script_probe_hash` / `fingerprint` across hosts. **Different hash ⇒ DB part defs differ** (FTP of PHP alone will not sync scripts). Fewer `collections_total` with same records/transcriptions ⇒ collect/stem or defs, not ingest.

## Scripts & dictionaries (`audio_dicts`)

| Method | Path | Notes |
|--------|------|--------|
| GET | `/agent/audio_dicts/scripts` | Root list; `q=`, `include_disabled=1` |
| GET | `/agent/audio_dicts/script?id=` | Root + **all parts** + `fingerprint` + `versioning` |
| POST | `/agent/audio_dicts/script` | Full save: JSON `{id, confirm:1, meta{}, parts[]}`. **confirm required** (working tree only; collect uses as-of published versions until you publish/save-into) |
| POST | `/agent/audio_dicts/script/part` | Upsert one part: `{script_id, confirm:1, part:{…}}` (`id` omit = create) |
| POST | `/agent/audio_dicts/script/part/delete` | `{script_id, part_id, confirm:1}` |
| GET | `/agent/audio_dicts/script/versions?id=` | Versions + `dirty` + `diff_lines` |
| POST | `/agent/audio_dicts/script/publish` | `{id, confirm:1, target:new\|existing}`; new → `mode=from_date\|rewrite`, `valid_from_date`, `rewrite_confirm`; existing → `version_id` (overwrite tree) |
| POST | `/agent/audio_dicts/script/open` | `{id, version_id, confirm:1}` — load version into working tree |
| POST | `/agent/audio_dicts/script/valid-from` | `{id, version_id, confirm:1, valid_from_date}` — change schedule date |
| POST | `/agent/audio_dicts/script/restore` | `{id, version_id, confirm:1, publish:1\|0}` — restore tree; default publish=rewrite |
| GET | `/agent/audio_dicts/dicts` | Dictionaries; `q=`, `include_disabled=1` |
| GET | `/agent/audio_dicts/dict?id=` | One dict + `keys_total` |
| GET | `/agent/audio_dicts/keys?dict=` | Keys page; `q=`, `limit=`, `offset=` |
| GET | `/agent/audio_dicts/key?id=` / `?name=` | One key |
| GET | `/agent/audio_dicts/keys/check-overlap?name=` | Overlap preview (`force_needed`, `has_exact`) |
| POST | `/agent/audio_dicts/key` | Create/update: `{confirm:1, name, dict}` (+ `id` to update, `force:1` for hard overlaps) |
| POST | `/agent/audio_dicts/key/delete` | `{id, confirm:1}` |

Same overlap rules as the UI: **exact** → 409; soft `contains` → allowed; hard nesting → 409 unless `force=1`.

Part payload uses the same fields as UI/normalizePart (`name`, `break_flag`, `timeout`, `break_gap`, `finish`, `start_gate`, `collection_killer`, `dict_ids` / `ids_dictonarys`, `score`, `score_rate`, `kpi`, `cond_type`, `cond_value`, `roles`, …). Prefer **part** upsert over full tree replace unless you intentionally rewrite the script.

```bash
# Example: bump TIMEOUT on part 123 of script 32
curl -sS -X POST "${H[@]}" -H "Content-Type: application/json" \
  "$BASE/agent/audio_dicts/script/part" \
  -d '{"script_id":32,"confirm":1,"part":{"id":123,"timeout":180}}'

# Example: create a key (overlap check first)
curl -sS "${H[@]}" --get "$BASE/agent/audio_dicts/keys/check-overlap" --data-urlencode "name=lets raise the legs"
curl -sS -X POST "${H[@]}" -H "Content-Type: application/json" \
  "$BASE/agent/audio_dicts/key" \
  -d '{"confirm":1,"name":"lets raise the legs","dict":46}'
# Hard nesting → 409 overlap_force_required; retry with "force":1
```

After definition changes, **reparse the day** (below). Stem/collect do not auto-rebuild historical days on `audio_dicts.changed`.

## Records, instances, collections (`audio_pipeline`)

| Method | Path | Notes |
|--------|------|--------|
| GET | `/agent/audio_pipeline/day-diag` | Aggregates; `?script=` fingerprint probe |
| GET | `/agent/audio_pipeline/day-records` | List records; `transcription=1` truncates to 2k chars |
| GET | `/agent/audio_pipeline/record?id=` | Full transcription + instances |
| GET | `/agent/audio_pipeline/instances` | **Instances** for admin+date; `record=`, `key=`; includes `by_key` histogram |
| GET | `/agent/audio_pipeline/collections` | Collections for admin+date; `script=` filter; `datas_count`; `id_script_version` pin |
| GET | `/agent/audio_pipeline/collection?id=` | One collection + `collections_datas` hits (part/key names); `id_script_version` |
| POST | `/agent/audio_pipeline/day-reparse` | Reset+stem+collect for **one admin+day**; scripts **as-of day end**; `{admin,date,confirm:1}` optional `reset=0`, `time_budget_sec` (30–300, default 180). Recount only — no staff reports/bonuses, no coverage disabling; for the button-equivalent via session/MCP use `audio_reports.day.reparse` / `audio_reports.day.reparse_full` ([audio-summaries.md](../../audio_reports/docs/agent.md)) |

```bash
# Who hit which keys that day?
curl -sS "${H[@]}" "$BASE/agent/audio_pipeline/instances?admin=58&date=2026-10-16&limit=50"

# Collections for M: Reception
curl -sS "${H[@]}" "$BASE/agent/audio_pipeline/collections?admin=58&date=2026-10-16&script=32"

# Zoom one collection → part hits
curl -sS "${H[@]}" "$BASE/agent/audio_pipeline/collection?id=4466459"

# Reparse one staff day after editing script/dicts (blocking, holds stem lock)
curl -sS -X POST "${H[@]}" -H "Content-Type: application/json" \
  "$BASE/agent/audio_pipeline/day-reparse" \
  -d '{"admin":58,"date":"2026-10-16","confirm":1,"time_budget_sec":180}'
```

`day-reparse` returns `423` if stem lock busy; `message=reparse_partial_pending` if stem budget ran out — call again or raise `time_budget_sec`. Response `after` repeats collection counts for a quick before/after.

## Day report (`audio_reports`)

| Method | Path | Notes |
|--------|------|--------|
| GET | `/agent/audio_reports/day-report?admin=&date=` | Same builder as `/audio/calendar/day-report` (no `sections_html`) |

### Procedure ↔ episode bind

When `match_procedures=1` (coverage settings), day-report attaches paid procedures to rated script episodes:

- **Bind rule:** procedure-first (`match_mode=procedure_first`). Each procedure window ± `procedure_buffer_sec` gathers collections (1:many).
- **Hard:** intersection ≥60s; contested episode goes to the procedure with more hard-sec. Finished collections are scored as ending at the procedure end (early close).
- **Pre-start:** episode ending before the procedure start within the gap is still gathered.
- **Pass 2:** leftover episodes stay unbound (`orphan_session_ids`); orphan procedures keep `near_session_id` + `near_gap_sec`.
- JSON: `procedures.slots[].binds[]` (`session_id` / `overlap_sec` / `match_kind`), plus primary `session_id` / `session_ids`.
- **Day-gate metrics (do not confuse with badge wear):**
  - **`proc_ratio`** — `rated_sessions / paid_procedures` (volume count). Mislabeling it "Coverage" confuses staff.
  - **`proc_overlap`** (preferred for reception scripts) — `% of paid procedures whose window hard-overlaps (≥ min_hard) any rated episode of that script`. One long episode may cover many CRM slots. UI shows `N/M (pct%)`.
  - **Episode header "Episode coverage"** — accounted audio seconds vs rated collections (`work_sec` / (`work_sec`+`idle_sec`)), not a quality gate.
- Exclusive bind (`matched_slots`) still uses `usedSessions` (1 session → 1 primary procedure); orphan rows can sit inside a long episode with `near_gap_sec=0` while `proc_overlap` still counts them covered.

**Collect idle TIMEOUT:** only flushes open bags that already passed the save gate. Mid-only bags (`save=0`) are not discarded on TIMEOUT (otherwise CRM-overlapping speech disappears until alt starts). Prefer non-zero `TIMEOUT` on mid parts after save; BREAK after farewell for guest boundaries.

Orphans with `near_gap_sec=0` usually share a window with an episode already taken by a better-overlap neighbour, or sit inside a long collection with no separate episode. Gaps with records but no collection → collect/script starters (see collection + day-records), not the matcher.

**Example (admin=53, 2026-10-25, script 32):** `proc_ratio` 8/13=61.5% (red at 80); exclusive matched 7/13; `proc_overlap` 11/13=84.6% (green). Mega-episode ~11:51–15:49 opened on mid keys with former `TIMEOUT=0`; two CRM windows 17:15–18:30 had **0s** overlap (true collect gap).

**Collect-gap examples (admin=58, 2026-10-16, after hard bind):**

| Window | Why no / bad episode |
|--------|----------------------|
| 15:35–16:05 Back | Records exist but ASR is mostly subtitle garbage (`Subtitle editor` ASR garbage / empty). Almost no key instances → no START_GATE hit → no collection. |
| 20:31–20:32 | Micro-episode: greeting+comfort+farewell keys compressed into ~102s (ASR/rapid talk), then collect closes. |
| 20:35–20:55 Legs | Real work + farewell in transcripts, but after the micro-episode no new Alt-start (dict 4/40/41) until ~21:15; comfort/ping alone do not reopen. |
| 13:40 Neck | Swallowed inside long episode 12:41–13:52 (no BREAK between guests). |

Follow-ups for script/ASR (not matcher): coach missed-starts on 15:35/20:35; keys for ASR variants (`Robox-master` ASR variants); whether BREAK should fire after FINISH/farewell before the next guest.

## Suggested debug loop

1. `day-diag` on **local** and **prod** → compare `module_versions`, `records`, `instances`, `collections_total`, `script_probe_hash`.
2. If hashes differ → `script?id=` both sides; align parts (`script/part` or pack import UI); then `day-reparse`.
3. If hashes match but instances low → check ASR/transcription (`day-records&transcription=1`, `record?id=`).
4. If instances OK but collections low → `instances&by_key`, `collections`, `collection?id=` datas; check part `dict_ids`, gates, BREAK/TIMEOUT/BREAK_GAP.
5. Confirm UI: `day-report` then calendar cell.

## Safety

- All **writes** require `confirm=1` (or `true` / `yes`).
- `day-reparse` resets stem/collections for that admin+day window (reviews preserved like UI Re-®).
- Do not commit `agent_token`. Rotate if pasted into chat logs.
- Prefer scoped `admin`+`date` filters — never dump unbounded transcription tables.

## Related

- [`audio_dicts.md`](agent.md) — human UI + session `agent.ops`
- [`audio_pipeline.md`](../../audio_pipeline/docs/agent.md) — workers / cron / stem jobs
- [`audio-summaries.md`](../../audio_reports/docs/agent.md) — summary profiles
- [`remote-api.md`](remote-api.md) — Surface A auth
- [`agent-surfaces.md`](agent-surfaces.md) — token vs session vs MCP
