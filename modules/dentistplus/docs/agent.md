# Dentist Plus (dual-run)

Product module `dentistplus`: dual-run bridge to Dentist Plus over the partner OpenAPI v1.0.

Exchange is:

- `api_base_url` (default `https://api2.dentist-plus.com/partner`)
- `POST /auth` `{login, pass}` → `token`, `expires_at`
- `Authorization: Bearer {token}`
- A new token invalidates the previous one: requests are serialized with `var/dentistplus-api.lock`
- Lists: `page` + `per_page` (max 200, default 20), `{meta:{current_page,last_page,per_page,total}, data}`
- Incremental query `modified_after` (`YYYY-MM-DD HH:MM:SS`) on patients, visits and payments
- Read: `/doctors`, `/branches`, `/services`, `/chairs`, `/record_statuses`, `/patients`, `/visits` (`date_from`/`date_to`, `with_deleted=1`, `detailed=1`), `/schedule` (max 100 rows; query by doctor/branch/dates), `/payments` (`date_from`/`date_to`)
- Write: `POST/PUT /patients`, `POST /visits`, `PUT /visits/{id}` (`doctor_id`, `start`, `end`, `status_id`), `POST /visits/{id}/cancel` `{reason}`
- No webhooks in the partner spec: changes are polled

Until clinic credentials exist, keep `transport=stub`. Stub fixtures follow the published OpenAPI examples, with invented names and phones.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `dentistplus` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `POST /visits`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `POST/PUT /visits`; cancel is `POST /visits/{id}/cancel` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

`PUT /visits/{id}` can change `doctor_id`, `start` and `end`. A doctor change does not need cancel + recreate.

Writes need `branch_id` and, for visits, `status_id`. Settings `0` picks the first branch / record status.

## Data scope

`data_scope` in `cfg/modules/dentistplus.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name, phone, email, birth date, sex. Passport, address, SNILS and IIN are dropped after parse. |
| `identity` | Plus passport (`passport_series` / `passport`) and address on the client card. |

There is no `clinical` step: the partner API has no visit protocols to archive.

Rules:

- `[import] data_mode=pseudonymized` always wins: CRM fields only.
- Lowering the scope does not erase passport fields already stored.
- Raising the scope to `identity` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/dentistplus/config.example.ini cfg/modules/dentistplus.ini
php bin/freesaas.php module enable dentistplus --format=json --accept-risk
php bin/freesaas.php migrate run --module=dentistplus --format=json
```

Ini: `transport`, `connection_code`, `api_base_url`, `api_login`, `api_password`, `branch_id`, `status_id`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `booking`.

Id map: `SOURCE=dentistplus`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name (`lname fname mname`). A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal, not `base_clients`.

## Pull

1. `action=refs` — doctors (map-only), services, branches, record statuses.
2. `action=clients` — `GET /patients`.
3. `action=schedule` — `GET /visits` → `base_events`; `came|in_chair` → procedure; `is_cancelled` or `did_not_come` → remove the event.
4. `action=workweeks` — `GET /schedule` per doctor (window ≤ 14 days) → `WorkweeksRepository::assign`.
5. `action=payments` — `GET /payments`; cash moves only if ledger account and type are set.

Cron: refs 60m, clients/schedule 15m, workweeks/payments 60m, outbox 5m.

## Push

- Clients: `clients.created/updated` → `POST` or `PUT /patients`.
- Visits with SoT=`freesaas`: create / reschedule (`PUT`, doctor may change) / cancel (`POST .../cancel`).
- Storefront with SoT=`dentistplus` and `push_enabled=1`: `booking.book.after` → `POST /visits`.
- Echo guard: `sync_origin=dentistplus`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/dentistplus?format=json'
curl -sS -b jar.txt -X POST 'https://example/dentistplus?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/dentistplus/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/dentistplus/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/dentistplus/jobs/*` with `X-Dentistplus-Token` or `?token=`.

## Cutover

1. Stub ping and dry-run pulls.
2. Live credentials, soak on `data_scope=crm`, `appointment_sot=dentistplus`, `push_enabled=0`.
3. Turn on client push.
4. Flip SoT to `freesaas`.
5. Raise `data_scope` to `identity`, re-pull.
6. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## First live base (later)

- Token lifetime and whether a second `/auth` really invalidates the previous Bearer.
- Whether GET `/visits` always returns nested `doctor`/`patient` or only ids.
- Required patient create fields beyond phone.
- Whether cancelled visits appear only with `with_deleted=1`.
