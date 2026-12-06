# Import hub (RM-12 + RM-21)

Product module `import`: shared **apply** layer, batch journal, and **canonical** `base_import_id_map` for POS/MIS JSON, tabular CSV/XLSX, and bridge facades (`yclients` / `clientics` / `bitrix` / `amocrm`).

Alpha — expect instability; diagnose and repair locally.

## Enable

```bash
php bin/freesaas.php module enable import --format=json --accept-risk
php bin/freesaas.php migrate run --module=import --format=json
```

Soft-requires (entity writers): `clients`, `catalog`, `procedures`, `ledger`. Bridges that use the id map should enable `import` first (optionalRequires).

## Tables (ownership)

| Table | Role |
|-------|------|
| `base_import_id_map` | `(SOURCE, TENANT, ENTITY, EXT_ID) → LOCAL_ID` |
| `base_import_batches` | Batch journal (`dry_run` / `applied` / `rolled_back` / `failed`) |
| `base_import_batch_items` | Per-entity actions / errors |
| `base_import_mapping_cache` | Tabular column mapping by schema + headers hash |

Legacy per-bridge `base_*_id_map` tables are migrated into `base_import_id_map` then dropped (bridge migrations `*_id_map_to_import`). Sync state / outbox / webhooks stay on the bridge modules.

## Apply layer

`ImportApply::apply($payload)` writes clients / staff / services / procedures / cash_moves (refunds as signed cash_moves). Emits `import.batch.applied` after a successful apply. `ImportApply::rollback($batchId)` reverses **created** rows only.

Bridge call-sites keep using `YclientsIdMapRepository` / `ClienticsIdMapRepository` / `BitrixIdMapRepository` / `AmocrmIdMapRepository` — thin facades over `ImportIdMapRepository` with fixed `SOURCE`.

## Surface A: POS ingest

`agent_token` (same as other `/agent/*`):

```bash
curl -sS -X POST "https://example/agent/pos/ingest" \
  -H "Authorization: Bearer $AGENT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "schema_version": "1",
    "source": "pos",
    "tenant": "salon-1",
    "external_batch_id": "day-2026-04-01",
    "dry_run": false,
    "clients": [{"external_id":"c1","name":"Ada","phone":"79001234567"}],
    "procedures": [{"external_id":"p1","dtstart":1711987200,"client_external_id":"c1","summ":1500}]
  }'
```

- Repeat `(source, external_batch_id)` when status=`applied` → idempotent skip.
- `POST /agent/pos/rollback` body `{ "batch_id": N }`.
- `GET /agent/pos/batch?id=N` (or `source` + `external_batch_id`).

Fixture smoke: `php bin/check-import-pos.php` (also in `php bin/smoke.php`).

## Tabular UI (RM-12)

Staff UI `/import` (batches) and `/import/tabular` (CSV/TSV/XLSX → mapping cache → dry_run → LongJob `import.tabular`). Rollback LongJob: `import.rollback` from batch page.

## Bridge adapters

- **yclients:** LongJob kind `records` → `YclientsRecordsImporter` → `ImportApply` (procedures; optional ledger cash_moves when `import_ledger_account_id` / `import_ledger_type_id` set).
- **clientics:** `import_procedures=1` in `cfg/modules/clientics.ini` → closed appointments also create procedures via `ImportApply` (calendar appointments unchanged).
- **bitrix / amocrm:** id_map facade + data migrator only in this slice; CRM SoT / outbox unchanged.

## Agent session ops

Product JSON on `/import*` when `AgentHttp::wantsJson()` — see `module.json` → `agent.ops`.
