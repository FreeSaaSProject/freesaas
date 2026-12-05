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

- **Materials:** `base_good_defaults` for the service product × unit cost (average receipt `PRICE/QTY_QTYU_RATE` when stickers are on; else catalog `price`; else 0 + incomplete flag).
- **Specialist pay:** `round(SUMM × content[TYPE])` via `RatesRepository` (same fraction model as `procents`).
- **Contribution:** revenue − materials − pay. **Margin %** = contribution / revenue.
- **Volume share:** service revenue / period revenue of services with `ID_GOOD > 0`.

Classes A–D use volume and margin cutoffs (default: median of services with revenue).

## UI & hooks

- `/abcd?ym=YYYY-MM` — matrix + table
- `/abcd/services/{id}?ym=` — service drill-down (norm lines, weighted rate)
- `/abcd/settings` — cutoffs (`abcd.manage` + director capability)
- `procedures.edit.sections` — panel on a journal line
- `procedures.list.row` — class badge
- `budget.sheet.blocks` — link to `/abcd` for the sheet month

## Agent ops

- `abcd.matrix` — `GET /abcd`
- `abcd.service` — `GET /abcd/services/{id}`
- `abcd.settings.get` / `abcd.settings.save` — `GET|POST /abcd/settings`

No owned tables in v1 (on-the-fly calculation).
