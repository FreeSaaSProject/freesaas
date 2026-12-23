# Budget

Product module `budget` (alpha): a monthly **budget as a percentage / amount of target revenue per cost article**, with plan-vs-fact from the ledger, break-even (BEP), spend analytics and scenarios. Facts are read from DPS (`base_account_moves`) through move types; nothing is posted by this module. Hard-requires `core` + `ledger`; soft `branches` (per-branch plans). Catalog maturity: `alpha` — expect instability; be ready to diagnose and repair.

## Methodology in short

- **Article** = a budget line bound to one ledger move type (`type_id`) plus its subtree. Kinds: `rev` (revenue), `opex`, `capex`, `fot`, `mkt`, `own`, `other`. `section` places the row on the sheet: `revenue`, `variable`, `fixed`, `below` (below the line: CAPEX, owner withdrawals, loan principal). `behavior` = `var` (grows with revenue) or `fixed`.
- **Plan** = one record per `(month, branch)`: `target_revenue` plus a line per article, `mode=pct` (percent of target) or `mode=amount` (fixed sum). The stored amount is always the resolved sum (`pct × target / 100`, or the entered amount); for `amount` lines the percent is informational.
- **Sheet** (`/budget`): revenue − variable = contribution margin − fixed = operating profit − below the line = net cash flow; plan vs fact per article with a tolerance band (`tolerance_*` settings).
- **BEP** = `F / (1 − v)`: `F` = Σ fixed articles (amount lines as entered, percent lines `pct × target`), `v` = Σ variable percent / 100. With `be_target_profit = P` the revenue needed is `(F + P) / (1 − v)`. Revenue articles are never costs; kinds in `be_exclude_kinds` are left out.
- **Analytics** = average monthly spend per article over a window (`r12` last 12 months, `year`, `all`), divided by months that had revenue. **Scenarios** (three variants) shift revenue by `±variant_shift_pct`: fixed articles keep their sum, variable articles keep their share.
- Facts exclude deleted, unconfirmed and linked-transfer DPS (`DELETED=0`, `UNCONFIRMED=0`, `ID_MOVEMENT_LINKED=0`).

## Tables

| Table | Role |
|-------|------|
| `base_budget_articles` | Articles: `CODE` (unique), `NAME`, `KIND`, `SECTION`, `BEHAVIOR`, `ID_TYPE` (ledger move type), `FLAG_MKT`, `SCOPE` (`any`\|`network`), `SORT`, `ENABLED` |
| `base_budget_plans` | One plan per `(PERIOD_YM, ID_BRANCH)`: `VARIANT`, `TARGET_REVENUE`, `NOTE` |
| `base_budget_plan_lines` | Lines per plan and article: `MODE`, `PCT`, `AMOUNT` |
| `base_budget_plan_revisions` | Snapshot of the previous plan before each change: `PERIOD_YM`, `ID_BRANCH`, `DT`, `ID_USER`, `TARGET_REVENUE`, `LINES_JSON` (`{article_id:{mode,pct,amount}}`), `HAD_FLOWS`, `NOTE` |
| `base_budget_income_plans` | Income plan header: `GRAIN` (`month`\|`week`), `PERIOD_YM`, `WEEK_START` (`1000-01-01` for a month), `ID_BRANCH`, `NOTE`, `DT_UPDATE`; unique per grain, period, week and level |
| `base_budget_income_plan_lines` | Income plan lines: `ID_PLAN`, `METRIC_ID` (see «Income planning»), `PLAN_VALUE`, `PLAN_COUNT`, `PLAN_AMOUNT` |

Exclusive ownership in `module.json` → `tables` (uninstall DROP). Runtime SQL touches only `base_*`.

## Settings

`cfg/modules/budget.ini`, section `budget` (defaults: `modules/budget/config.example.ini`). Edit on `/budget/settings` (director only) or `POST /agent/budget/settings`.

| Key | Default | Meaning |
|-----|---------|---------|
| `variant_shift_pct` | `15` | Revenue shift of scenarios, ±N % (0–95) |
| `analytics_window` | `r12` | `r12` \| `year` \| `all` |
| `tolerance_warn_pct` | `5` | Plan-vs-fact «warning» band, % |
| `tolerance_crit_pct` | `10` | «Critical» band, % |
| `tolerance_abs_floor` | `1` | Absolute tolerance floor (money units) |
| `plan_input` | `both` | `pct` \| `amount` \| `both` — which line modes may be saved |
| `week_split` | `days` | How the month plan is split by week: `days` (weights by days in month) \| `equal` |
| `month_basis` | `calendar` | Plan month boundaries: `calendar` \| `weeks` (see «Plan month boundaries») |
| `type_rollup` | `subtree` | Move-type roll-up: `subtree` (all descendants) \| `one_level` (type + direct children) |
| `cost_plan_base` | `target` | Base for percent lines: `target` (month target) \| `fact_income` (fact revenue of the period) |
| `revenue_source` | `operating` | `operating` (type 1 with `EXCLUDE_PL=0`) \| `rev_articles` (income of enabled `rev` articles) |
| `unallocated_row` | `on` | `on` \| `off` — sheet row «Unallocated expenses» (see below) |
| `income_metrics_off` | *(empty)* | Comma list of income-plan metric / family ids that are **not** planned (e.g. `clients_new,clients_rebook,clients_repeat,cabinets_load,sg:*`); unknown ids are refused on save (see «Manageable planning») |
| `income_staff_detail` | `by_service` | `by_service` (specialist × service `sg:*` lines) \| `total` (one amount per specialist `staff:*`, no `sg:*` rows) |
| `income_goods_detail` | `on` | `on` \| `off` — `good:*` / `cat:*` rows |
| `be_exclude_kinds` | `capex,own` | Article kinds excluded from BEP |
| `be_target_profit` | `0` | Target profit added to BEP |

Every key can be overridden at read time by the event `budget.settings.resolve` (see below), so a pack can impose its own assumptions without changing the module.

### Plan month boundaries

`BudgetPeriods::monthSpan($ym, ?$basis)` / `weeksInMonth($ym, ?$basis)` define what a plan month is; `$basis = null` reads `month_basis` (resolve context `ym`, `branch_id` when the caller knows it). `calendar` (default): the month is the 1st .. last day, so month facts equal calendar-month sums of DPS; the weeks view shows every Monday week that touches the month, clipped to it (`days` = in-month days, used by `week_split=days`), so the facts of a border week are split between the two months and never counted twice. `weeks`: the month is the set of whole weeks whose Thursday is in it (weekly methodology) — payments on the 29th–31st that fall on Mon–Wed belong to the next month. Span and week items carry unix `from` (00:00 of the first day), `to` (00:00 of the last day, inclusive) and `end` (exclusive bound); `weekSheet.weeks[]` carries `from` / `to` (Y-m-d). The same bounds drive plan state (past / current / future), plan flows (`budget.plan.flows` → `span{from,to,end,basis}`), history / sheet facts and the analytics averages.

## Unallocated expenses

Profit rows only know the costs that an article covers. The sheet therefore adds a derived cost row **«Unallocated expenses»** (`budget.sheet.unallocated`; layout section key `unallocated`, no articles, plan 0): confirmed, non-deleted, non-mirrored (`ID_MOVEMENT_LINKED=0`) expense DPS of the period and branch scope whose move type is an operating P&L type (`ID_TYPE=1 AND EXCLUDE_PL=0`, the `operating` revenue notion) and lies outside the type subtree (`type_rollup`) of every enabled non-`rev` article. It is subtracted in `operating` together with the fixed section (margin = revenue − variable; operating = margin − fixed − unallocated), hence in `net` too. The row is shown only when a started column has a non-zero fact; the cell links to `/ledger/moves` (expense types of the fact, period). Break-even is not affected. `unallocated_row=off` hides the row and stops subtracting it. JSON: the row appears in `matrix.sheet` / `month_sheet.rows` / `week_sheet.rows` (`row_kind: unallocated`), every period row and `month` / `weeks` payload has `unallocated`, and `history.totals.unallocated` sums the started months. `status` adds `unallocated{types_n, sum, from, to, types[]}` (last 12 months, all branches) and the issue `budget_unallocated_spend` (`types_n`, `sum`) — bind those types to articles.

## Branches

Optional, active only when module `branches` is enabled and branches exist. Everything uses one integer `branch_id`:

| `branch_id` | Plan | Fact |
|-------------|------|------|
| `0` | Network level: shared costs, articles with `scope=network` | DPS on accounts without a branch |
| `>0` | That branch's own plan; `scope=network` articles are hidden | DPS on accounts with `base_accounts.ID_BRANCH = branch_id` |
| `-1` (`all`) | Read only: sum of all branch plans and level 0 | Sum of all facts |

Without active branches everything is `0` and no picker is shown. If no ledger account has a branch yet, facts are taken whole on every level. Past/current/future state, guard and revisions are per `(month, branch)`; editing one branch never confirms or locks another. Defaults: plan operations `branch_id=0`, analytics `-1`. Accepted forms: `branch_id=3`, `branch=3`, `branch=all`. A selected branch (`>0`) with no ledger account bound (`BudgetBranch::hasAccounts()`) has only empty facts: pages show a `bud-notice` with links to `/ledger/accounts` and to the same page with `branch=0`, and JSON responses carry `notices[{code:"branch_no_accounts", message, links[{href,label}]}]`.

## Plan lifecycle

| Month state | Behavior |
|-------------|----------|
| past | **Locked** — history; saving is refused |
| current | Saving needs `confirm=1` once money has already moved in the period (DPS exist, or an extension reports flows via `budget.plan.flows`) |
| future | Free to edit |

Every change that alters lines or target stores the previous version in `base_budget_plan_revisions` (visible in `GET …/plan` → `revisions`). Validation: `pct` lines 0..100 with Σ pct ≤ 100; `amount` lines ≥ 0; `plan_input=pct` refuses amount lines. `copy_from=YYYY-MM` clones another month (same branch) into `ym`.

## Income planning

The target revenue of a month plan is decomposed on `/budget/income` into a plan of **metrics** per month and branch level, compared with their facts. The month plan is the source of truth; weeks are day-weighted shares of it (open weeks are rewritten when the month changes, a past week keeps its plan). Editing a week cell makes the month line the sum of its weeks.

- **Metric registry** (`BudgetIncomeMetrics`, event `budget.income.metrics`): built-ins `ads_spend` (expense DPS of marketing articles), `leads` (acquisition calls), `income_cash` (revenue DPS, setting `revenue_source`), `services`, `clients_new` / `clients_rebook` / `clients_repeat`, `staff_load`, `revenue_by_dir`, `avg_check` (procedures), `programs`, `certificates_net` (certificates), `bonuses_net` (bonuses), `cabinets_load` (calendar events). A metric carries `kind`, `has_amount` / `has_count`, `derived`, `editable`, `plannable` (bridge metrics `certificates_net` / `bonuses_net` are fact-only), `branch_scoped` (`programs` and the bridge metrics are network-level only), owner `module` and `active` (owner enabled; an inactive metric keeps its saved plan and shows `n/a` as fact), plus a fact `collector` and a drill-down `link`. Owner modules or packs add / relabel metrics by returning `metrics[]` from the event.
- **Line ids** (`METRIC_ID`): a metric id, or a family member — `sg:{user}:{good}` (specialist × service, the editable source of the delivery plan), `staff:{user}`, `good:{good}` (derived), `cat:{id}` (stored, not editable). On every save `services`, `staff:*`, `good:*`, `staff_load`, `revenue_by_dir`, `avg_check` are rebuilt from the `sg:*` lines; editing a derived line is refused (`budget.income.err.derived`).
- **Facts** (`BudgetIncomeFacts::collectMonth|collectWeek`): every collector checks its owner module / table and answers `available=false` when off. Money facts come from confirmed DPS of the level's accounts (as on the sheet); operational facts filter the owner table by its own `ID_BRANCH`. When branches are active, level `0` counts only rows with `ID_BRANCH = 0` (e.g. procedures of the network level), `>0` that branch, `-1` everything. The bridge block shows cash vs services vs certificates / bonuses net and the residual (informative, never forced equal). `BudgetIncomeFacts::servicesByDirection($ym, $branch)` splits services and visit hours by procedure type (procedure `TYPE`, else the product `type_id`). `BudgetIncomeFacts::staffLoadPct($ym, $branch, $hoursPerShift = 8)` is visit hours over shift hours; `load_pct` is null when there are no shifts. Week facts cover the week of the plan month: whole Monday–Sunday weeks with `month_basis=weeks`, clipped to the month with `calendar` (`collectWeek($week, $branch, $ym)`).
- **Weeks and `month_basis`**: week rows are keyed `(GRAIN=week, PERIOD_YM=plan month, WEEK_START, ID_BRANCH)`. With `weeks` a week belongs to the month of its Thursday (as before). With `calendar` a border week (e.g. 28.05–03.06) has **one clipped copy per month**: May's copy covers 28–31.05, June's 01–03.06; week plans, `redistributeWeeks` (by the `days` weights of the clipped weeks), `weekMatrix` (week items carry `from` / `to`), facts and `purgeMonth` act on the month's own rows only, and Σ week plans = month plan in each month. `saveWeek` / `applyWeekLineEdit` / `findWeek` take an optional `$ym`; with `calendar` a border week requires it (else `budget.income.err.week_ym`), so week cell edits (`mode=weeks&week=`) must carry `ym`. Switching the basis keeps the saved rows; a week copy that is missing falls back to the day share of the month plan.
- **Manageable planning** (`/budget/settings` → «Планирование дохода», or `budget.settings.save`): `income_metrics_off` (metric ids and/or family ids such as `sg:*`), `income_staff_detail`, `income_goods_detail`; overridable by `budget.settings.resolve`. Everything stays on by default. A metric is *disabled* (`BudgetIncomeMetrics::isEnabled() = false`, listed in `disabledList()` with a `reason`) when it is in the off-list (`off`), excluded by a detail mode (`mode`: `sg:*` when `total`, `good:*` / `cat:*` when goods are off) or needs a disabled one (`requires`: registry key `requires: ['a|b', …]`, each entry is an id or `x|y` alternatives; built-ins: `services` / `staff_load` / `revenue_by_dir` / `avg_check` need `sg:*|staff:*`, `staff:*` and `good:*` need `sg:*`). Effects: not in the catalog / matrix / page / agent `get` (which add `disabled_metrics[{id,label,reason}]` and `income_settings`); fact collectors are **not run** (perf); `isPlannable`/`isEditable` are false; a whole-month save silently drops lines of disabled metrics, a single-cell edit (`save_cell`, `applyMonthLineEdit`/`applyWeekLineEdit`) fails with `budget.income.err.metric_off`; autofill skips them; the link check uses `services` and answers `none` when it is disabled. Bridge facts (`certificates_net`, `bonuses_net`) follow the same off-list. **Stored lines of a metric that is now disabled are kept in the DB but hidden** and excluded from sums, derived totals and `by_staff`; saves of the other metrics never delete them, and enabling the metric again shows them as they were. With `income_staff_detail=total` the `staff:*` amount is the editable source: `services` / `staff_load` / `revenue_by_dir` / `avg_check` are derived from the `staff:*` lines, `budget.income.saved` carries `by_staff` / `by_staff_all` from them, autofill proposes `staff:*` lines. Caveat: switching `total` → `by_service` shows the old stored `sg:*` lines again, the `staff:*` figures typed in `total` mode stay stale until the next save, which rebuilds them from `sg:*`.
- **Branches**: plans are per level like budget plans; `branch=all` is a read-only sum of all levels (writes are refused); without `branch` the page uses the caller's current branch, like `/budget`. Pages show the same `bud-notice` notices as `/budget`.
- **Autofill** (`BudgetIncomeAutofill::run`): takes the facts of `base=prev_month|prev_year`, applies `uplift_pct`, cuts each specialist's `sg:*` lines by the schedule capacity of the target month vs the base (workweeks shifts, vacations; factor ≤ 1.5; funnel metrics get the uplift only) and saves; `empty_only=1` (default) keeps lines that already have a plan. `reasons[]` explain the cuts (`no_workweeks`, `vacation`, `short_schedule`). The UI offers it for the current and future months.
- **Link to the budget plan** (`BudgetIncomeLink::check($ym, $branch)`): `status` `ok` / `missing` (the month has a target revenue but no income plan, or its `services` line is empty) / `diff` (`services` differs from `target_revenue` by more than 1) / `none` (no target). The year sheet shows a badge on planned months with a problem, the month sheet and the plan editor link to the income page.
- **Rates**: every month save (and purge) publishes `budget.income.saved {ym, branch_id, by_staff, by_staff_all}`. Module `rates` upserts `base_staff_plans.PLAN_SUM` from `by_staff_all` with `SOURCE=budget` (specialists that left the plan drop to 0 only on `budget` rows); while `budget` is enabled the plan sum of such a row is read-only on `/rates/plans/{id}/edit`, with a link to `/budget/income?ym=…`.

## Human UI

| Path | Permission | Role |
|------|------------|------|
| `/budget` (+ `/budget/be`) | `budget.view` | Sheet: plan/fact per article, BEP, month/week views, branch picker |
| `/budget/history` | `budget.view` | Year view of accepted plans, plan vs fact, revisions |
| `/budget/analytics` | `budget.view` | Spend distribution and three scenarios |
| `/budget/income` | `budget.view` (writes `budget.edit`) | Income planning: `?ym=&mode=month\|weeks&week=&branch=`; click-to-edit plan cells, month form with note, autofill, purge, fact drill-down links |
| `/budget/plan/edit` | `budget.edit` | Month plan editor (`?ym=`, `?branch=`) |
| `/budget/articles` · `/budget/articles/new` · `/budget/articles/{id}/edit` | `budget.view` / `budget.edit` | Articles and their DPS type binding |
| `/budget/articles/{id}/delete` | `budget.edit` (POST) | Delete an article (button on the `/budget/settings` article card; see «Deleting an article») |
| `/budget/settings` | `SUPERADMIN_ACCESS` | Settings table above, income-planning checkboxes (+ sections from extensions) |

### Deleting an article

`BudgetArticlesRepository::delete($id, ['context'=>…])` (UI/route: `tryDelete`, which never throws and returns `{ok, http, …}`): unknown id → 404. Usage is computed first (`usage()`: plan lines, months with a plan, locked lines / months) and shown in the confirm dialog. Deletion removes the article and its `base_budget_plan_lines` rows in one transaction; nothing else is recalculated and revisions in `base_budget_plan_revisions` keep their JSON as history. **Locked months**: if the article has lines in a past (locked) plan the delete is refused (409, `budget.articles.err.in_history`, `alternative=disable`, `usage`) — rewriting history is not allowed; set `enabled=0` instead (the button is disabled with this reason). Subscribers: `budget.article.deleted {article, usage, context, error}` fires inside the transaction — a non-empty `error` vetoes (rollback, 409), and `core.bulk.check_item` (list `budget_articles`, action `delete`) can block (the BulkActions `delete` is registered too). Permission `budget.edit`. JSON delete (session op `budget.articles.delete` and token op `budget.agent.articles.delete`, `POST /agent/budget/articles/delete` `id=`) is allowed only when the platform flag `app.agent_allow_delete=1` is set; otherwise 403 (`core.entity.agent_delete_denied`).

## Agent JSON

### Session ops (`module.json` → `agent.ops`)

Session auth; `?format=json` or `Accept: application/json`. Same routes as the UI.

| Op | Method | Path |
|----|--------|------|
| `budget.sheet` | GET | `/budget` |
| `budget.history` | GET | `/budget/history` |
| `budget.analytics` | GET | `/budget/analytics` |
| `budget.income.get` / `.weeks` | GET | `/budget/income?ym=&branch=` / `…&mode=weeks&week=` |
| `budget.income.save` | POST | `/budget/income` `action=save` (`lines{metric_id:{plan_amount,plan_count}}`, `note`; merged over the saved month, `merge=0` replaces) \| `action=purge` (`budget.edit`) |
| `budget.income.cell` | POST | `/budget/income` `action=save_cell`, `metric_id`, `field=amount\|count`, `value` [`mode=weeks&week=`] (`budget.edit`) |
| `budget.income.autofill` | POST | `/budget/income` `action=autofill`, `base`, `uplift_pct`, `empty_only` (`budget.edit`) |
| `budget.plan.get` | GET | `/budget/plan/edit` (`budget.edit`) |
| `budget.plan.save` | POST | `/budget/plan/edit` (`budget.edit`) |
| `budget.articles.list` | GET | `/budget/articles` |
| `budget.articles.get` | GET | `/budget/articles/{id}/edit` |
| `budget.articles.save` | POST | `/budget/articles/new` (or `…/{id}/edit`) |
| `budget.articles.delete` | POST | `/budget/articles/{id}/delete` (`budget.edit`, write; needs `app.agent_allow_delete=1`) |
| `budget.be` | GET | `/budget/be` |
| `budget.settings.get` / `.save` | GET / POST | `/budget/settings` (`SUPERADMIN_ACCESS`) |

```bash
curl -sS -b jar.txt 'https://example/budget?format=json'
curl -sS -b jar.txt 'https://example/budget/plan/edit?format=json&ym=2026-12'
```

### Token API (Surface A)

`X-FreeSaaS-Agent-Token` (see [agent-surfaces.md](agent-surfaces.md)) — the same logic for hosts without a session. All responses are `{ok, …, http}`; errors carry `error` (400 validation, 404 unknown `copy_from`, 503 tables missing).

| Op | Method | Path |
|----|--------|------|
| `budget.agent.status` | GET | `/agent/budget/status` — diagnose |
| `budget.agent.articles` / `.save` | GET / POST | `/agent/budget/articles` |
| `budget.agent.articles.delete` | POST | `/agent/budget/articles/delete` (`id`; needs `app.agent_allow_delete=1`) |
| `budget.agent.be` | GET | `/agent/budget/be?ym=&branch_id=` |
| `budget.agent.plan` / `.save` | GET / POST | `/agent/budget/plan` |
| `budget.agent.history` | GET | `/agent/budget/history?year=&branch_id=` |
| `budget.agent.analytics` | GET | `/agent/budget/analytics?window=r12\|year\|all&branch_id=` |
| `budget.agent.settings` / `.save` | GET / POST | `/agent/budget/settings` |
| `budget.agent.income` / `.save` | GET / POST | `/agent/budget/income?ym=&branch_id=[&mode=weeks&week=]` |

```bash
H='X-FreeSaaS-Agent-Token: <app.agent_token>'

# diagnose: tables, articles, planned months, current-month BEP, issues[]
curl -sS -H "$H" 'https://example/agent/budget/status'

# articles
curl -sS -H "$H" 'https://example/agent/budget/articles'
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/articles' \
  -d '{"code":"RENT","name":"Rent","kind":"opex","section":"fixed","behavior":"fixed","type_id":42,"sort":10,"enabled":1}'

# plan: percent lines (article_id → percent) …
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/plan' \
  -d '{"ym":"2026-12","target_revenue":1500000,"pct":{"3":12.5,"4":8},"note":"Dec"}'
# … or mixed modes, for branch 2
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/plan' \
  -d '{"ym":"2026-12","branch_id":2,"target_revenue":600000,"lines":{"3":{"mode":"pct","pct":12.5},"5":{"mode":"amount","amount":45000}}}'
# copy another month; confirm the current month once money has moved
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/plan' \
  -d '{"ym":"2026-12","copy_from":"2026-11","confirm":1}'
curl -sS -H "$H" 'https://example/agent/budget/plan?ym=2026-12&branch_id=2'

# income plan: read, one cell, whole month (merged), autofill, purge
curl -sS -H "$H" 'https://example/agent/budget/income?ym=2026-12&branch_id=0'
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/income' \
  -d '{"ym":"2026-12","metric_id":"sg:12:345","plan_amount":90000,"plan_count":30}'
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/income' \
  -d '{"ym":"2026-12","lines":{"leads":{"plan_count":300},"ads_spend":{"plan_amount":50000}},"note":"Dec"}'
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/income' \
  -d '{"ym":"2026-12","autofill":1,"base":"prev_year","uplift_pct":5}'
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/income' -d '{"ym":"2026-12","purge":1}'

# break-even, history, analytics, settings
curl -sS -H "$H" 'https://example/agent/budget/be?ym=2026-12'
curl -sS -H "$H" 'https://example/agent/budget/history?year=2026'
curl -sS -H "$H" 'https://example/agent/budget/analytics?window=r12'
curl -sS -H "$H" -H 'Content-Type: application/json' -X POST 'https://example/agent/budget/settings' \
  -d '{"variant_shift_pct":20,"be_target_profit":100000}'
```

Response notes:

- `status` → `module`, `enabled`, `tables_ready`, `articles_n`, `unbound_articles`, `planned_months[]`, `period_ym`, `be{}`, `settings{}`, `branches{active}`, `issues[{code,message}]` (`ok` is true only when `issues` is empty). Codes: `budget_no_tables`, `budget_no_plan_tables`, `budget_no_ledger`, `budget_no_articles`, `budget_unbound_articles`, `budget_unallocated_spend`, `budget_no_plan`, `budget_be_failed`.
- `articles` → `items[]`, `kinds`, `sections`, `scopes`, `behaviors`. Save returns `id` + `item`.
- `plan` GET → `plan{id, period_ym, variant, target_revenue, note, lines{article_id:{article_id,mode,pct,amount}}}`, `state`, `guard{locked, needs_confirm, flows}`, `revisions[]`, `planned_months[]`. Save → `plan` plus whatever extensions return (`data`, `redirect`, `flash`; `data` keys are also merged to the top level).
- `be` → `be{…be_revenue, be_revenue_with_profit, target_profit, fixed_opex, var_pct…}`, `tbu{}`, `month_plan`, `month_sheet`, `week_sheet`.
- `history` → the year view of accepted plans (per month and per article: plan, fact, revisions, lock state); `branch_id` default `0`, `-1` sums all.
- `analytics` → `analysis`, `variants`, `shift_pct`.

- `income` GET → `period_ym`, `branch_id`, `can_write`, `plan` (month header + `lines`), `plan_lines{metric_id:{plan_amount,plan_count,plan_value}}`, `facts{metrics{id:{available,amount,count}}, bridge, staff[], staff_goods[], goods[]}`, `metrics[]` (registry: flags + `label`), `link{status,plan,income,delta,href,text}`, `notices`; with `mode=weeks` → `week`, `matrix{weeks[], metric_rows[], staff_rows[], good_rows[]}` (rows carry `cells{week_start:{plan,plan_count,fact,fact_count,fact_available}}`) and the selected week's `plan_lines`. POST → `action` (`lines`\|`cell`\|`autofill`\|`purge`), `plan`, `link`; autofill adds `base_ym`, `filled`, `skipped`, `reasons[]`. Errors: 400 bad month / derived or unknown metric / `all` level, 403 a branch the caller may not write (or no `budget.edit` on the session page), 503 tables missing.

Extensions may add keys to any GET response through `budget.agent.payload` (core keys always win).

## Events (EventBus)

Rules: `EventBus::emit($event, $payload)` returns the mutated payload; listeners must `return $payload` and never throw into the writer. Any module may subscribe (overlay/instance packs, bridges, notifiers); order = module load order, a module that `requires` `budget` loads after it. For value events (`settings.resolve`, `revenue.base`, `be.classify`) the last listener wins; list events (`html[]`, `lines[]`, `cells`) accumulate. Documented in `module.json` → `hooks`.

| Event | Payload in → keys a listener may set | When |
|-------|--------------------------------------|------|
| `budget.settings.resolve` | `key`, `value`, `context{ym?, branch_id?, scope?}` → `value` | Every settings read |
| `budget.plan.saving` | `ym`, `branch_id`, `lines[{article_id,mode,pct,amount}]`, `target`, `context` (`ui`\|`agent`\|`seed`\|`migrate`), `force`, `error` → `error` | Before a plan write; non-empty `error` refuses it (`force` with `seed`/`migrate` skips this check) |
| `budget.plan.saved` | `ym`, `branch_id`, `plan`, `previous`, `user_id`, `context`, `network{target, amount_by_article}` → `data{}`, `redirect`, `flash` | After commit; `data`/`redirect`/`flash` go back to the UI/agent response. `network` = Σ over all branch plans and level 0 |
| `budget.plan.flows` | `ym`, `branch_id`, `span{from,to,end,basis}`, `flows{has, items[]}` → `flows.has`, `flows.items[]` | Before guard / revision (`HAD_FLOWS`); default `has` = any non-deleted DPS in the period |
| `budget.sheet.layout` | `scope` (`year`\|`month`\|`weeks`), `articles[]`, `sections[]`, `derived[]`, `labels{}`, `tolerance{warn,crit,floor}`, `week_split` → any of these. Built-ins: section `unallocated` (between `fixed` and `below`; `operating` follows it and subtracts `variable`, `fixed`, `unallocated`) | Building a sheet |
| `budget.sheet.cells` | `scope`, `ym`\|`year`, `branch_id`, `columns[]`, `articles[]`, `cells[article_id][column]{plan,fact,href?,base?}` → `cells` | After the built-in cells are computed; overwrite only your own |
| `budget.sheet.blocks` | `ym`, `mode`, `params{from,to}`, `can_edit`, `html[]`, `data{}`, `meta[{key,label,cells[column]}]`, `totals[{key,label,value}]` → same keys | Rendering `/budget` and its JSON |
| `budget.be.classify` | `article`, `is_fixed`, `is_variable`, `include`, `context` → the three flags | For every article in a BEP snapshot |
| `budget.revenue.base` | `from`, `to`, `branch_id`, `value`, `source` → `value` | Whenever revenue is summed |
| `budget.article.fields` | `article`, `cells[]` (`html`) → `cells[]` | Rendering the article card |
| `budget.article.saved` | `article`, `previous`, `post`, `context`, `error` → `error` | After an article write; non-empty `error` throws `InvalidArgumentException` |
| `budget.article.deleted` | `article`, `usage{lines,months,months_list,locked_lines,locked_months}`, `context`, `error` → `error` | Inside the delete transaction; non-empty `error` vetoes and rolls back |
| `budget.settings.sections` | `html[]`, `data{}` → `html[]`, `data{}` | Rendering `/budget/settings` |
| `budget.settings.save` | `post`, `error` → `error` | Saving settings (UI and agent) |
| `budget.agent.payload` | `op` (`status`\|`articles`\|`be`\|`plan`\|`history`\|`analytics`\|`settings`\|`income`; session pages pass their op id, e.g. `budget.income.get`\|`budget.income.weeks`), `params`, `data{}` → `data{}` | Before each GET JSON response of `/agent/budget/*` and of the JSON pages |
| `budget.income.metrics` | `metrics[]` (built-ins: `id`, `label_key`, `kind`, `has_amount`, `has_count`, `derived`, `editable`, `plannable`, `branch_scoped`, `module`, `collector`, `link`, `pattern` for families) → `metrics[]` | Building the metric registry (once per request); same `id` replaces a built-in |
| `budget.fact.links` | `metric`, `period{from,to}`, `branch_id`, `href` → `href` | Building the drill-down link of an income fact (default from the registry `link`) |
| `budget.income.saved` | `ym`, `branch_id`, `by_staff{user_id:amount}` (this level), `by_staff_all{user_id:amount}` (all levels) | After a month income plan is saved or purged; `rates` subscribes (plan sums) |

## Set up

1. Requirements: `ledger` enabled with accounts and move types (DPS history gives facts).
2. Install / activate (alpha needs the risk acknowledgement):

   ```bash
   php bin/freesaas.php module install budget
   php bin/freesaas.php module activate budget --accept-risk
   php bin/freesaas.php migrate run --module=budget
   ```

   Over HTTP: `POST /agent/modules/budget/install`, then `POST /agent/modules/budget/enable` with `{"accept_risk":true}` (see [remote-api.md](remote-api.md)). Copy `modules/budget/config.example.ini` → `cfg/modules/budget.ini` only if you want to change defaults.
3. Grant `budget.view` / `budget.edit` to the staff roles that need them (least privilege; settings stay director-only).
4. Create articles and **bind each to a DPS move type**: `POST /agent/budget/articles` with `type_id` (find ids in `/account-move-types`). One revenue article is enough for `revenue_source=rev_articles`; with the default `operating` source revenue comes from operating income types. An enabled non-`rev` article without `type_id` has no facts — `status` reports `budget_unbound_articles`.
5. Choose `behavior` (`var`/`fixed`) and `section` for each cost article — they drive the sheet and BEP.
6. Save the first plan for the next month (`/budget/plan/edit` or `POST /agent/budget/plan`), optionally `copy_from` for following months.
7. Verify: `GET /agent/budget/status` → `ok: true`; `php bin/freesaas.php module validate budget`.

## Troubleshooting

| Symptom | Check |
|---------|-------|
| `503 … tables missing` / `budget_no_tables` | `php bin/freesaas.php migrate run --module=budget` |
| Fact column is 0 | Article has `type_id`? DPS confirmed and not deleted? Right `branch_id` (accounts bound to a branch)? `type_rollup`? |
| Plan save refused «locked» | Past months are history — edit the current or a future month |
| Plan save refused «confirm» | Current month with DPS already posted: resend with `confirm=1` |
| `Σ pct > 100` / amount line refused | Percent lines must sum ≤ 100; `plan_input=pct` forbids amount lines (setting or an extension) |
| BEP missing or `ok:false` | No plan for the month (or target 0); check `be_exclude_kinds` and articles' `behavior` |
| Revenue differs from expectation | `revenue_source` (`operating` vs `rev_articles`); an extension may adjust it via `budget.revenue.base` |
| Profit equals revenue / «Unallocated expenses» row | Expenses of operating types no article covers: bind the types (`status` → `budget_unallocated_spend`), or set `unallocated_row=off` |
| Branch facts empty + notice «no ledger account» | Bind accounts to the branch (`/ledger/accounts`) or open the network (`branch=0`) |
| Branch picker absent | `branches` disabled or no branches; plans then live on `branch_id=0` |
| Alpha failure after an update | Diagnose, repair locally, run `php bin/smoke.php`, then open an issue/PR upstream (see AGENTS.md maturity policy) |
