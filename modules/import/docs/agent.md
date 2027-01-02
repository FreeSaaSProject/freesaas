# Import hub (RM-12 + RM-21)

Product module `import`: shared **apply** layer, batch journal, and **canonical** `base_import_id_map` for POS/MIS JSON, tabular CSV/XLSX, and bridge facades (`yclients` / `clientics` / `bitrix` / `amocrm`).

Alpha — expect instability; diagnose and repair locally.

**Two data modes** (`[import] data_mode`): `identified` (default) and `pseudonymized` — an **analytics-only** instance whose imports land minimised, as pseudonyms, in the **standard** tables; it cannot be used as a CRM. See [Data mode](#data-mode-identified-default-or-pseudonymized-analytics-only).

## Enable

```bash
php bin/freesaas.php module enable import --format=json --accept-risk
php bin/freesaas.php migrate run --module=import --format=json
```

Soft-requires (entity writers): `clients`, `catalog`, `procedures`, `ledger`. Bridges that use the id map should enable `import` first (optionalRequires).

## Tables (ownership)

| Table | Role |
|-------|------|
| `base_import_id_map` | `(SOURCE, TENANT, ENTITY, EXT_ID) → LOCAL_ID`; `PSEUDO=1` marks rows created in the pseudonymized mode (selector of the purge) |
| `base_import_batches` | Batch journal (`dry_run` / `applied` / `rolled_back` / `failed`); `PSEUDO=1` for pseudonymized batches |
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

## Data mode: `identified` (default) or `pseudonymized` (analytics-only)

> **Read this first.** A **pseudonymized** instance is an **analytics-only** instance. It is **not** a CRM and cannot be used as one.
> Clients, visits and payments land in the **same standard tables** (`base_clients`, `base_procedures`, ledger moves, staff users) — there is no
> second table family — but the content is deliberately useless as working data: names are `ps_<hex>`, phones are `ps:` tokens, free text is gone.
> If the organisation wants to keep clients in the client card, it must stay in `identified` mode. You cannot have both on one instance.
> Pseudonymization is **not anonymization**: the holder of the key can check whether a known phone is present. Pseudonymized data is still personal data;
> classification and legal review stay with the operator, a security specialist and a lawyer.

Switch: `cfg/modules/import.ini` → `[import] data_mode = identified|pseudonymized` (default `identified`), managed on **`/import/settings`** (director only), by CLI `import mode …`
or by the HTTP twin `/agent/import/mode*`. One code path for all three: `ImportModeOps`.

### What the mode changes

| Where | Identified | Pseudonymized |
|-------|------------|---------------|
| `ImportApply::apply` (POS, tabular, yclients, clientics, bitrix, amocrm) | rows land as they come | every row is rebuilt by `ImportMinimizer` from an **allowlist** first |
| `base_clients` | real card | `tel = ps:<key id>:<32 hex>` (also the marker of a pseudonymized client), `name = ps_<8 hex>`, birthday → `YYYY-01-01`, gender kept, `subscribe = 0`, every identifying column empty |
| `base_procedures` | visit as imported | dates, sums, service, type kept; client and operator are pseudonym references; `notice` is generated, never copied |
| ledger moves | payment as imported | account, type, sum, date kept; `descr` is generated, never copied |
| staff (`base_users`) | name, phone, e-mail | name `Specialist <hex>` and login `ps_<hex>` (phone/e-mail are **never** imported); real names only with `[import] keep_staff_names=1` (off by default) |
| services | as imported | as imported (catalogue, not personal data; **kept** when leaving the mode) |
| import journal | payloads stored | payloads are the minimised rows; errors are reduced to `exception:<ClassName>` and the payload is dropped |
| direct writers (card forms, booking, bots, sites …) | work | **refused** by the client write guard |

### Pseudonyms

`token = HMAC-SHA256(key, domain NUL value)` cut to 128 bits, written `ps:<key id 8 hex>:<32 hex>`. Domains separate roles (`patient_phone`, `patient_noid`, `patient_ext`, `staff_ext`, `procedure_ext`, `cash_ext`).
The phone is normalised first, so **the same person from two sources (or two records) is one `base_clients` row**. A client without a phone is keyed on `source|tenant|external id`.
The key ring (`{current, keys{id: base64}}`) lives in `[import] pseudo_secret`; the name ends in `secret`, so `[app] secrets_encrypt=1` seals it ([`security.md`](../../security/docs/agent.md)). **A plain-text key is reported by Advisor** — without the key a copy of the database alone cannot be checked against a list of phones.
Rotation (`import mode rotate-key`) adds a key and makes it current: new data is written under the new key, lookups try every key. **Records written under different keys are not linked** (one person under two keys becomes two clients). After returning to `identified` the key ring is kept (no silent key loss).

### The client write guard

`ClientsRepository::create()` / `update()` emit the generic EventBus hook **`clients.write.guard`** (`{op, id, data}`; a listener sets `blocked` + `message`, the repository throws). `clients` knows nothing about `import`;
`import` listens (`ImportDataMode::onClientWriteGuard`) and refuses every client write whose `tel` is not a pseudonym token while the mode is on. Other writers are not guarded individually, because clients are the only place real personal data can enter.
Refusals are counted in the security journal (`import.pseudo_write_blocked`, **module id only, never data**) and shown by Advisor. Modules that create clients on their own (public booking, bots, intake …) fail on a pseudonymized instance until they are disabled — that is intended.

### Entering and leaving the mode (the mode is the state of the database)

- **Enter** (`/import/settings`, `import mode enter`): allowed only while `base_clients` holds **no real clients** (`tel NOT LIKE 'ps:%'`). Creates the key on first use. Emits `import.data_mode.changed` and a security event `import.data_mode_changed` (alert).
- **Leave** (`import mode exit --confirm=purge`, or the LongJob on `/import/settings`, director only, `confirm=purge`): pseudonymized data cannot become real data (no reverse map exists) and a re-import from the MIS would double every visit, so the way back is **purge, then re-import from the source system in identified mode**. The MIS stays the source of truth.
  1. The plan (`ImportPseudoExit::plan`) shows what will go. Rows created by the mode are selected by `base_import_id_map.PSEUDO = 1` (migration `002`); services are **not** flagged and survive.
  2. **Fail-closed scan:** any `base_*` table with a `client_id` / `id_client` column that nobody declared and that holds rows of pseudonymized clients **blocks** the exit.
  3. Tables run children first. A table whose rows are **all** garbage is `TRUNCATE`d (clean table, `AUTO_INCREMENT` reset); otherwise rows are deleted in chunks of 5000 until a time deadline (resumable). `base_users` is never truncated.
  4. Only after a **clean-state check** (no `ps:` clients, no `PSEUDO=1` id-map rows) is `data_mode` flipped to `identified`. There is no bypass flag.
- Purge targets are collected through EventBus **`import.pseudo.purge.targets`** (payload `{clients_sql, targets[]}`, target `{table, where, order, truncate}`): `clients` (tags, channels, verifications), `calendar` (events, items, changes), `bonuses`, `orders`, `certificates` declare theirs in one class each (`modules/<id>/lib/<Id>PurgeTargets.php`, registered by one `EventBus::on` line in `bootstrap.php`; the class only declares rows, the import hub deletes); a module with its own client-keyed tables must do the same and keep that class in step with its schema. The director can add tables in `[import] purge_extra_tables = base_x:client_id,…`.
- The scanner sees only `client_id` / `id_client` columns. A table that keys clients by another name (for example `ID_USER`) is **not** detected — register it through the hook or `purge_extra_tables`.

### CLI / HTTP twin / session ops

```bash
php bin/freesaas.php import mode get
php bin/freesaas.php import mode enter
php bin/freesaas.php import mode settings --keep-staff-names=0 --purge-extra=base_x:client_id
php bin/freesaas.php import mode rotate-key
php bin/freesaas.php import mode exit --confirm=purge      # blocking purge + flip
```

HTTP twin (`agent_token`): `GET /agent/import/mode`, `POST /agent/import/mode/enter|exit|rotate-key|settings` (`exit` needs body `confirm=purge`). Session: `/import/settings` (GET/POST `action=enter|rotate_key|save_settings`), `/import/jobs/exit` (LongJob `import.pseudo_exit`, `SUPERADMIN_ACCESS`). Destructive ops are `assistant:false`.

Check: `php bin/check-sec-pseudo.php` (in `php bin/smoke.php`): determinism and domain separation, rotation, allowlist/denylist, **a scanner over every table the import touched** (no names, phones, e-mails, passports, free text, raw external ids), one person = one client, idempotent re-import, the guard, blockers, purge back to the row-count baseline, services kept.

## Agent session ops

Product JSON on `/import*` when `AgentHttp::wantsJson()` — see `module.json` → `agent.ops`.
