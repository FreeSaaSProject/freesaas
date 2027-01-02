# 1C hub (`onec`)

Pull from 1C (standard OData interface) into the standard FreeSaaS tables, through the `import` hub. Optional
write-back (dual-run) is **off** until a connection enables push. One hub, one plugin per 1C configuration:
[`onec_bit_umc`](onec-plugin.md) (medical information system), [`onec_buh`](onec-plugin.md) (accounting, pull only),
`onec_stoma` (1C:Medicine. Dentistry: OData pull, HTTP booking API for push). Alpha.

**What it is not:** no live integration of the cash desk (that is the `terminals` module), no generic "browse any
1C object" tool. It loads what a plugin lists and nothing else. Accounting stays pull-only.

## How it works

```
1C (OData, https)
   │  only the fields the plugin lists, and the data mode allows ($select)
   ▼
OnecTransport → OnecProjector (allowlist) → plugin map() → ImportApply (SOURCE=onec, TENANT=<connection code>)
                                                              │
                          identified mode ─────────────────────┤──→ clients / staff / products / procedures / ledger
                          pseudonymized mode (ImportMinimizer) ─┘    (pseudonyms only, no names or phones stored)

FreeSaaS change (clients / calendar / booking) → base_onec_outbox → plugin push()
   BIT.UMC: OData POST/PATCH/DELETE
   Dentistry: /hs/api/v1/ (client, private_auth, book_record, change_record, cancel_record)
```

- **Connection** (`/onec/connection`): code (latin, immutable — it is the id-map tenant), plugin, OData URL (https
  only), a dedicated 1C user, password (sealed at rest when `[app] secrets_encrypt=1`; never shown or returned),
  "the base is in a private network" flag, page size, entities to load, ledger account and move types.
  Dual-run flags: `pull_enabled` (default 1), `push_enabled` (default 0), `appointment_sot` (`onec` or `freesaas`).
  Dentistry push also needs `clinic_id`, optional `http_base`, and the sealed HTTP API key.
- **Entities.** Each plugin entity has a sink (`client`, `staff`, `service`, `procedure`, `cash_move`, `refund`) and a
  cursor: `datetime` (documents: continue after the newest `Date`; inclusive, the id map makes the overlap harmless)
  or `full` (catalogues: whole list again after `refresh_hours`). Parents load first (staff → services → clients →
  visits → money).
- **Runs are bounded.** A step reads at most `max_pages` pages across all entities and saves a cursor after every
  page; the next call continues. Cron `onec.sync` (every 15 min, 10 pages) and the LongJob panel on `/onec` (5 pages
  per tick) use the same code. A run with nothing new leaves no journal row. Cron also flushes the outbox when push
  is on.
- **Push.** Only plugins that implement `OnecWritable` (BIT.UMC, dentistry). Doctors are map-only: a visit is not
  written until the staff row is mapped from a pull. Pseudonymized data mode refuses push. Echo from a pull is
  suppressed (`OnecSyncContext` / `sync_origin=onec`).
- **Ledger.** Payments, refunds and expenses need a ledger account and a move type per direction on the connection;
  until then those entities are skipped with the note `ledger_not_configured` (not an error).
- **Data mode.** The hub follows the instance mode (`[import] data_mode`). In the `pseudonymized` mode names, addresses,
  passports, SNILS, diagnoses never leave 1C: they are not even requested. Phones and birth dates are requested only
  so the import hub can tokenise / generalise them. Doctor names stay hidden unless `keep_staff_names=1`.
  Changing the mode, or purging the id map (leaving the mode), restarts the cursors.
- **Journal and errors.** `base_onec_runs` holds counts and error **codes** (`http_401`, `blocked_target`,
  `https_required`, `too_large`, `timeout`, `tls`, `bad_json`, `odata_<code>`, `transport_error`) — never a record
  value, a URL query or the password. Outbox errors are codes too (`patient_not_mapped`, `nophone`, …).
- **Security facts.** Each non-idle run emits `security.event` (`onec.sync` / `onec.sync_failed`: connection code, mode,
  counts) and `onec.batch.synced`. The connection list appears in `/advisor?tab=access` (credential holders). Advisor
  reports a failed last run and a LAN connection that the instance forbids.

## Enable and connect

```bash
php bin/freesaas.php module enable onec --format=json --accept-risk
php bin/freesaas.php module enable onec_bit_umc --format=json --accept-risk   # or onec_buh / onec_stoma
php bin/freesaas.php migrate run --module=onec --format=json
```

1. In 1C: publish the base with the standard OData interface and create a dedicated user. Read-only is enough while
   push is off; grant write rights only when push is on.
2. `/onec/connection` → configuration, URL (`…/odata/standard.odata`), user, password → **Test**. The test reaches the
   base, reads `$metadata` (entity set names), reports which plugin it recognises and which entity sets are missing.
   No record is read.
3. Plugins are **drafts** until someone has compared them with a real base: check names against `$metadata`, run a
   **dry run** (first page of every entity, nothing written, the journal marks it), compare with 1C's own reports, and
   rename what differs through [overrides](onec-plugin.md#overrides).
4. Choose entities, set the ledger account and types, start a sync from `/onec` (LongJob) or leave it to cron.
5. After the pull is accepted, turn push on if the clinic wants FreeSaaS changes written back. Leave appointment SoT
   on 1C until soak; then switch to FreeSaaS so calendar edits go out.

Plain-http and LAN: `https://` by default. A host listed in `[onec] allow_http_hosts` may use `http://`. A base inside the clinic's network needs the connection flag **and**
`[app] outbound_allow_private` not set to `0`. The target is DNS-pinned by `SafeHttp`. Writes use the same hatch.

No real base yet? Choose the **simulator** transport: it serves the plugin's synthetic fixtures through the same code
path, so the whole pipeline (cursors, pseudonymization, ledger, outbox) can be accepted before a base is available.

## Agent JSON

Session + permissions (same routes as the UI; `?format=json` or `Accept: application/json`). Ops are in
`module.json` → `agent.ops`:

| op | method path | permission |
|----|-------------|------------|
| `onec.overview` | `GET /onec` | `onec.view` — mode, plugins, connections (no credentials), entities, cursors, last run |
| `onec.runs` | `GET /onec/runs[?connection_id]` | `onec.view` |
| `onec.connection.get` | `GET /onec/connection?id` | `onec.manage` |
| `onec.connection.save` | `POST /onec/connection` | `onec.manage` (empty `password` / `api_token` keeps the stored one; absent flags keep their value) |
| `onec.connection.test` | `POST /onec/connection` `action=test` | `onec.manage` |
| `onec.connection.reset_state` | `POST /onec/connection` `action=reset_state` | `onec.manage` |
| `onec.connection.flush_outbox` | `POST /onec/connection` `action=flush_outbox` | `onec.manage` |
| `onec.sync.start` / `onec.sync.tick` | `POST /onec/longjob` | `onec.sync` (`dry_run`, `since=YYYY-MM-DD` to reload a period) |

`/onec/connection` additionally requires `SUPERADMIN_ACCESS` (credentials): director only.

## Limits (known, by design)

- https only; no plain-http LAN 1C (put a TLS proxy in front).
- A correction of an already imported document **with an unchanged date** is not detected: reload the period
  (`since`). A document whose date moves backwards before the cursor is not seen either.
- Unposted and deleted documents are skipped; a document that is un-posted later is not removed on our side.
- There is **no automatic period reconciliation**. After corrections of old documents, or at least after each period
  close, reload the period (`since`) and compare the daily totals with 1C's own reports. A scheduled reconciliation
  job (re-read a sliding window, report differences without writing) is a possible future addition, not implemented.
- Ledger account and move type ids are entered as numbers.
- Pull uses standard OData. Dentistry push uses the official HTTP booking API; other custom HTTP services are not
  a generic write path.

## Verify

```bash
php bin/check-onec-hub.php      # pipeline on the simulator: cursors, pseudonymization scanner, errors, ledger
php bin/check-onec-plugins.php  # every plugin: contract, fixtures, junk, minimiser
php bin/freesaas.php module validate onec
```
