# Medesk (dual-run)

Product module `medesk`: dual-run bridge to Medesk (`medesk.ru` / `app.medesk.ru`). Do not confuse with IXXO MedDesk.

Public facts:

- Vendor blog: paid plans offer a custom public API. Zapier and Make are not supported
- The older docs URL `medesk.readthedocs.io/api.html` now returns 404. There is **no public OpenAPI**
- A third-party Online Booking write-up lists clinic webhooks for employees, price list, rooms, timezone, free slots, booking and cancel. IDs look like Mongo ObjectIds; times are ISO 8601 GMT. That list has **no** patient-catalog dump, visit list, or payment export
- Clinic staff log in at `app.medesk.ru`. Live needs the API base and token the clinic receives from Medesk support

Until clinic credentials exist, keep `transport=stub`. Stub fixtures use the booking-API object names (employees, price, rooms, bookings), with invented names and phones.

## Draft live contract

Live is off by default. The first live soak must confirm real method paths from the clinic API pack. Until then the client posts JSON to `{api_base_url}/{method}` with `token` in the body and `Authorization: Bearer` / `X-Token`. An optional `api_secret` is stored if the clinic pack includes one.

Draft method names used by this module (unverified aliases of the booking-API objects):

- Read: `getDoctors` (employees), `getBranches` (rooms), `getServices` (price list), `getPatients`, `getPatient`, `getRecords` (bookings), `getRecord`, `getFacts`, `getRecordServices`, `getSchedule` (free slots), `getPayments`
- Write: `createPatient` / `updatePatient`, `createRecord` (booking), `cancelRecord`, `confirmRecord`

Public booking API describes booking and cancel. Patient cards, visit lists and payments stay draft until the clinic pack confirms them. Do not treat these names as a published API.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `medesk` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `createRecord`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `createRecord`; reschedule is `cancelRecord` + `createRecord` with `moved_from`; cancel is `cancelRecord` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

Writes need `branch_id`. Settings `0` picks the first branch from `getBranches`.

## Data scope

`data_scope` in `cfg/modules/medesk.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name, phone, email, birth date, sex. Passport documents and address are dropped after parse. |
| `identity` | Plus passport (`documents`) and address on the client card. |

There is no `clinical` step: visit protocols are not archived.

Rules:

- `[import] data_mode=pseudonymized` always wins: CRM fields only.
- Lowering the scope does not erase passport fields already stored.
- Raising the scope to `identity` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/medesk/config.example.ini cfg/modules/medesk.ini
php bin/freesaas.php module enable medesk --format=json --accept-risk
php bin/freesaas.php migrate run --module=medesk --format=json
```

Ini: `transport`, `connection_code`, `api_base_url`, `api_token`, `api_secret`, `branch_id`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `booking`.

Id map: `SOURCE=medesk`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name (`getDoctors.name`). A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal, not `base_clients`.

## Pull

1. `action=refs` — `getDoctors` (map-only), `getServices`, `getBranches`.
2. `action=clients` — `getPatients` if the method returns rows; otherwise walk `getRecords` and `getPatient`. On live this stays draft: the public booking write-up has no patient catalog.
3. `action=schedule` — `getRecords` → `base_events`; `getFacts` marks arrived; canceled → remove the event.
4. `action=workweeks` — `getSchedule` per doctor (window ≤ 14 days) → `WorkweeksRepository::assign`. Public notes say a slot request wider than 45 days is rejected.
5. `action=payments` — `getPayments` on stub. Live payments stay draft until the clinic pack confirms an export.

Cron: refs 60m, clients/schedule 15m, workweeks/payments 60m, outbox 5m.

## Push

- Clients: `clients.created/updated` → `createPatient` or `updatePatient` (draft).
- Visits with SoT=`freesaas`: create / reschedule (cancel + create with `moved_from`) / cancel.
- Storefront with SoT=`medesk` and `push_enabled=1`: `booking.book.after` → `createRecord`.
- Echo guard: `sync_origin=medesk`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/medesk?format=json'
curl -sS -b jar.txt -X POST 'https://example/medesk?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/medesk/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/medesk/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/medesk/jobs/*` with `X-Medesk-Token` or `?token=`.

## Cutover

1. Stub ping and dry-run pulls.
2. Live URL + token, soak on `data_scope=crm`, `appointment_sot=medesk`, `push_enabled=0`. Confirm method names against the clinic API pack first.
3. Turn on client push.
4. Flip SoT to `freesaas`.
5. Raise `data_scope` to `identity`, re-pull.
6. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## First live base (later)

- Exact method names and paths from the clinic API pack.
- Whether list methods return cards or only ids.
- Field names on bookings and employees (ObjectId vs numeric).
- Date format and the 45-day slot window.
- Whether patient cards and payments exist outside the booking webhooks.
