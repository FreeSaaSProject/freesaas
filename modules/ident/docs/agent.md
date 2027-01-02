# IDENT (dual-run)

Product module `ident`: dual-run bridge to IDENT (`ident-it.ru` / `dent-it.ru`).

IDENT has **no clinic REST server**. The desktop client calls an external HTTP service. This module **is** that service.

Public contract ([help.dent-it.ru](https://help.dent-it.ru/help/variant-s-http)):

- Auth header `IDENT-Integration-Key` (Настройки → Интеграции → Внешние сервисы)
- `GET /ident/GetTickets?dateTimeFrom=&dateTimeTo=&limit=&offset=` — IDENT pulls booking requests
- `GET /ident/GetFinishedCalls` and `GET /ident/GetOngoingCalls` — telephony; this module returns `[]`
- `POST /ident/PostTimeTable` — IDENT pushes `Doctors`, `Branches`, `Intervals` (`IsBusy` 0/1)
- Dates ISO 8601. GET success is HTTP 200 + JSON array. Auth failure is 401/403 with plain text
- Busy slots have **no patient**. Official HTTP does **not** export the patient catalog or payments
- DBMS access (MS SQL / MySQL) exists for LAN installs; this hosted module does not open IDENT databases
- Third-party gateways that wrap MSSQL are out of scope

Service URL for the clinic: `{site}/ident`. Do not redirect `PostTimeTable` with 301/302 (IDENT needs 307 if a redirect exists).

Until clinic credentials exist, keep `transport=stub`. Stub ping stores a fixture timetable with invented names.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `ident` (default) | Create in the MIS | FreeSaaS imports the last `PostTimeTable`. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) becomes a GetTickets row. |
| `freesaas` | Create in FreeSaaS calendar | Outbox rows become GetTickets. IDENT imports them on its own poll. Cancel is not in the official ticket object. |

Never run both UIs as writers.

`push_enabled=0` until pull soak. While push is off, `GetTickets` returns `[]`.

## Data scope

`data_scope` in `cfg/modules/ident.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Official HTTP has no patient cards. Tickets FreeSaaS publishes use name and phone. |
| `identity` | Kept for a later gateway. Official HTTP still has no passport fields. |

Rules:

- `[import] data_mode=pseudonymized` always wins.
- Lowering the scope does not erase fields already stored.
- Raising the scope to `identity` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/ident/config.example.ini cfg/modules/ident.ini
php bin/freesaas.php module enable ident --format=json --accept-risk
php bin/freesaas.php migrate run --module=ident --format=json
```

Ini: `transport`, `connection_code`, `integration_key`, `branch_id`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `workweeks`, `booking`.

Id map: `SOURCE=ident`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name (`Doctors.Name`). A busy slot without a mapped doctor and without `default_operator_id` is skipped.

## Pull

1. `action=refs` — last `PostTimeTable` doctors (map-only) and branches. Services are not in the official objects.
2. `action=clients` — no-op with a documented message: official HTTP has no patient catalog.
3. `action=schedule` — busy intervals → blocked `base_events` without a client. Free slots are ignored here.
4. `action=workweeks` — any interval on a doctor-day → `WorkweeksRepository::assign`.
5. `action=payments` — no-op: official HTTP has no payment export.

Cron: refs 60m, clients/schedule 15m, workweeks/payments 60m, outbox 5m.

On stub, ping writes the fixture timetable so dry-run pulls have data before IDENT is configured.

## Push

IDENT never receives an outbound REST write from FreeSaaS.

- Visits with SoT=`freesaas` and `push_enabled=1`: calendar create/update enqueue a ticket. Flush checks that a phone exists. IDENT later `GET`s `/ident/GetTickets`.
- Storefront with SoT=`ident` and `push_enabled=1`: `booking.book.after` enqueues a ticket.
- Client card changes enqueue a row; official HTTP cannot update an IDENT patient, so flush marks the row done without a remote write.
- Echo guard: `sync_origin=ident`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/ident?format=json'
curl -sS -b jar.txt -X POST 'https://example/ident?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/ident/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/ident/import?format=json' -d 'action=schedule&dry_run=1'
```

Jobs: `/ident/jobs/*` with `X-Ident-Token` or `?token=`.

Inbound IDENT calls use `IDENT-Integration-Key`. On stub an empty key is accepted.

## Cutover

1. Stub ping and dry-run pulls.
2. Live key, clinic service URL `{site}/ident`, soak on `appointment_sot=ident`, `push_enabled=0`. Wait for the first `PostTimeTable`.
3. Turn on ticket push.
4. Flip SoT to `freesaas`.
5. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## Limits of the official HTTP contract

- No patient dump, visit names, or receipts.
- Busy slot is occupancy, not a named appointment.
- GetTickets is how FreeSaaS asks IDENT to create a visit; IDENT does not confirm the created record id on this channel.
- Full картотека dual-run needs IDENT DBMS on the clinic LAN or a later official export.
