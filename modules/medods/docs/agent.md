# MEDODS (dual-run)

Product module `medods`: dual-run bridge to MEDODS over API v2 (OpenAPI 5.13).

Exchange is:

- Tenant host + `/api/v2/` (OpenAPI example `https://beta-latest.medods.ru/api/v2`)
- Client-generated JWT HS512, lifetime ≤ 64 s, `iss` = identity and `secretKey` from the clinic
- `Authorization: Bearer {JWT}`
- Lists: required `limit` + `offset` (max 100), `{data, totalItems}`; incremental `updatedAtAfter`
- Read: `/users`, `/clinics`, `/entry_types`, `/clients`, `/appointments`, `POST /schedule`, `/payments`, `/protocols`, `/appointments/types`, `/appointments/sources`
- Write: `POST/PATCH /clients`, `POST /appointments`, `PATCH /appointments/{id}` (doctor, date, time and cancel via `status=canceled_by_clinic`)
- No webhooks in the public spec: changes are polled

Until clinic keys exist, keep `transport=stub`. Stub fixtures follow the published OpenAPI examples, with invented names and phones.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `medods` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `POST /appointments`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `POST/PATCH /appointments`; cancel is `PATCH` with `status=canceled_by_clinic` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

`PATCH /appointments/{id}` can change `userId`, `date` and `time`. A doctor change does not need cancel + recreate.

Writes need `clinicId`, `appointmentTypeId` and `appointmentSourceId`. Settings `0` picks the first clinic / type / source.

## Data scope

`data_scope` in `cfg/modules/medods.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name, phone, email, birth date, sex. Passport, address, SNILS and INN are dropped after parse. |
| `identity` | Plus passport (`idCard`) and address on the client card. |
| `clinical` | Plus `GET /protocols` and `/protocols/{id}`. HTML is stored as a `docs` archive instance (`medods_protocol`) bound to the client, and kept in `base_medods_protocol`. |

Rules:

- `[import] data_mode=pseudonymized` always wins: CRM fields only, protocols are not requested.
- Lowering the scope does not erase passport/protocol fields already stored.
- Raising the scope to `identity` or `clinical` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/medods/config.example.ini cfg/modules/medods.ini
php bin/freesaas.php module enable medods --format=json --accept-risk
php bin/freesaas.php migrate run --module=medods --format=json
```

Ini: `transport`, `connection_code`, `api_base_url`, `api_identity`, `api_secret`, `clinic_id`, `appointment_type_id`, `appointment_source_id`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `booking`, `docs`.

Id map: `SOURCE=medods`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name. A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal, not `base_clients`.

## Pull

1. `action=refs` — users with `hasAppointment` (map-only), price list, clinics, appointment types and sources.
2. `action=clients` — `GET /clients`.
3. `action=schedule` — `GET /appointments` → `base_events`; `arrived|serviced|billed|paid` → procedure; `canceled_*` / `failed` → remove the event.
4. `action=workweeks` — `POST /schedule` (window ≤ 30 days) → `WorkweeksRepository::assign`.
5. `action=payments` — `GET /payments`; cash moves only if ledger account and type are set.
6. `action=clinical` — `GET /protocols`; skipped unless effective scope is `clinical` and `docs` is on.

Cron: refs 60m, clients/schedule 15m, workweeks/payments/clinical 60m, outbox 5m.

## Push

- Clients: `clients.created/updated` → `POST` or `PATCH /clients`.
- Visits with SoT=`freesaas`: create / reschedule (`PATCH`, doctor may change) / cancel (`PATCH status=canceled_by_clinic`).
- Storefront with SoT=`medods` and `push_enabled=1`: `booking.book.after` → `POST /appointments`.
- Echo guard: `sync_origin=medods`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/medods?format=json'
curl -sS -b jar.txt -X POST 'https://example/medods?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/medods/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/medods/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/medods/jobs/*` with `X-Medods-Token` or `?token=`.

## Cutover

1. Stub ping and dry-run pulls.
2. Live keys, soak on `data_scope=crm`, `appointment_sot=medods`, `push_enabled=0`.
3. Turn on client push.
4. Flip SoT to `freesaas`.
5. Raise `data_scope` to `identity`, re-pull.
6. Enable `docs`, raise to `clinical`, pull protocols.
7. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## First live base (later)

- Tenant host and whether `Authorization` needs the raw JWT or a `Bearer` prefix.
- Rate limits (20–200/min and 100–1000 ms between same-route calls).
- Whether list `protocols` includes `html` or a per-id fetch is always required.
- Required client create fields beyond phone.
