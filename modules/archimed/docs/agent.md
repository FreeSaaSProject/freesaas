# ArchiMed+ (dual-run)

Product module `archimed`: dual-run bridge to the ArchiMed+ MIS over the vendor REST gateway.

Exchange is:

- `https://newapi.archimed-soft.ru/api/v5/{method}` with JWT (`Api Id` + `Api Secret` from the vendor)
- Authorization: `Authorization: Bearer {JWT}` (HS256, **base64url**; do not copy the vendor PHP sample that uses plain `base64_encode`)
- No webhooks: changes are polled (`changedate` / `update_datetime` and `filters[]`)

Until clinic keys exist, keep `transport=stub`. Stub fixtures follow the published v5 examples. Live clinic work starts only after keys and a test contour without real personal data.

MIS version for creating appointments: **23.59.32+**, API **v5**.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `archimed` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `POST talons`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `POST/PUT/DELETE talons` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

`PUT talons/{id}` has no `doc_id`. A doctor change is cancel (`DELETE` with `deletereason_id`) plus a new `POST talons`.

## Data scope

`data_scope` in `cfg/modules/archimed.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name, phone, email, birth date, sex. Passport, addresses, workplace, SNILS and EPMZ are not requested. |
| `identity` | Plus passport, registration/residence addresses, workplace, profession, SNILS. Passport and addresses go to `base_clients`. SNILS goes to `docs` medcard profile (`snils`) and/or `egisz` when those modules are on; otherwise the job journal notes that there is nowhere to store the field. |
| `clinical` | Plus `GET epmz`. HTML protocol is stored as a `docs` archive instance (`archimed_epmz`) bound to the client, and the full HTML is kept in `base_archimed_epmz`. Live FreeSaaS medcards after cutover are kept in `docs`. |

Rules:

- `[import] data_mode=pseudonymized` always wins: CRM fields only, EPMZ is not requested.
- `fields[]` on `GET medcards` shrinks with the scope.
- Lowering the scope does not erase passport/EPMZ already stored. Cleanup needs a separate explicit purge.
- Raising the scope to `identity` or `clinical` requires confirmation.
- SoT and `data_scope` are independent.

Full leave from ArchiMed+: SoT=`freesaas`, `data_scope=clinical`, re-pull identity + EPMZ, then `pull_enabled=0`. Tables stay (`uninstall.strategy=leave_tables`).

## Enable

```bash
cp modules/archimed/config.example.ini cfg/modules/archimed.ini
php bin/freesaas.php module enable archimed --format=json --accept-risk
php bin/freesaas.php migrate run --module=archimed --format=json
```

Ini: `transport`, `connection_code`, `api_base_url`, `api_id`, `api_secret`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, `delete_reason_id`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `branches`, `booking`, `docs`, `egisz`.

Id map: `SOURCE=archimed`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name. A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal, not `base_clients`.

## Pull

1. `action=refs` — buildings, departments, rooms, doctors (map-only), services, groups, doctor-services, talon statuses.
2. `action=clients` — `GET medcards` with `fields[]` for the current scope.
3. `action=schedule` — `GET talons` (`withDeleted=1`) → `base_events`; status «Убыл» / completed → procedure via `talons/{id}/talonservices`.
4. `action=workweeks` — `GET intervals` → `WorkweeksRepository::assign`.
5. `action=payments` — `GET accounts` + `accountcontents` → procedures; cash moves only if ledger account and type are set.
6. `action=clinical` — `GET epmz` per mapped card; skipped unless effective scope is `clinical` and `docs` is on.

Cron: refs 60m, clients/schedule 15m, workweeks/payments/clinical 60m, outbox 5m.

## Push

- Clients: `clients.created/updated` → `POST medcards` or contacts if the card already exists.
- Visits with SoT=`freesaas`: create / reschedule (`PUT`) / cancel (`DELETE`).
- Storefront with SoT=`archimed` and `push_enabled=1`: `booking.book.after` → `POST talons`.
- Echo guard: `sync_origin=archimed`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/archimed?format=json'
curl -sS -b jar.txt -X POST 'https://example/archimed?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/archimed/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/archimed/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/archimed/jobs/*` with `X-Archimed-Token` or `?token=`.

## Cutover

1. Stub ping and dry-run pulls.
2. Live keys, soak on `data_scope=crm`, `appointment_sot=archimed`, `push_enabled=0`.
3. Turn on client push.
4. Flip SoT to `freesaas`.
5. Raise `data_scope` to `identity`, re-pull.
6. Enable `docs`, raise to `clinical`, pull EPMZ.
7. `pull_enabled=0`; the module may be disabled. Tables stay.

## First live base (later)

- How the gateway reaches the clinic database.
- Whether `changedate` / `update_datetime` filters actually work; otherwise fall back to a visit-date window.
- Which talon statuses the clinic treats as arrived / rendered.
- Required medcard fields (patronymic, birth date, info source).
- Whether `accountcontents` lists every rendered service, or some live only on `talons/{id}/talonservices`.
- Request rate limits (not in the public docs).
- How `medcards.documents` map to a Russian passport.
- Whether EPMZ HTML is usable as an archive (encoding, attachments, volume).
