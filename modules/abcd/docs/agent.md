# Service matrix (`abcd`)

Classify catalog services by **volume** (share of period revenue) and **contribution margin** for a month. Direct cost model: consumption norms × material unit cost + specialist pay from rates.

Maturity: **alpha**. Expect instability; diagnose and repair locally when needed.

## Enable

```bash
php bin/freesaas.php module enable abcd --accept-risk --format=json
# Soft: norms, rates, stickers (unit cost), budget (sheet link)
```

Copy [`modules/abcd/config.example.ini`](../../modules/abcd/config.example.ini) → `cfg/modules/abcd.ini` to set cutoffs (`median` or `0..1`).

## Cost model

- **Materials:** per `procedure_types.COGS_MODE` — `norms` = `base_good_defaults` × unit cost; `actual` = sticker writeoffs; `dps` = trailing-12-month average of purchase DPS (`ID_ACT_IN`) tagged with `ID_PROCEDURE_TYPE`, then one month of that average split across services of that type by this month’s type revenue. **Untagged (type 0) purchases are not allocated into service rows** — shown as matrix KPI `shared_materials_monthly`; revenue-share of shared stays on `/finance/directions`. Empty norms soft-falls to `dps`.
- **Specialist pay:** `round(SUMM × content[TYPE])` via `RatesRepository` (same fraction model as `procents`).
- **Contribution:** revenue − materials − pay. **Margin %** = contribution / revenue.
- **Volume share:** service revenue / period revenue of services with `ID_GOOD > 0`.

Classes A–D use volume and margin cutoffs (default: median of services with revenue).

## UI & hooks

- `/abcd?ym=YYYY-MM` — matrix + table; service picker (any enabled non-material) → drill
- `/abcd/services/{id}?ym=` — service drill-down; with no sales → **estimate** from list price. Query: `mat_alloc=roll12|last30|off` (shared DPS as separate unit line), `fee_id` (remittance `FEE_PERCENT`, `0`=off), `rate_mode=avg|op:{userId}` (eligible rates only: no ban, rate in (0,1])
- `/abcd/reconcile?year=YYYY` — year rollup vs `/finance/directions` by procedure type
- `/abcd/settings` — cutoffs (`abcd.manage` + director capability)
- `procedures.edit.sections` — panel on a journal line
- `procedures.list.row` — class badge
- `budget.sheet.blocks` — link to `/abcd` for the sheet month

## Agent ops

- `abcd.matrix` — `GET /abcd`
- `abcd.service` — `GET /abcd/services/{id}`
- `abcd.reconcile` — `GET /abcd/reconcile`
- `abcd.settings.get` / `abcd.settings.save` — `GET|POST /abcd/settings`

No owned tables in v1 (on-the-fly calculation).
