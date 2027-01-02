# Adenta (dual-run)

Product module `adenta`: dual-run bridge to Adenta Professional (`adenta.pro`).

Adenta has **no clinic REST server**. The Windows program stores the database on the clinic LAN. The official integration module sends **outbound web-scripts** (GET, POST or FILE) with macros.

Public contract ([adenta.pro/isc](https://adenta.pro/isc)):

- Configure scripts under Сервис → Вэб-скрипты, then bind them to a journal on add / edit / delete
- Official examples:
  - patients: `{=Пациент.ФИО}`, `{=Пациент.ТелМоб}`, `action` 1 create / 2 edit / 3 delete
  - visits: `{=Прием.№}`, `{=Прием.Дата}`, `{=Прием.Итог}`, `{=Прием.Врач}`, `{=Пациент.ФИО}`, `{=Пациент.ТелМоб}`, `{=Прием.Диагноз}`
  - payments: `{=Ордер.Дата}`, `{=Ордер.Сумма}`
- FILE is preferred for Cyrillic. The clinic may set a success keyword; this hook always answers `Success`
- `api.adenta.ru` is the vendor SMS gateway, not a clinic data API
- DBMS structure is local. Third-party LAN gateways are out of scope
- There is no documented write-back into Adenta

This module **is** the web-script endpoint: `{site}/adenta/hook?journal=patients|visits|payments&action=1|2|3&token=…`

This module drops `Прием.Диагноз` (no clinical scope).

Until a clinic token exists, keep `transport=stub`. Stub ping stores a fixture journal with invented names.

## SoT

| `appointment_sot` | New visits | Mirror |
|-------------------|------------|--------|
| `adenta` (default) | Create in the MIS | FreeSaaS imports the last journal snapshot from web-scripts. Local calendar creates are **not** written back. |
| `freesaas` | Create in FreeSaaS calendar | Official web-scripts cannot create an Adenta visit. Keep SoT on Adenta until a write API exists. |

Never run both UIs as writers.

`push_enabled=0` until pull soak. Outbox flush marks rows done without a remote write.

## Data scope

`data_scope` in `cfg/modules/adenta.ini` (settings: `SUPERADMIN_ACCESS`):

| Scope | Pull |
|-------|------|
| `crm` (default) | Name and phone from the published macros. Extra CRM fields only if the clinic adds them to the script. |
| `identity` | Kept for a later gateway. Official examples do not send passport fields. |

Rules:

- `[import] data_mode=pseudonymized` always wins.
- Lowering the scope does not erase fields already stored.
- Raising the scope to `identity` requires confirmation.
- SoT and `data_scope` are independent.

## Enable

```bash
cp modules/adenta/config.example.ini cfg/modules/adenta.ini
php bin/freesaas.php module enable adenta --format=json --accept-risk
php bin/freesaas.php migrate run --module=adenta --format=json
```

Ini: `transport`, `connection_code`, `integration_key`, `pull_enabled`, `push_enabled`, `appointment_sot`, `data_scope`, ledger account/type, `worker_token`.

Soft deps: `import` (id map + ImportApply), `calendar`, `workweeks`, `ledger`, `booking`.

Id map: `SOURCE=adenta`, `TENANT` = `connection_code`.

Doctors are **not** created as users: map to existing staff by full name (`Прием.Врач`). A visit without a mapped doctor and without `default_operator_id` is skipped. A card without a phone goes to the error journal.

Suggested clinic scripts (FILE or GET):

```
{site}/adenta/hook?journal=patients&action=1&token=TOKEN&p1={=Пациент.ФИО}&p2={=Пациент.ТелМоб}
{site}/adenta/hook?journal=visits&action=1&token=TOKEN&p1={=Прием.№}&p2={=Прием.Дата}&p3={=Прием.Итог}&p4={=Прием.Врач}&p5={=Пациент.ФИО}&p6={=Пациент.ТелМоб}
{site}/adenta/hook?journal=payments&action=1&token=TOKEN&p1={=Ордер.Дата}&p2={=Ордер.Сумма}&p5={=Пациент.ФИО}
```

Bind the same URLs with `action=2` and `action=3` for edit and delete.

## Pull

1. `action=refs` — unique doctor names from visit events (map-only).
2. `action=clients` — patient journal events.
3. `action=schedule` — visit journal events → `base_events`; delete removes the mapped event.
4. `action=workweeks` — doctor-day from visits → `WorkweeksRepository::assign`.
5. `action=payments` — payment journal events; cash moves only if ledger account and type are set.

Cron: refs 60m, clients/schedule 15m, workweeks/payments 60m, outbox 5m.

On stub, ping writes the fixture journal so dry-run pulls have data before Adenta is configured.

## Push

Adenta never receives an outbound REST write from FreeSaaS.

- Client and visit changes may enqueue outbox rows. Flush marks them done without a remote write.
- Echo guard: `sync_origin=adenta`.

## Agent JSON (session)

Same routes as UI; `?format=json`. Settings require `SUPERADMIN_ACCESS`.

```bash
curl -sS -b jar.txt 'https://example/adenta?format=json'
curl -sS -b jar.txt -X POST 'https://example/adenta?format=json' -d 'action=ping'
curl -sS -b jar.txt -X POST 'https://example/adenta/import?format=json' -d 'action=refs&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/adenta/import?format=json' -d 'action=clients&dry_run=1'
```

Jobs: `/adenta/jobs/*` with `X-Adenta-Token` or `?token=`.

Inbound Adenta calls use `?token=` or `X-Adenta-Hook-Token`. On stub an empty token is accepted.

## Cutover

1. Stub ping and dry-run pulls.
2. Live token, clinic scripts pointing at `{site}/adenta/hook`, soak on `appointment_sot=adenta`, `push_enabled=0`. Wait for the first patient or visit hook.
3. Keep new visits in Adenta. Official web-scripts cannot create visits from FreeSaaS.
4. `pull_enabled=0`; the module may be disabled. Tables stay (`uninstall.strategy=leave_tables`).

## Limits of the official web-script contract

- Events fire when a journal row is saved. There is no historical dump unless the clinic re-saves rows or exports another way.
- Published patient macros are FIO and mobile phone. Email, birth date and passport are not in the examples.
- Visit diagnosis is received only if the clinic adds the macro; this module drops it.
- There is no free-slot export and no write-back.
- Full historical dual-run needs the clinic LAN database or a later official export.
