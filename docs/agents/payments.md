# Settlements

Product module `payments`: Enable for paying specialists and settlement docs. Soft-used by ledger (auto-DPS) and the spa instance pack. Use with contracts for pay CTAs. Payroll side of staff pay. Catalog maturity: `beta`.

## Enable

```bash
php bin/freesaas.php module enable payments --accept-risk --format=json
```

Or `[modules] payments=1` in `cfg/config.ini`.

Permissions: `payments.view`, `payments.edit`, `payments.delete`.

## Dependencies

- Requires: `core` >=0.3.0
- Soft: `ledger`, `bots`, `procents`, `procedures` (day pay calc), `contracts`

## Tables

| Table | Role |
|-------|------|
| `base_payments` | Owned by `payments` |
| `base_payment_move_links` | Owned by `payments` |

Exclusive ownership in `module.json` → `tables` (uninstall DROP). Alters `base_admin_statuses.PAY_DAILY` (not owned).

## Human UI

- `/payments` — staff settlements.
- `/payments/transfer/new` — staff-to-staff transfer (oper transfer / "peremeshchenie"): debit `ACCOUNT=0` + `ID_USER_TO`, credit paired-move DESCR template (legacy twin-leg marker around `#{descr}#` — see payments transfer). Requires `payments.edit` and `CAN_SEE_SUM_OTHERS`. Delete either leg removes both.
- `/payments/settings` — payroll settings (superadmin): auto commission accrual, daily payroll (`day_pay_*` in `payments.ini`), salary hide gates (`hide_salary_unread_news`, `hide_salary_unread_reviews`, `hide_salary_apply_superadmin`), soft contracts `deadline_penalty` + `auto_pay_on_work_accept` / `auto_pay_on_audio_contract`.
- Salary hide (oper-style): when enabled, unread feed items and/or unviewed poll reviews block salary amounts in the calendar day footer, `/payments`, `/procents`, and the shift-salary bot until the viewer clears them. Superadmin is exempt unless `hide_salary_apply_superadmin=1`. Helper: `SalaryVisibility`.
- Role edit: flag **Daily payroll** (`PAY_DAILY`) on `base_admin_statuses`.
- Contract pay CTA when contracts enabled; auto-DPS when ledger on.

| Path | Permission |
|------|------------|
| `/payments` | `payments.view` |
| `/payments/transfer/new` | `payments.edit` (+ see others) |
| `/payments/settings` | `SUPERADMIN_ACCESS` |

## Daily payroll (`DayPayroll`)

Role flag `PAY_MONTHLY_NO_CALENDAR=1` (status checkbox «Процент ЗП без учёта смен») switches a daily-pay role to percent-only: `DayPayroll::syncOperatorUnlocked` refreshes the current- and previous-month `% МЕСЯЦ` lines via `ProcentsPaymentSync::syncStaffCurrentMonthUnlocked`, no day accruals and no `day_pay_min_pay` floor are written, and `ProcentsRepository::report` ignores shift fix for that staff. `PAY_DAILY` stays on for cash requests (balance from `base_payments`). Months older than the previous one are not auto-synced — enter them manually.

For staff whose role has `PAY_DAILY=1`:

1. Opening `/payments` (one staff) or the staff bot runs `DayPayroll::syncOperator` — upserts day lines with the legacy day-payroll DESCR prefix (see payments module / DayPayroll) plus `{j.m.Y}` from procents day totals (floor + `day_pay_min_pay`). Window: **current month**, plus **previous month only if that month has no monthly `% …`** (so the 31st is still closed on the 1st for pure PAY_DAILY). Older months never auto-backfill — bulk «Recalculate day accruals» for selected rows.
2. Monthly `% {MONTH} YYYY` sync is **skipped** for these staff.
3. Cash request on `/payments` (and optionally bot `shift_salary`): pick issuer shift day (≥ today+2) + issuer; PIN shown in UI; confirm on the same page (issuer role) or bot `day_payroll_issuer`.
4. Settings: `day_pay_min_pay`, `day_pay_payout_account_id`, `day_pay_issuer_status2`.

Machine DESCR prefixes keep legacy history markers for day payroll and FL payout (see payments module / DayPayroll — do not invent new Russian prefixes).

One-shot cleanup if day lines were backfilled alongside monthly `%`:

```bash
php bin/data-migrate.php --module=payments --id=purge_day_accruals_with_monthly
```

Then remove that migrator from `module.json` / `migrators/` after all envs have run it.

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops`.

```bash
curl -sS -b jar.txt 'https://example/payments?format=json'
curl -sS -b jar.txt 'https://example/payments/settings?format=json'
```

## Notes

- Links to ledger moves via `/payments/move-links/{moveId}`.
- Soft from `procents`: when `auto_procent_accrual=1` and one monthly staff is selected, upserts `% {MONTH_RU} {YYYY}` (payroll fund / FOT). Toggle on `/payments/settings`.
- Soft from `contracts`: `deadline_penalty` edited here (writes `cfg/modules/contracts.ini`). Legacy `/contracts/settings` redirects here.
- `auto_pay_on_work_accept=1`: after contract accept work, `PaymentsRepository::createFromContractComment` (ACCOUNT=0, deadline penalty; create-only if missing). `auto_pay_on_audio_contract=1`: staff_reports / cyclic LLM use `syncFromContractComment` (create if missing, update sum/dir if offer changed, delete if offer cleared, leave alone if same). Both default off.
- Staff transfers stay on `ACCOUNT=0` (no DPS). Monthly «Internal» subtotal still counts all `ACCOUNT=0` write-offs, not only transfers.
