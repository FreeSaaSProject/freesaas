# BI reports (`bi`)

JSON-recipe operational reports (director). **BI is the engine only** — datasets, domain derive steps, and shipped recipes are contributed by enabled product modules via EventBus (`bi.datasets`, `bi.derive_steps`, `bi.recipes`). Saving in the constructor writes a DB override in `base_bi_family_defs`. Live share links with TTL.

Surface B (staff session / MCP) — permission **`bi.manage`**. Runbook twin: UI `/bi`. Module catalog maturity: **beta**.

## Enable

```bash
php bin/freesaas.php module enable bi --accept-risk --format=json
# Grant role permission bi.manage (director / report owner).
```

Datasets appear in legend only when the owning module is enabled (and its table exists). Examples: `procedures` ← procedures, `workweeks` + `expand_shift_lanes` ← workweeks, `guests` ← terminals, `records` ← audio (+ enrich from audio_reports), `users_staff` ← core.

## Contrib contract (modules)

In owning `bootstrap.php`:

```php
EventBus::on('bi.datasets', [MyBiContrib::class, 'onDatasets']);
EventBus::on('bi.derive_steps', ...); // optional expand_* handlers
EventBus::on('bi.recipes', ...);      // optional shipped JSON path or inline recipe
EventBus::on('bi.filter_options', ...); // optional custom select sources
```

Use `BiDatasetCatalog::define($id, $label, $table, $moduleId, $extra)`. No arbitrary SQL. Duplicate dataset ids from different modules → runtime conflict.

### Embed from another module (`BiPanel`)

Hard-require BI when the screen is meaningless without the report:

```json
"requires": { "bi": ">=1.2.0", "core": ">=1.0.0" }
```

```php
// Host page (already gated by host permission):
BiPanel::render('masseur_shifts', [
    'year' => 2026,
    'month' => 3,
    'id_operator' => 12,
], ['skip_acl' => true]); // or default ACL = bi.manage

// Or data-only:
$report = BiPanel::run('clinic_load', $params, ['permission' => 'sales_sla.view']);
$html = BiPanel::html('clinic_load', $params, ['skip_acl' => true]);
```

Recipes stay in the owning module (`modules/<id>/recipes/bi/*.json` via `bi.recipes`). Soft home widgets may use `ModuleManager::isEnabled('bi')` + `class_exists('BiPanel')` instead of a hard require.

### Recipe `controls[]` (selectors)

When absent → legacy UI (period + operator/admin/product). When present → only declared controls:

```json
"controls": [
  { "type": "period", "grain": true },
  { "type": "select", "param": "id_operator", "label": "bi.run.operator", "options": "staff", "filter": "operator", "empty": "all" },
  { "type": "select", "param": "id_branch", "label": "bi.run.branch", "options": "branches", "filter": "branch" }
]
```

- `filter` maps to dataset `filters` short-key → SQL column; param convention `id_{key}` (or explicit `param`).
- Built-in `options`: `staff`, `admins`, `products`, `branches`, `accounts`, `sources`. Custom: EventBus `bi.filter_options` with `source` / `options[]`.

## Privacy-aware analytics (`privacy`, cohorts, retention, LTV)

Shipped in `procedures`: `client_retention_cohorts` (cohort × month offset, active clients, retention %), `client_ltv_repeat` (new clients, LTV, average check, visits per client, repeat rate by first-visit month). Both read only `procedures` (client = integer `id_user`; no name/phone is selectable in BI), run entirely inside FreeSaaS and use no external AI.

A recipe opts into small-group suppression with a top-level block:

```json
"privacy": { "k_min": 5, "subject": "id_user", "k_field": "clients" }
```

Rules, enforced by `BiRecipeEngine::applyPrivacy` once, before any renderer, XLSX export, share link, `/agent/bi/run`, `BiPanel` or MCP call sees a row:

- every frame a section reads (`from`, `items[].from`, `compare.from`, `spark.from`, …) must contain `k_field` — a `count_distinct` of the subject per group — and **no** per-person column (`subject`, `id_user`, `client_id`, `phone`, `name`, `email`, …); otherwise the run is refused (`privacy_subject_exposed:<frame>.<col>` / `privacy_k_field_missing:<frame>`), it does not degrade silently;
- rows with `k_field < k` are dropped; `meta.privacy` reports `k_min` and how many groups were hidden per frame, never who;
- `pivot` sections are not allowed (they read the dataset directly);
- effective `k = max(recipe k_min, [bi] k_min_floor)` — an instance raises the floor in `cfg/modules/bi.ini`, a recipe cannot lower it.

Building blocks: expression `month_diff([a, b])` (whole calendar months from `b` to `a`, the cohort offset), `{"period":"start"|"end"}` markers in `where` as well as `having`, query `select` bucket `month`, two-stage `group_by`. The first-visit month needs one query per client with `having` on `min(dtstart)`; keep client-level frames under the 50 000-row query cap (a month period on a big clinic is fine, the retention recipe hides the year grain for that reason).

Without suppression: the same two reports ship as `client_retention_cohorts_full` and `client_ltv_repeat_full` (no `privacy` block, small cohorts shown as is). They are listed in `ProceduresBiContrib::onRecipes`; an instance that wants only the guarded versions removes those two ids (and the files).

Limits (this is suppression, not anonymisation): differencing between overlapping reports, tiny cohorts joined with outside knowledge, and quasi-identifiers (rare service × date) can still single someone out; a person's presence in a group is not hidden. Pseudonymised or identified data stay personal data. The risk assessment belongs to the instance owner with a security specialist and a lawyer (see `docs/security/known-limitations.md`). Check: `php bin/check-sec-analytics.php`.

## Quick chart (`bi.chart.build`, `POST /bi/chart`)

One chart without a saved recipe; the assistant uses it to answer with a picture. `BiChart::build()` takes numbers from

- a dataset: `dataset` + `x` (`day|week|month|quarter|year` or a field), optional `value`+`agg` (no `value` = row count), `split` (series), `where[]`, `date_from`/`date_to`, `limit` (the rest is summed as «Other»). Needs `bi.manage`: datasets have no per-row access rules;
- or `labels` + `series[{name, values}]` that another tool returned (any staff user). This is the only way for data that must not become a dataset, such as the personal diary of `wellness`.

Own numbers (`labels` + `series`) carry `source`: `tool`, `web` (+ `source_url`) or `knowledge` (default); for the last two the origin is written under the chart.

Nothing is stored in `base_bi_family_defs`. The answer carries `rows`/`totals` for the model and `ui_block` for the page (see `modules/assistant/docs/agent.md`). Units are passed as `units`, because `format` selects the JSON answer.

A dataset tells quick charts what to leave out and how to name values:

```php
'chart' => ['where' => [['field' => 'linked_id', 'op' => '=', 'value' => 0]], 'note' => 'Excluded by default: transfers'],
'fields' => [['id' => 'direction', 'col' => 'DIRECTION', 'type' => 'int', 'values' => [1 => 'ledger.bi.income', -1 => 'ledger.bi.expense']]],
```

A condition of the caller on the same field replaces the default one. Datasets with a `period_field` are listed in the assistant prompt, so keep field lists short.

## Agent workflow (build → edit → run → share)

Two ways to deploy recipes:

| Surface | Auth | Paths |
|---------|------|-------|
| **A (preferred for remote agents)** | `X-FreeSaaS-Agent-Token` = `app.agent_token` | `/agent/bi/*` |
| **B (UI / MCP)** | staff session + `bi.manage` (or OAuth MCP) | `/bi/*` + CSRF on raw cookie POSTs |

### Surface A — platform token

```bash
TOK='…'  # app.agent_token
H=(-H "X-FreeSaaS-Agent-Token: $TOK" -H 'Accept: application/json' -H 'Content-Type: application/json')

# 1) Legend
curl -sS "${H[@]}" 'https://example/agent/bi/legend'

# 2) List / get
curl -sS "${H[@]}" 'https://example/agent/bi/families'
curl -sS "${H[@]}" 'https://example/agent/bi/family?id=masseur_shifts'

# 3) Validate (no write)
curl -sS "${H[@]}" -X POST 'https://example/agent/bi/family/validate' \
  -d '{"family_id":"my_report","name":"My report","recipe":{...}}'

# 4) Save (upsert base_bi_family_defs)
curl -sS "${H[@]}" -X POST 'https://example/agent/bi/family/save' \
  -d '{"family_id":"my_report","name":"My report","enabled":1,"recipe":{...}}'

# 5) Run
curl -sS "${H[@]}" -X POST 'https://example/agent/bi/run' \
    -d '{"family":"my_report","year":2026,"month":10}'
# Year grain (optional): "grain":"year" — bounds = full calendar year; month ignored for filters.
```

Period helpers in recipes: query `"period": false` skips auto date filter; `having` values `{"period":"start"}` / `{"period":"end"}` inject run bounds (for first-in-period). Select `{"bucket":"month","field":"dtstart","as":"month_start"}` (also `day|week|quarter|year`) aggregates by period without loading raw rows. Queries/derive/sections may set `"when":{"grain":"month"|"year"}` to match `ReportParams.grain`.

Percent of base: metrics/table/chart may set `"pct_of": "unique_patients"` (same frame/row) or metrics `"pct_of": {"from":"patients","field":"unique_patients"}`. UI shows `611 54%`. Chart series keep absolute points and add tooltip `%`; set `"as_pct": true` to plot 0–100 on that axis.

### Surface B — staff session

Always send `Accept: application/json` or `?format=json` with a staff session that has `bi.manage`.

```bash
# 1) List families
curl -sS -b jar.txt -H 'Accept: application/json' 'https://example/bi'

# 2) Legend (datasets / expr / derive / section types / examples) — instance-specific
curl -sS -b jar.txt -H 'Accept: application/json' 'https://example/bi/legend'

# 3) Load one recipe (shipped or DB override)
curl -sS -b jar.txt -H 'Accept: application/json' \
  'https://example/bi/families/masseur_shifts'

# 4) Validate (no write)
curl -sS -b jar.txt -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST 'https://example/bi/families/new' \
  -d '{"action":"validate","family_id":"my_report","name":"My report","recipe":{...}}'

# 5) Save (custom id or override shipped id)
curl -sS -b jar.txt -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST 'https://example/bi/families/new' \
  -d '{"action":"save","family_id":"my_report","name":"My report","enabled":1,"recipe":{...}}'

# 6) Run and read data (prefer report.sections; section_summary is a skim)
curl -sS -b jar.txt -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -X POST 'https://example/bi/work' \
  -d '{"action":"run","family":"masseur_shifts","year":2026,"month":10}'

# 7) Shares
curl -sS -b jar.txt -H 'Accept: application/json' 'https://example/bi/shares'
```

### Chart sections

Recipe `sections[]` may use `type: chart` (Apache ECharts 5.6, vendored under `modules/bi/assets/vendor/echarts/`, lazy-loaded by `bi.js` — never from a CDN):

```json
{
  "type": "chart",
  "title": "Daily trend",
  "width": "full",
  "chart_type": "area",
  "from": "day_frame",
  "x": "date",
  "series": [
    {"field": "fish", "label": "Sales", "chart_type": "bar"},
    {"field": "invites", "label": "Invites", "y_axis": "right"}
  ],
  "options": {"smooth": true, "height": "l", "palette": "ocean"}
}
```

`chart_type`: `line` | `bar` | `doughnut` | `area` | `pie` | `funnel` | `radar` | `gauge` | `heatmap` | `treemap` | `sankey`. Per-series optional `chart_type`, `y_axis` (`left`|`right`), `color`. Section `options`: `stacked`, `horizontal`, `smooth`, `show_values`, `height` (`s|m|l`), `palette`, `target`. Special charts use `value`/`y`/`source`/`target`/`group` as documented in `/bi/legend`. Engine fills `labels` + `datasets` (or `gauge` / `special`); Excel exports series as tables. UI boots charts after iframe inject (`biWorkDone` → ECharts).

### How to build a presentation dashboard

Use `legend.design_guide` and example `showcase_dashboard`. Practical order:

1. **KPI row** (`type: metrics`, `width: full`) — 3–4 items with `format`, `compare` + `good` (`up`|`down`), optional `spark` and `link`.
2. **Hero chart** (`width: full`, `height: l`) — one clear story (trend or mix).
3. **Detail pair** — two `half` charts or a chart + short text.
4. **Table last** — `format: int|money|dec1`, optional `bar` / `heat` for scanability.

Compare frames: set query `"period": "prev"` (previous month/year by grain) or `"period": "prev_year"`. Do not invent SQL.

### Outbound links into system sections

Never put a free-form URL in a recipe. Pick a target from `legend.link_targets` (owner modules publish via EventBus `bi.link_targets`).

```json
"links": [{
  "target": "procedures.list",
  "label": "Open journal",
  "params": {
    "date_from": {"period": "start"},
    "date_to": {"period": "end"},
    "id_operator": {"param": "id_operator"},
    "enabled": 1
  }
}]
```

Value kinds: literal; `{"period":"start"|"end"}` → `Y-m-d`; `{"param":"…"}` from run filters; `{"field":"col"}` from the row (table cell / chart click). Place on `sections.links[]`, `metrics.items[].link`, `columns[].link`, or `chart.link` (point click). Rendered as `target="_blank"`; omitted on guest shares; staff needs `Auth::can`; agent_token only checks the target module is enabled. Resolved `href` is in the report JSON for agents.

Audio dictionary hits (invites / tracking): datasets `record_instances` (period `DT_START`), `record_keys`, `record_dictionaries` — filter e.g. `record_keys.id_dict = 10` after joining keys. Counts are raw instance hits (same as `/audio/calendar` tracking), not SummaryRunner cooldown.

### Excel download

UI button "Download Excel" on `/bi/run` and share pages. Same access rules as a run (`bi.manage`, staff share, or guest share with rate limit):

- `GET /bi/work?action=xlsx&family=…&year=…&month=…[&share=…]`
- `GET /bi/s/{token}?action=xlsx&year=…&month=…`

Returns `.xlsx` (one sheet: title, period, then sections — metrics as label/value pairs, tables with header row, chart series as tables, text). Writer is pure PHP (`BiXlsxWriter`, no ext-zip). Agents should keep reading JSON from `/bi/work` or `/agent/bi/run`.

### Reading results

`bi.report.run` returns:

| Field | Use |
|-------|-----|
| `report.title` | Plain title from recipe |
| `report.sections[]` | **Source of truth** — `metrics` / `table` / `text` / `chart` (and pivot as table) |
| `section_summary[]` | Quick skim (row counts, metric counts, chart labels/series) |
| `html` | Optional UI HTML (escaped); agents should prefer `report` |
| `params` | Normalized year/month/filters |
| `stages` | Progress log from the engine |

### Editing rules for agents

- **Titles:** shipped recipe `title` may be an i18n key (`bi.recipe.*`, no spaces) — resolved via `ReportRegistry::displayTitle()` / locale. Custom DB recipes stay plain UTF-8 text. Column/metric labels and `text.body` remain plain constructor text.
- **`type: text`** bodies are validated (`BiText`): no HTML/PHP/event handlers/template injection; rendered with `e_nl`.
- **Expr `acronym`** = plain shortName text. **Expr `badge`** = safe token → colored `UsersRepository::badgeHtml` at render (also column `format: user_badge` + `user_field`).
- Ship overrides: save with a **shipped** `family_id` → DB override; `action=delete` + `def_id` restores the file from owning module.
- **Director (`SUPERADMIN_ACCESS`) on `/bi`:** `POST action=import` (multipart `recipe_file` or `recipe_json`) upserts a family; `POST action=delete&def_id=` removes a custom row or resets a shipped override. Same via agent ops `bi.family.import` / `bi.family.delete_list`.
- Never invent SQL tables outside `legend.datasets` allowlist. Joins must match catalog `joins[]`.

## Recipe shape (minimal)

```json
{
  "v": 1,
  "id": "my_report",
  "title": "My report",
  "requires": ["procedures"],
  "queries": [
    {
      "as": "stats",
      "from": "procedures",
      "where": [{"field": "enabled", "op": ">", "value": 0}],
      "select": [{"agg": "count", "as": "n"}]
    }
  ],
  "derive": [],
  "sections": [
    {
      "type": "metrics",
      "title": "Summary",
      "items": [{"label": "Count", "from": "stats", "field": "n"}]
    },
    {
      "type": "text",
      "title": "Note",
      "body": "Plain explanation for readers."
    }
  ]
}
```

Derive pipeline (in order): contrib expand steps (e.g. `expand_shift_lanes` from workweeks) → `join_frame` → `filter` → `select`/`compute` → `group_by`/`aggs` → `compute_after` → `having` → `window` → `sort` → `limit`.

Engine opts (general): join-only step followed by sole-consumer `group_by` is **fused** (join product never stored); `group_by` streams accumulators (no member-row lists). Put `join_frame` + `group_by` on one derive step for the same effect.

Full allowlist: **`GET /bi/legend`** (`agent_howto`, `recipe_shape`, `datasets`, `expr_ops`, `group_aggs`, `examples`).

## Shipped recipes (by owning module)

| Id | Owner | Path |
|----|-------|------|
| `doctor_rebook` | procedures | `modules/procedures/recipes/bi/` — primary vs repeat by specialist |
| `doctor_avg_check` | procedures | same |
| `clinic_daily_dynamics` | procedures | same — presentation day trend |
| `clinic_rev_by_specialist` | procedures | same — presentation specialist revenue |
| `clinic_services_by_type` | procedures | same — presentation service mix |
| `clinic_client_base` | procedures | same — new / repeat / rebooked patients |
| `admin_funnel` | acquisition | `modules/acquisition/recipes/bi/` — inquiry/call results |
| `admin_conversion` | terminals | `modules/terminals/recipes/bi/` |
| `tickets_oasis` | terminals | same — oasis vs regular ticket counts |
| `tickets_abonement` | terminals | abonement vs regular visits (`IS_ABONEMENT` on ticket types) |
| `audio_desk_month` | audio_reports | `modules/audio_reports/recipes/bi/` |

On-disk but not shipped by default (spa / marketing drafts): `masseur_shifts`, `romi_by_source`, `demo_counts`, `staff_kpi`.

`/audio/summaries` (summary profiles UI) remains available alongside the BI family for comparison / gradual migration.

## Shares

| Rule | Detail |
|------|--------|
| Paths | `/bi/s/{token}` (public route; guest or staff audience) |
| TTL | `1h` \| `1d` \| `1mo` \| `3mo` \| `1y` (`1y` **staff only**) |
| Allowlist | Optional `staff_user_ids` and/or `staff_status_ids`. **Both empty** = any logged-in staff. Match is **union** |
| Rate limit | ~8 runs/min per share |

## Engine budgets

Runtime caps (also enforced on validate for step counts): query frames ≤ 50 000 rows; derive frames ≤ 500 000; cross-join ≤ 500 000 cells; ≤ 40 queries / 60 derive steps; wall clock ≤ 20 s. Each SQL SELECT sets session `MAX_EXECUTION_TIME` / MariaDB `max_statement_time`.
