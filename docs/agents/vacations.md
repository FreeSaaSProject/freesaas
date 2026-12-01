# Vacations

Product module `vacations`: Enable for staff vacation register, a self-service date wizard and approvals. Depends only on core. Soft `bots` for group reminders; soft `calendar` for the «О: …» day marker. Payroll rail group (with rates / payments). Catalog maturity: `release`.

Only leave is tracked: `ID_TYPE` 1 paid, 2 unpaid (staff request it in the wizard; the edit form is manager only). Working periods (`ID_TYPE=3`) are not used; migration `002_drop_working_periods` deleted them.

## Enable

```bash
php bin/freesaas.php module enable vacations --format=json
```

Or `[modules] vacations=1` in `cfg/config.ini`.

Permissions: `vacations.view`, `vacations.edit`, `vacations.delete`.

## Dependencies

- Requires: `core` >=1.0.0
- Optional: `bots` (group remind), `assistant_groups` (chat_id hints in settings), `bi`

## Tables

| Table | Role |
|-------|------|
| `base_vacations` | Owned by `vacations` |

Exclusive ownership in `module.json` → `tables` (uninstall DROP).

## Human UI

- `/vacations` — leave register and sign workflow (menu: Payroll). Staff see only their own rows with `SHOW_USER=1`; managers (`CAN_SEE_SUM_OTHERS`) see everyone, paid/unpaid columns and colleague overlaps.
- `/vacations/book` — date wizard (oper parity): free N-day windows of a year with a length slider (1-day step between `wizard_min_days`=7 and `wizard_max_days`=28; the remainder after booking must be 0 or ≥ min, so 24 of 28 is refused; `max=21` forbids 28-day leave; `lengths` in JSON = allowed values), remaining days = `annual_limit` − planned, closed intervals (annual blackout periods, same-role colleagues' leave), confirm dialog. Creates a paid request (`ID_TYPE=1`, `DIRECTION=-1`, signature required). With `?type=2` (when `unpaid_enabled=1`) it switches to an unpaid request: first day + any number of days up to `unpaid_max_days` (default 60), no balance, blackout or colleague checks; refused only for the past or overlap with the user's own leave (`ID_TYPE=2`, `days_unpaid`, signature required). POST `type=2&start=YYYY-MM-DD&days=N`. Staff can withdraw their own unsigned paid or unpaid request.
- `/vacations/settings` — wizard limits + blackout periods and group remind (superadmin). Copy `modules/vacations/config.example.ini` → `cfg/modules/vacations.ini`.

| Path | Permission |
|------|------------|
| `/vacations` | `vacations.view` |
| `/vacations/book` | `vacations.view` (staff book for themselves; managers pick any `user_id`) |
| `/vacations/{id}/sign` | `vacations.view` (own row; any row needs `vacations.edit`) |
| `/vacations/{id}/withdraw` | `vacations.view` (own unsigned paid request only) |
| `/vacations/new`, `/vacations/{id}/edit` | `vacations.edit` + `CAN_SEE_SUM_OTHERS` (manual edit; managers only) |
| `/vacations/settings` | `vacations.edit` + `SUPERADMIN_ACCESS` |

Signature (`ID_USER_SIGN`) stores the signing unix time (table shared with oper).

## Group remind (cron)

Job `vacations.upcoming_remind` (`daily_at` from `remind_daily_at`, default `09:00`):

1. For each N in `remind_days_before` (default `5`), find rows with `DT_START` on today+N.
2. Filters: `remind_types` (default `1,2`), optional `remind_show_user_only`.
3. Enqueue via `BotSend` to `remind_chat_id` / `remind_platform` with `dedupe_key=vacations.remind.{id}.d{N}`.
4. Drain needs `bots` + staff Max/Telegram token (`bots.sends_drain`).

Test send: POST `/vacations/settings` with `action=test_remind`.

Force job:

```bash
php bin/freesaas.php cron tick --job=vacations.upcoming_remind --force --format=json
```

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops`.

| Op | Method | Path |
|----|--------|------|
| `vacations.list` | GET | `/vacations` |
| `vacations.get` | GET | `/vacations/{id}/edit` |
| `vacations.create` | POST | `/vacations/new` |
| `vacations.update` | POST | `/vacations/{id}/edit` |
| `vacations.slots` | GET | `/vacations/book` |
| `vacations.book` | POST | `/vacations/book` |
| `vacations.sign` | POST | `/vacations/{id}/sign` |
| `vacations.withdraw` | POST | `/vacations/{id}/withdraw` |
| `vacations.settings.get` | GET | `/vacations/settings` |
| `vacations.settings.save` | POST | `/vacations/settings` |

```bash
curl -sS -b jar.txt 'https://example/vacations?format=json'
```

## Notes

- List may be scoped to current user unless privileged (`CAN_SEE_SUM_OTHERS`; group drafts with `assistant_groups.group_read_unrestricted=1` read unscoped).
- `vacations.update` is a patch: send `id` + changed fields (`dt_start`/`dt_end` as `YYYY-MM-DD`); omitted fields keep stored values.
- Moving a vacation in the assistant: `workweeks` declares a relation, so shifts inside the new period are added as `workweeks.delete` steps of the same plan (one Confirm; needs `app.agent_allow_delete=1`).
- Message placeholders: `{acronym}` `{name}` `{start}` `{end}` `{days}`. Override via `remind_message` or i18n `vacations.remind.message`.
