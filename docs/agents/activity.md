# Staff Activity (`activity`)

Optional compact journal of staff actions across FreeSaaS: client/deal card touches, inbound/outbound calls, record creates/updates/deletes, workday span and active minutes (excluding idle pauses), plus eternal daily rollups for `bi` and AI agents.

Maturity: **beta**.

## Enable

```bash
php bin/freesaas.php module enable activity --accept-risk --format=json
# Grant activity.view to managers/directors who inspect staff workdays.
```

## Owned tables & storage model

- `base_activity_targets` — `SMALLINT` lookup dictionary `(MODULE, ENTITY)` (~30–80 rows total).
- `base_activity_log` — narrow integer event stream (~115 B/row with indexes; pruned after `raw_ttl_days`, default `90`).
  - `OP`: `1=view`, `2=create`, `3=update`, `4=delete`, `5=call_in`, `6=call_out`, `7=status_change`, `8=comment`, `9=bulk`.
  - `CHANNEL`: `1=ui`, `2=agent_mcp`, `3=bot`.
- `base_activity_days` — eternal `1 row = staff × date` (`FIRST_TS`, `LAST_TS`, `SPAN_MIN`, `ACTIVE_MIN`, `CLIENTS_TOUCHED`, `DEALS_TOUCHED`, `ENTITIES_TOUCHED`, `CALLS_CNT`, `CREATES_CNT`, `UPDATES_CNT`, `VIEWS_CNT`, `TOTAL_ACTIONS`).
- `base_activity_daily` — eternal `(YMD, ID_USER, ID_TARGET, OP)` breakdown (`EVENTS_CNT`, `UNIQUE_ENTITIES`).

## Capture architecture

1. **Layer 1 (`EventBus` domain hooks):** exact semantic capture on `clients.*`, `acquisition.call.*` (skips silent `calendar`/`site` auto-stubs), `crm.*`, `calendar.event.saved`, `orders.*`, `procedures.*`, `ledger.moves.*`, `docs.instance.*`, `comments.created`, `core.entity.deleted`, `core.bulk.executed`, plus open `activity.record` (`['module' => '...', 'entity' => '...', 'op' => '...', 'entity_id' => ...]`).
2. **Layer 2 (`Router` fallback):** covers mutations (`POST` ending in PRG `redirect()` without error flash or `AgentHttp::emit` `ok:true`) across all other modules when Layer 1 did not emit, plus session-deduplicated (`_activity_seen` LRU, default `600`s) `GET` opens of `{id}` entity cards.

## Cron jobs

- `activity.rollup` (`every: 30` min) — refreshes `base_activity_days` and `base_activity_daily` for today and yesterday.
- `activity.prune` (`daily_at: "03:40"`) — finalizes recent rollups and prunes `base_activity_log` older than `raw_ttl_days` in bounded `10 000`-row batches.

## Agent ops (Surface B — staff session / MCP)

- `activity.summary.list` — `GET /activity?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD[&user_id=N]` (`activity.view`)
- `activity.day.timeline` — `GET /activity/day?user_id=N&date=YYYY-MM-DD[&limit=300]` (`activity.view`) — minute-by-minute workday reconstruction with `hourly[0..23]`, `breakdown[]`, and `timeline[]` (`gap_sec`, `url`).
- `activity.settings.get` / `activity.settings.save` — `GET|POST /activity/settings` (`activity.manage` + `SUPERADMIN_ACCESS`; `action=save|rollup|prune`).

## BI datasets & shipped recipes

Contributed when `activity` is enabled:

- Datasets: `activity_days` (`date_ymd`), `activity_daily` (`date_ymd`), `activity_targets`, `activity_log` (`inclusive_dt`).
- Shipped recipes (`modules/activity/recipes/bi/`): `staff_workday_kpi`, `staff_entity_mix`.
