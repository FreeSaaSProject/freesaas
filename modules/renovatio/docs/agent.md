# Renovatio (dual-run)

Product module `renovatio`: dual-run bridge to Renovatio (Реновация) over the public API.

Exchange is:

- `api_base_url` (cloud default `https://api.rnova.org/api/public`; boxed host uses `{clinic}/api/public`)
- every call is `POST` `application/x-www-form-urlencoded` with `api_key`
- success `{error:0, data}`; failure `{error:1, data:{code, desc}}`
- v2 methods live under `/v2/{method}` (`getAppointments`, `getInvoices`, …)
- dates in filters: `DD.MM.YYYY`
- Read: `getUsers`, `getClinics`, `getServices`, `getPatients` when the key allows it, otherwise `getAppointments` + `getPatient`, `getAppointment`, `getAppointmentServices`, `getSchedulePeriods` / `getSchedule`, `getInvoices`
- Write: `createPatient` / `updatePatient`, `createAppointment`, `cancelAppointment`, `confirmAppointment`
- Rate limits: 1 req/s for `getAppointments`, `getPatient`, `getInvoices`; 3 req/s for `createPatient` / `createAppointment`. Live transport waits between calls.
- Inbound webhooks exist in the MIS cabinet; this module polls.

Until clinic credentials exist, keep `transport=stub`. Stub fixtures follow published examples, with invented names and phones.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `renovatio` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `createAppointment`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `createAppointment`; reschedule is `cancelAppointment` + `createAppointment` with `moved_from`; cancel is `cancelAppointment` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

Writes need `clinic_id`. Settings `0` picks the first clinic from `getClinics`.

## Data scope

`data_scope` in `cfg/modules/renovatio.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name, phone, email, birth date, sex. Passport documents and address are dropped after parse. |
| `identity` | Plus passport (`documents`) and address on the client card. |

There is no `clinical` step: visit protocols (`getDocuments`) are not archived.

Rules:

- `[import] data_mode=pseudonymized` always wins: CRM fields only.
- Lowering the scope does not erase passport fields already stored.
- Raising the scope to `identity` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/renovatio/config.example.ini cfg/modules/renovatio.ini
php bin/freesaas.php module enable renovatio --format=json --accept-risk
php bin/freesaas.php migrate run --module=renovatio --format=json
```

Ini: `transport`, `connection_code`, `api_base_url`, `api_key`, `clinic_id`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `booking`.

Id map: `SOURCE=renovatio`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name (`getUsers.name`). A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal, not `base_clients`.

## Pull

1. `action=refs` — `getUsers` (map-only), `getServices`, `getClinics`.
2. `action=clients` — `getPatients` if the method returns rows; otherwise walk `getAppointments` and `getPatient`.
3. `action=schedule` — `getAppointments` v2, then `getAppointment` when `time_start` is missing → `base_events`; completed → procedure; canceled → remove the event.
4. `action=workweeks` — `getSchedulePeriods` per doctor (window ≤ 14 days) → `WorkweeksRepository::assign`.
5. `action=payments` — `getInvoices`; cash moves only if ledger account and type are set.

Cron: refs 60m, clients/schedule 15m, workweeks/payments 60m, outbox 5m.

## Push

- Clients: `clients.created/updated` → `createPatient` or `updatePatient`.
- Visits with SoT=`freesaas`: create / reschedule (cancel + create with `moved_from`) / cancel.
- Storefront with SoT=`renovatio` and `push_enabled=1`: `booking.book.after` → `createAppointment`.
- Echo guard: `sync_origin=renovatio`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/renovatio?format=json'
curl -sS -b jar.txt -X POST 'https://example/renovatio?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/renovatio/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/renovatio/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/renovatio/jobs/*` with `X-Renovatio-Token` or `?token=`.

## Cutover

1. Stub ping and dry-run pulls.
2. Live `api_key`, soak on `data_scope=crm`, `appointment_sot=renovatio`, `push_enabled=0`.
3. Turn on client push.
4. Flip SoT to `freesaas`.
5. Raise `data_scope` to `identity`, re-pull.
6. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## First live base (later)

- Whether `getPatients` exists on the clinic key, or cards only come from `getPatient`.
- Exact `getAppointments` v2 fields versus `getAppointment`.
- Whether `updatePatient` is enabled on the key.
- Status strings for arrived / canceled visits.
- Boxed URL if the clinic is not on `api.rnova.org`.
