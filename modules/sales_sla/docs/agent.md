# Sales control SLA (`sales_sla`)

Universal sales-control kernel over CRM deals: how fast a new deal gets its first touch, how many activities are overdue, and how pipelines convert. No Bitrix dependency; works on native `crm` data (including deals imported by the bridges).

Maturity: **alpha** — expect instability; be ready to diagnose and repair.

## Enable

```bash
php bin/freesaas.php module enable sales_sla --accept-risk --format=json
cp modules/sales_sla/config.example.ini cfg/modules/sales_sla.ini   # optional, default sla_hours=4
```

Requires `crm` (≥ 0.7.0 for `base_crm_activities`). Soft: `acquisition` (link to the inquiry journal), `security` (link to the staff workday).

## Permissions

| Permission | Sees |
|------------|------|
| `sales_sla.view` | Own deals only (`responsible_user_id` = caller) |
| `sales_sla.team` | Whole team + `?user_id=` filter (options = distinct responsibles of the deals) |

Grant `sales_sla.team` to managers via explicit `permissions[]`; never via `SUPERADMIN_ACCESS`.

## Dashboard `/sales-sla`

Query: `date_from`, `date_to` (inclusive, default last 30 days), `user_id` (team only). Period filters deals by `created_at`.

| KPI | Definition |
|-----|------------|
| New deals | Deals created in the period (+ top sources) |
| First-touch SLA | Hours from `created_at` to the earliest of: a deal note (`base_crm_notes`), an **outbound** communication (`base_crm_communications`), a **completed** activity (`base_crm_activities.done_at`). Share within `sla_hours`, avg/median, untouched, untouched past SLA. Computed over the latest 5000 deals of the period |
| Overdue activities | Open activities with `due_at` in the past, **as of now** (not period-bound); `null` when `base_crm_activities` is missing (CRM desk off / not migrated) |
| Conversion | Deals created in the period grouped by current stage semantic: `S` won, `F` lost, `P` in progress; win rate = S/(S+F) and S/all, per pipeline |

Missing optional CRM tables degrade the metric instead of failing.

## Config

`cfg/modules/sales_sla.ini` → `[sales_sla] sla_hours` (1–720, default 4). No own tables, so there is no migration; the module is a pure read model.

## Agent op

`sales_sla.dashboard` — `GET /sales-sla?format=json[&date_from=&date_to=&user_id=]`; returns `new_deals`, `first_touch{}`, `overdue`, `conversion{}`, `by_pipeline[]`, `by_source[]`, `sla_hours`, `scope` (`own|team`).
