# Infodent (dual-run)

Product module `infodent`: dual-run bridge to the Infodent MIS through the Infoclinica.RU portal.

Infodent has no own REST. Exchange is:

- XML CRM `POST https://api.infoclinica.ru/api/xml` (client cert, `X-Forwarded-Host: {clinic}.infoclinica.ru`, `MSH.99` = filial)
- optional BI JSON `POST https://api.infoclinica.ru/api/dbproxy` (`BI_PAYMENTS`)
- public clinic JSON without patients (not used for CRM)

There are no webhooks. The clinic must open the full change feed. Requests to one clinic are sequential (module lock).

Until a clinic certificate exists, keep `transport=stub`. Stub fixtures follow crm-schedule examples.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `infodent` (default) | Create in the MIS | FreeSaaS pull. Local calendar creates are **not** pushed. When `push_enabled=1`, storefront/bot booking (`booking.book.after`) writes `SCHEDULE_REC_RESERVE`. |
| `freesaas` | Create in FreeSaaS calendar | Outbox → `CLIENT_ADD` / `SCHEDULE_REC_RESERVE` / `SCHEDULE_REC_REMOVE` |

Never run both UIs as writers.

`push_enabled=0` until pull soak.

## Enable

```bash
cp modules/infodent/config.example.ini cfg/modules/infodent.ini
php bin/freesaas.php module enable infodent --format=json --accept-risk
php bin/freesaas.php migrate run --module=infodent --format=json
```

Ini: `transport`, `clinic_host`, cert paths, `pull_enabled`, `push_enabled`, `appointment_sot`, `bi_enabled`, `keep_identity`, `keep_clinical`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `catalog`, `procedures`, `workweeks`, `ledger`, `branches`.

Id map: `SOURCE=infodent`, `TENANT` = clinic host.

## Pull

1. `action=refs` — filials, doctors (map to existing staff by name, do not create users), price list, departments.
2. `action=clients` — `CLIENTS_CHANGE_LIST` / `ACCEPT`. No phone → error journal, not `base_clients`. Dual-run default (`keep_identity=0`): passport, SNILS, addresses, workplace and COMMENT are dropped after parse. `keep_identity=1` (full switch): passport and addresses go to `base_clients`; SNILS to `egisz` / medcard profile; workplace to medcard profile. Needs `docs` and/or `egisz` for SNILS and workplace.
3. `action=schedule` — `SCHEDULE_CHANGE_LIST`: visits → `base_events`; `TREATRESULTCODE=1` → procedures via ImportApply; `CHANGEOP=2` deletes the event. Dual-run default (`keep_clinical=0`): diagnoses and HTML protocols are dropped. `keep_clinical=1`: diagnosis and protocol land on the `docs` visit sheet.
4. `action=workweeks` — `DOCT_SCHEDULE` → `WorkweeksRepository::assign`.
5. `action=payments` — `BI_PAYMENTS` → cash_moves/refunds only if ledger account and type are set.

Repeat ImportApply skips an already mapped procedure; visit edits live in the calendar importer.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/infodent?format=json'
curl -sS -b jar.txt -X POST 'https://example/infodent?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/infodent/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/infodent/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/infodent/jobs/*` with `X-Infodent-Token` or `?token=`.

## Live access (phase 0)

Clinic on the portal, paid CRM option, vendor client SSL cert, full change-feed permission, MIS version. Portal specs are written for Infoclinica; confirm Infodent methods on the first live clinic.

The FDI tooth chart is not in this bridge. Keep it in Infodent during dual-run. For a full switch, enable the optional `dental` module, turn on `keep_identity` and `keep_clinical` (plus `docs` for protocols and workplace), re-pull the change feed, then turn `infodent` off.

Leave `keep_identity` and `keep_clinical` off on stands that only mirror Infodent: unused identity and clinical fields never enter FreeSaaS tables.
