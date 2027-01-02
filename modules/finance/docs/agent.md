# Financial reports

Product module `finance`: managerial finance reports (balance, ODDS, P&L) from ledger DPS. Requires ledger. Soft-depends on funds for FUND_MATRIX. Read-only reporting — does not replace ledger or banks.

## Enable

```bash
php bin/freesaas.php module enable finance --format=json
```

Or `[modules] finance=1` in `cfg/config.ini`.

Permissions: `finance.view`.

## Dependencies

- Requires: `core`, `ledger`
- Soft: `funds`, `procedures` / `catalog` (accrual revenue by procedure_type), `orders`, `certificates`

## Human UI

| Path | Role |
|------|------|
| `/finance/balance` | Classic ODDS + P&L + balance (+ funds/accounts/ratios), **same period columns**. Optional `opiu_mode=cash\|accrual` changes **P&L only**; balance sheet retained earnings always from cash P&L so A=L holds. |
| `/finance/directions` | **Separate** report: rows = `procedure_types`, columns = same year/month periods. Light builder (no ODDS/balance). |
| `/finance/opiu` | JSON twin for P&L; humans redirect to `/finance/balance`. |
| `/finance/opiu/drill` | Cell drill → procedures/moves. Direction breakdown: `line=dir_rev_{procedure_type_id}` / `dir_dps_{id}`. |
| `/finance` | Redirect to `/finance/balance`. |

Directions are **not** embedded into the balance page (they replace the P&L cut and use a different row axis). Link from the balance mode strip + own rail menu item.

DPS edit (`/ledger/moves/{id}/edit`): optional accrual spread (1–24 months) + optional direction = procedure type (`ID_PROCEDURE_TYPE`).

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`.

| Op | Method | Path |
|----|--------|------|
| `finance.balance` | GET | `/finance/balance` |
| `finance.directions` | GET | `/finance/directions` |
| `finance.opiu.get` | GET | `/finance/opiu` |
| `finance.opiu.drill` | GET | `/finance/opiu/drill` |

```bash
curl -sS -b jar.txt 'https://example/finance/balance?opiu_mode=accrual&format=json'
curl -sS -b jar.txt 'https://example/finance/directions?year=2025&format=json'
curl -sS -b jar.txt -o directions.xlsx 'https://example/finance/directions?year=2025&export=xlsx'
```

## Source rules (accrual vs cash)

| Topic | Cash | Accrual |
|-------|------|---------|
| Operating revenue | Cash DPS income leaves with a parent, direction `+1`, `odds_type=1`, `EXCLUDE_PL=0`, not an asset sale. Roots and direction `0` never become report lines. Classes `2` and `3` stay out of the operating total. Chart skeleton: [ledger-chart.md](../../ledger/docs/ledger-chart.md) | Procedures by `DTSTART` (+ soft cert spend → type 0 until mapped). Website `base_orders` are not accrual revenue (`cashComplete` = pipeline; conversion writes procedures). Non-operating cash inflows of class `2`/`3` are not added back into accrual revenue |
| Costs | Cash DPS expense leaves with a parent and direction `-1`, class `1`, `EXCLUDE_PL=0` | DPS with spread when `ACCRUAL_MONTHS>1`, else `DT` |
| Refunds | In ODDS and cash P&L (net); flag is for pairing/UI | Accrual costs: refund lines skipped in spread; operating revenue from procedures |
| Direction | optional `ID_PROCEDURE_TYPE` | same id = procedure_type. Untagged DPS (variable + fixed) and untagged materials are spread to typed directions by revenue share; empty «shared» row is omitted |
| Payroll on `/finance/directions` | Accrued = operator `content` % (skip staff `IS_HIDDEN` / equipment) + admin `content_terminal` %; + `IS_PAYROLL_BURDEN` cash tax pro-rata; cash `FOT_KIND` excluded from direct DPS (gap in `meta.payroll`). Yearly buckets (`year=0`) expand to months internally so accrued/burden still compute | Same builder (procedure DTSTART axis) |
| Materials on `/finance/directions` | Per `procedure_types.COGS_MODE`: `norms` → AbcdCost; `actual` → sticker outs (`ID_PROC`); `dps` → purchase move types (`ID_ACT_IN_ENABLED`) by `ID_PROCEDURE_TYPE`. Empty norms soft-falls to `dps`. Untagged materials (type 0) spread to typed directions by revenue share. Purchase DPS stay out of the Direct DPS column (materials only in `dps` mode) | Soft `procedures` / `abcd` / `stickers` / `ledger` |
| Certificates (accrual revenue) | Soft: `base_certificate_ledger` **spend** (redeem), not issue | Soft `certificates` |
| Bonuses | Soft liability on balance (`bal_bonus_liab`); accrual P&L: accrue / spend release / breakage; cron `bonuses.expire` | Soft `bonuses` |

## Notes

- Soft `funds` for FUND_MATRIX.
- No mandatory `base_finance_directions` dictionary — use procedure types.
- `base_opiu_overrides` for manual line patches (badge on P&L).
- Soft `rates`: without it, directions keep tagged DPS only (no Accrued%).
- Reconcile ABCD↔directions: `/abcd/reconcile?year=YYYY` when `abcd` is on.
