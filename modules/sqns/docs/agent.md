# SQNS / 1Denta / Klinikon (dual-run)

Product module `sqns`: dual-run bridge to the SQNS line (1Denta, Klinikon, Dent, Arnika) over Crm Exchange API 2.1.

Exchange is:

- `api_base_url` (default `https://crm3.sqns.ru`; clinic line `https://crm2.sqns.ru` or the tenant host)
- `POST /api/v2/auth` `{email, password}` → `token`, `user.orgId`
- `Authorization: Bearer {token}`
- Lists: `page` + `perPage` (visits max 100), `{data, meta}`; incremental query `modificate`
- Read: `/api/v2/client`, `/employee`, `/service`, `/visit?dateFrom&dateTill`, `/payments?dateFrom&dateTo` (window ≤ 90 days), `/resource/{id}/date|time`
- Write: `POST/PUT/DELETE /client`, `POST /visit`, `PUT /visit/{id}`, `PUT /visit/{id}/status`, `DELETE /visit/{id}`
- Webhooks: `POST /api/v2/hook_settings` with URL list. Inbound body is undocumented — the receiver is tolerant.

Until clinic credentials exist, keep `transport=stub`. Stub fixtures follow Swagger and the Arnika Postman collection, with invented names and phones.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `sqns` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `POST /visit`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `POST/PUT/DELETE /visit` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

`PUT /visit/{id}` changes `datetime` and `comment`. A doctor change is cancel (`DELETE` or `PUT .../status` `cancel`) plus a new `POST /visit`.

## Data scope

`data_scope` in `cfg/modules/sqns.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name, phone, email, birth date, sex. `passportData`, `address` and `medicalClientData` are dropped after parse. |
| `identity` | Plus passport and address on the client card. |

There is no `clinical` step: the public API has no visit protocols.

Rules:

- `[import] data_mode=pseudonymized` always wins: CRM fields only.
- Lowering the scope does not erase passport fields already stored.
- Raising the scope to `identity` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/sqns/config.example.ini cfg/modules/sqns.ini
php bin/freesaas.php module enable sqns --format=json --accept-risk
php bin/freesaas.php migrate run --module=sqns --format=json
```

Ini: `transport`, `connection_code`, `api_base_url`, `api_email`, `api_password`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`, `webhook_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `booking`.

Id map: `SOURCE=sqns`, `TENANT` = `connection_code` (after live auth, `orgId` can be copied into `connection_code` once).

Doctors are **not** created as users: map to existing staff by full name. A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal, not `base_clients`.

## Pull

1. `action=refs` — employees (map-only), services, resources.
2. `action=clients` — `GET /api/v2/client`.
3. `action=schedule` — `GET /api/v2/visit` → `base_events`; `attendance=1` → procedure; `deleted` / `attendance=-1` → remove the event.
4. `action=workweeks` — `/resource/{id}/date` (plus visit days) → `WorkweeksRepository::assign`.
5. `action=payments` — `GET /api/v2/payments`; cash moves only if ledger account and type are set.

Cron: refs 60m, clients/schedule 15m, workweeks/payments 60m, outbox 5m.

Inbound: `POST /sqns/webhook?token=` (idempotent by visit/client id). Registering the URL is a settings action and is skipped on stub.

## Push

- Clients: `clients.created/updated` → `POST` or `PUT /client`.
- Visits with SoT=`freesaas`: create / reschedule (`PUT`) / cancel (`DELETE` or status `cancel`).
- Storefront with SoT=`sqns` and `push_enabled=1`: `booking.book.after` → `POST /visit`.
- Echo guard: `sync_origin=sqns`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/sqns?format=json'
curl -sS -b jar.txt -X POST 'https://example/sqns?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/sqns/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/sqns/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/sqns/jobs/*` with `X-Sqns-Token` or `?token=`.

## Cutover

1. Stub ping and dry-run pulls.
2. Live credentials, soak on `data_scope=crm`, `appointment_sot=sqns`, `push_enabled=0`.
3. Turn on client push.
4. Flip SoT to `freesaas`.
5. Raise `data_scope` to `identity`, re-pull.
6. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## First live base (later)

- Clinic API host and Bearer lifetime.
- Real webhook JSON and whether a signature is present (`webhookSecret` is returned by auth).
- Whether `resourceId` equals `employee.id`.
- Whether `PUT /visit/{id}` can change the doctor, or cancel + create is required.
- `passportData` format (string in Swagger examples).
