# Audio dictionaries

Product module `audio_dicts`: Enable for ASR dictionaries and scripts. Requires audio. Required by pipeline, reports, audio_llm, staff_reports. Configure before turning on workers. Catalog maturity: `beta`.

## Enable

```bash
php bin/freesaas.php module enable audio_dicts --accept-risk --format=json
```

Or `[modules] audio_dicts=1` in `cfg/config.ini`.

Permissions: `audio_dicts.view`, `audio_dicts.edit`.

## Dependencies

- Requires: `core` >=0.3.0, `audio` >=0.1.0

## Tables

| Table | Role |
|-------|------|
| `base_records_dictonarys` | Owned by `audio_dicts` |
| `base_records_keys` | Owned by `audio_dicts` |
| `base_records_keys_tags` | Owned by `audio_dicts` |
| `base_records_keys_tags_links` | Owned by `audio_dicts` |
| `base_records_scripts` | Owned by `audio_dicts` (working tree; root may have `ID_VERSION_CURRENT`) |
| `base_records_script_versions` | Owned by `audio_dicts` (immutable published snapshots) |
| `base_records_trashes` | Owned by `audio_dicts` |

Exclusive ownership in `module.json` → `tables` (uninstall DROP).

Product rating uses scripts (`RATING_ENABLED`). Keys belong to dictionaries (`ID_DICTONARY`); there is no key-type table/column in product path.

Record chip summary lives on `base_records.KEY_TYPES` (legacy name = dict ids) — see [`audio.md`](../../audio/docs/agent.md). Agents: do not treat that column as “types”.

## Human UI

- Dictionaries under Audio analytics: dicts, keys, tags, scripts, trash phrases.
- Scripts tree: `/audio/scripts/{id}` + parts / download pack / list upload import. Same-DB copy remains via bulk and `/audio/scripts/{id}/copy`.
- **Script versions:** working copy in `base_records_scripts`; version trees in `base_records_script_versions` (`TREE_JSON`, `VALID_FROM`, `STATUS=active|superseded`). Collect / day Re-® always hydrate **as-of the day end** (scripts valid on that day). On the script page: **Open** loads a version into the editor; **Save** asks whether to write a **new version from a date** or **overwrite an existing** version from the list. With **two or more** versions, each row can change its **valid-from** date. Version list shows diffs; **Roll back** / **To draft** still restore. Agent `script/publish` remains for from_date|rewrite. Dictionaries/keys stay live; block dict sets (`IDS_DICTONARYS`) are versioned with the script.
- Day bonus roots may define `DAY_GATES` (JSON list of `{metric,op,threshold,label}`). Builtins: `audio_playtime`, `script_starts`, `script_finishes`, `proc_ratio` (episodes/CRM count), `proc_overlap` (% CRM procedures with ≥ hard-overlap to any rated episode — prefer this over a "Coverage" label on `proc_ratio`). Unavailable metrics skip (not red). Leave `label` empty to use catalog i18n.
- Unique bracelet scans are a script **part**: `COND_TYPE=term_scan_unique` + `GATE_*` as **count** thresholds. Unavailable when term_scans off (part skipped, not red). Collect ignores this COND_TYPE. Provider: EventBus `audio_reports.day_quality.part_metric`.
- CRM procedure creates: `COND_TYPE=proc_created` + type ids in `IDS_DICTONARYS` (`#1#,#40#`) + `TIMEOUT` window around the collection (`DTCREATE ∈ [start−T, end+T]`, `0` → 1800s). Same admin (`ID_ADMIN`). Collect ignores this COND_TYPE; `procedures` attaches hits via `audio_pipeline.collect.after_admin` and day-quality via `part_metric` (% collections matched). Soft: procedures off → part skipped, not red.

| Path | Permission |
|------|------------|
| `/audio/dicts` | `—` |
| `/audio/keys` | `—` |
| `/audio/scripts` | `—` |
| `/audio/trashes` | `—` |
| `/audio/tags` | `—` |

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops`.

**Remote script/dict R/W (agent_token):** [`audio-scripts-debug.md`](audio-scripts-debug.md) (`/agent/audio_dicts/*`).

| Op | Method | Path |
|----|--------|------|
| `audio_dicts.agent.scripts_list` | GET | `/agent/audio_dicts/scripts` |
| `audio_dicts.agent.script_get` | GET | `/agent/audio_dicts/script` |
| `audio_dicts.agent.script_save` | POST | `/agent/audio_dicts/script` |
| `audio_dicts.agent.script_part_save` | POST | `/agent/audio_dicts/script/part` |
| `audio_dicts.agent.script_part_delete` | POST | `/agent/audio_dicts/script/part/delete` |
| `audio_dicts.agent.script_versions` | GET | `/agent/audio_dicts/script/versions` |
| `audio_dicts.agent.script_publish` | POST | `/agent/audio_dicts/script/publish` |
| `audio_dicts.agent.script_restore` | POST | `/agent/audio_dicts/script/restore` |
| `audio_dicts.agent.script_open` | POST | `/agent/audio_dicts/script/open` |
| `audio_dicts.agent.script_valid_from` | POST | `/agent/audio_dicts/script/valid-from` |
| `audio_dicts.agent.dicts_list` | GET | `/agent/audio_dicts/dicts` |
| `audio_dicts.agent.dict_get` | GET | `/agent/audio_dicts/dict` |
| `audio_dicts.agent.keys_list` | GET | `/agent/audio_dicts/keys` |
| `audio_dicts.agent.key_get` | GET | `/agent/audio_dicts/key` |
| `audio_dicts.agent.keys_check_overlap` | GET | `/agent/audio_dicts/keys/check-overlap` |
| `audio_dicts.agent.key_save` | POST | `/agent/audio_dicts/key` |
| `audio_dicts.agent.key_delete` | POST | `/agent/audio_dicts/key/delete` |
| `audio_dicts.dicts.list` | GET | `/audio/dicts` |
| `audio_dicts.dicts.get` | GET | `/audio/dicts/{id}/edit` |
| `audio_dicts.dicts.create` | POST | `/audio/dicts/new` |
| `audio_dicts.dicts.update` | POST | `/audio/dicts/{id}/edit` |
| `audio_dicts.keys.list` | GET | `/audio/keys` |
| `audio_dicts.keys.get` | GET | `/audio/keys/{id}/edit` |
| `audio_dicts.keys.create` | POST | `/audio/keys/new` |
| `audio_dicts.keys.update` | POST | `/audio/keys/{id}/edit` |
| `audio_dicts.tags.list` | GET | `/audio/tags` |
| `audio_dicts.tags.get` | GET | `/audio/tags/{id}/edit` |
| `audio_dicts.tags.create` | POST | `/audio/tags/new` |
| `audio_dicts.tags.update` | POST | `/audio/tags/{id}/edit` |
| `audio_dicts.trashes.list` | GET | `/audio/trashes` |
| `audio_dicts.trashes.get` | GET | `/audio/trashes/{id}/edit` |
| `audio_dicts.trashes.create` | POST | `/audio/trashes/new` |
| `audio_dicts.trashes.update` | POST | `/audio/trashes/{id}/edit` |
| `audio_dicts.scripts.list` | GET | `/audio/scripts` |
| `audio_dicts.scripts.get` | GET | `/audio/scripts/{id}` |
| `audio_dicts.scripts.create` | POST | `/audio/scripts/new` |
| `audio_dicts.scripts.download` | GET | `/audio/scripts/{id}/download` (`?keys=1` embeds dict keys) |
| `audio_dicts.scripts.import` | POST | `/audio/scripts/import` (missing dicts → empty) |
| `audio_dicts.scripts.copy` | GET | `/audio/scripts/{id}/copy` |
| `audio_dicts.scripts.parts` | POST | `/audio/scripts/{id}/parts` (canvas; not in MCP) |
| `audio_dicts.scripts.part_save` | POST | `/audio/scripts/{id}/parts` (`action=add` / `action=save`+`part_id`, patch) |
| `audio_dicts.scripts.publish` | POST | `/audio/scripts/{id}` (`action=publish` auto-filled by assistant/MCP) |

**MCP: add a block to an existing script** — `scripts.get` (read-only) → `dicts.create` → `keys.create` per phrase (409 `force_needed` + `overlaps` → ask the user → retry `force=1`) → `scripts.part_save` `action=add` → `scripts.publish` (from today by default). JSON saves keep root meta (positions, rating) unless passed; the first edit backfills v1 from the pre-edit tree.

```bash
curl -sS -b jar.txt 'https://example/audio/dicts?format=json'
curl -sS -b jar.txt 'https://example/audio/scripts?format=json'
```

## ASR replacements (ID_REPLACE)

A key may be a **variant**: `base_records_keys.ID_REPLACE` points at a **canonical** key of the **same dictionary**. Read-time only: transcripts in `base_records.TRANSCRIPTION` are never rewritten. The UI (transcript `*` mark, legend, `?orig=1` raw view), `RecordsRepository::forAgent`, `audio_pipeline` day/record agent ops, `StudyPayload`, `ReviewModerationBuilder` and `poll_speech` feeds apply `TranscriptCorrector` (`modules/audio/lib/TranscriptCorrector.php`).

Columns (migration `014_keys_replace`): `ID_REPLACE`, `REPLACE_STATE` (`''|pending|suggested|approved|keep|rejected`), `REPLACE_SUGGEST` (proposed canonical name, not linked yet).

Invariants (enforced in `RecordsKeysRepository`, refused with a message):

- Canonical key is enabled, in the same dictionary, not the key itself, and has `ID_REPLACE = 0` (**no chains**; one hop on read).
- A key that has variants cannot get `ID_REPLACE`.
- Disable or delete of a canonical key with variants needs an explicit policy: `on_dependents=cascade` (variants go with it) or `detach` (variants lose the link). Without it the operation is refused — variants are never silently zeroed.
- Dictionary move of a canonical key with variants is refused.

Flows:

- **Add key from transcript popover** (`/audio/api/dict` `add_key`): optional `replace_text` (created as a canonical key of the dictionary if missing). Without it the key gets a fast heuristic hint (`KeyReplaceSuggest`, same dictionary, no LLM, state `suggested`) or state `pending` for LLM analysis. Hints are never applied automatically.
- `set_replace` (`/audio/api/dict`): accept a hint or set/clear the link for an existing key.
- **LongJob LLM analysis** (`/audio/keys/longjob`, bulk `replace_llm`; needs `llm`): `KeyReplaceLlm` returns keep or replace; replace is stored as `suggested` only and must name a candidate from the list.
- Bulk on `/audio/keys`: `replace_pending`, `replace_keep`, `replace_accept` (links suggested canonical), `replace_reject`. Queue: `/audio/keys?replace=review` (also `variants`, `canonical`, `none`, `replace_of=ID`).
- Agent: `key_save` takes `replace_text` or `id_replace`; `key_delete` and disable take `on_dependents`.
- Script packs export/import the canonical **name** inside the dictionary (`replace`), not the id.

Future (not implemented): persistent transcript corrections (write-back) as a separate, journaled step.

## Notes

- Required by recognition pipeline and staff reports.
- Requires `audio`.
