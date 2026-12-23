# Interactive planning (`planner`)

Alpha module: one screen `/planner` where the funnel, cash and budget funds are one model. Sliders start within the configured limit (default ±30%). The number beside a slider accepts any value, including one outside that limit: the model recalculates, and the slider range grows to include the new value. Locks and weights decide which causes the model may move when the user pulls a result (cash, profit, owner payouts, load, new clients). A draft lives in `base_planner_models` and does not change the budget until **Apply to plan**.

Requires `core`, `ledger`, `budget` (>= 0.2.6). Soft: `acquisition`, `procedures`, `certificates`, `workweeks`, `branches`, `funds`. Overlay `fp_berd` is optional: when it is on, apply writes percents only and the methodology rebuilds funding rules.

## Model

The whole model is described in one place, `PlannerFormulas::definition()`: formulas are text (`'leads * cpl'`), compiled to postfix tokens that PHP (`PlannerModel`) and the browser (`planner.js`) both run. Change a formula or a link there and nowhere else.

| Section | What it holds |
|---------|---------------|
| `causes` | What a person or a goal seek moves: lead price, leads, conversion, repeat clients, rebooking share, average check, programs. Default lock, weight, sign, ceiling |
| `calc` | Results in calculation order |
| `relations` | Equations solvable for any member. `yield` lists who gives way when a row is moved: the first one that is not locked |
| `result_locks` | Results that can be locked: ads, new clients, profit |
| `fund_links` | Ordered rules «which article follows what»; the first match wins |
| `presets` | Rows each preset unlocks |

EventBus `planner.formulas` (`definition`) lets another module change the definition; `planner.model` adjusts the baseline numbers. Bump `PlannerFormulas::VERSION` when the meaning of a saved draft changes: older drafts are then rebuilt from history.

Formulas:

- Ads = leads × lead price. Move the lead price and leads change (ads, if leads are locked). Move leads and ads change. Move ads and leads change.
- New clients = leads × conversion.
- Visits = (new clients × visits per new + repeat clients × visits per repeat) × rebooking index + other visits. Rebooked clients are already inside new or repeat.
- Cash = visits × average check + programs + other cash (the residual that reconciles the baseline to ledger cash).
- Load = visit hours / (shifts × hours per shift). Hours per shift default to 8 because `base_workweeks` has no duration. Load above the ceiling (default 90%) stops a goal seek.
- Baseline ratios come from the sums of the window (12 full months by default, or the previous month). Months without cash and services are skipped; the page says how many months were used.
- Pessimistic and optimistic scenarios start from cash ∓ `variant_shift_pct` of the budget settings.

A fund follows something: `amount` (the sum stays), `cash`, `services`, `visits`, `payroll` (contributions follow the payroll of their section) or, for marketing articles, the funnel ads. By default doctors' payroll follows services, supplies follow visits, fixed articles keep the sum. The user changes it per fund with the «Follows» select.

A lock holds a row against the model, not against the hand: a locked row can still be dragged. When everything that has to give way is locked, the move is refused with a note. A goal seek (cash, profit, payouts, load, visits) uses only causes whose growth helps the goal, so leads that cost more than they bring are not used to raise profit. `fund:<id>` and `owner` take rubles.

Numbers keep full precision in the model and are rounded to integers only on the screen.

Profiles: `services` (clinics, salons, spas) and `generic` (leads, buyers, orders × check, cash). If a source module is off, the missing baseline numbers can be typed on the page.

PHP is the authority: save and apply recompute on the server. Tests: `php modules/planner/tests/model_check.php` (links, locks, funds, goal seek); `php modules/planner/tests/write_fixture.php` then `node modules/planner/tests/parity.js` (the browser gives the same numbers as PHP on every move).

## Human UI

- `/planner` (`planner.view`): month, branch, baseline, profile, three scenario tabs, presets, lock all / unlock all, reset, save. Each row has a lock, a slider, an exact value, the baseline, the current value and the change. The exact value may be typed past the slider ends (a million of profit, twice the leads): the model follows, and the slider range widens. Changes are recalculated while dragging: green is good for the business, red is bad (a growing cost is red). Funds follow the budget sheet sections. The summary stays visible: cash, profit, owner payouts, load.
- Save (`planner.edit`) stores the draft only.
- Apply (`planner.edit` and `budget.edit`) shows before / after, then writes the chosen scenario into `BudgetPlan::save` and `BudgetIncomePlansRepository::saveMonth` for one or more months. Target revenue is the planned services sum, so `/budget` and `/budget/income` agree. Specialist × service lines are scaled by their direction. Past months are refused. The current month needs confirmation when it already has movements. The previous plan version stays in the budget revision journal.
- `/planner/settings` (director): slider limit, load ceiling, hours per shift, default profile. `cfg/modules/planner.ini`.

## Agent ops

Session JSON on the same routes (`Accept: application/json` or `format=json`):

| op | request |
|----|---------|
| `planner.get` | `GET /planner?ym=&branch=&base=r12\|prev&profile=` |
| `planner.calc` | `POST /planner` `action=calc` `state` |
| `planner.solve` | `action=solve` `row` `value` `scenario` |
| `planner.save` | `action=save` `state` |
| `planner.reset` | `action=reset` |
| `planner.preview` | `action=preview` `scenario` `months[]` |
| `planner.apply` | `action=apply` `scenario` `months[]` `confirm=1` |
| `planner.settings.get` | `GET /planner/settings` |
| `planner.settings.save` | `POST /planner/settings` `action=save` |

## Tables

`base_planner_models`: one draft per `(PERIOD_YM, ID_BRANCH)`. `BASE_JSON` is the coefficient snapshot, `STATE_JSON` holds the three scenarios and locks.
