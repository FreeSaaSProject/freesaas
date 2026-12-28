# Ledger chart seeding (agent-led)

FreeSaaS does **not** ship a hardcoded chart of accounts or move-type tree. Businesses differ; agents (or a director) design the starter structure after `module enable ledger`. The **skeleton** below is mandatory. Article names are not.

Related ops: [ledger.md](ledger.md). Stickers bulk **Create DPS** lists only types with `ID_ACT_IN_ENABLED=1`. Finance reports (module `finance`) read the same move types — structure the chart for a sensible **P&L** and **cash-flow (CF)** statement, not as a flat dump of bank labels.

In dialogue and UI labels say **cash flow** / **P&L**. Code keys/routes may still be `odds` / `opiu` (e.g. `/finance/opiu`, YoY matrix src) — mention those only when pointing at implementation, never as the report name.

## Policy

| Do | Do not |
|----|--------|
| Interview before inventing a large tree | Bake a fixed national/brand chart into ledger PHP |
| Seed only when charts are empty (or additive with explicit OK) | Wipe / replace a live chart without ack |
| Create the three roots, then hang every working article under Income or Expense | Create a flat list of roots (`PID=0`) or leave a working article at direction `0` |
| Align leaf types with a generic P&L outline + CF class | Create dozens of types with wrong `odds_type` |
| Put UI chrome in `modules/ledger/lang/{ru,en,zh}.php` via `t()` | Treat DB `NAME` as i18n keys — `NAME` is reference data |
| Use integration flags (`FOT_KIND`, `IS_PAYROLL_BURDEN`, `ID_ACT_IN_ENABLED`, …) | Hardcode type **names** in stickers / payments / banks; duplicate FOT family as a second checkbox (`FOT_KIND` already is the payout family) |
| Keep assigned IDs in session notes | Assume type/account numeric IDs are stable across installs |

**Bilocale:** ask working language (or `app.locale`). Write `NAME`/`DESCR` once in that language. Do not dual-write two languages into one `NAME`. Later UI locale changes do not rewrite names (edit in `/accounts`, `/account-move-types`).

## Mandatory skeleton

Reports do **not** look at folder names. A cash-flow / P&L **line** is a type with `PID > 0` and `DIRECTION` exactly `+1` or `-1`. A root, or a type with direction `0`, still changes cash and is omitted from those lines. Paired transfers are excluded by the move link, not by the type name.

Create these roots first. Names follow the instance language (examples below are English):

| Root | `PID` | `DIRECTION` | Flags | Role |
|------|------:|------------:|-------|------|
| Income | 0 | `0` or `+1` | none | Parent of income articles. Not a posting type. |
| Expense | 0 | `0` or `-1` | none | Parent of expense articles. Not a posting type. |
| Transfers | 0 | `0` or `+1` | `linked_enabled=1` | The paired-transfer type. Post transfers only via `/ledger/transfers`. |

Folder direction may be `0`. A live chart may also use `+1` / `-1` on the Income / Expense roots; both are fine because a root is not a report line. The Transfers root is enabled so the transfer form can pick it.

Every **working** article:

- `PID` = Income or Expense (never `0`);
- `DIRECTION` = `+1` under Income, `-1` under Expense;
- ordinary revenue and opex: `odds_type=1`, `EXCLUDE_PL=0`;
- investing and financing stay under Income or Expense by cash direction, class `2` or `3`. Operating P&L excludes classes `2` and `3` even when `EXCLUDE_PL=0`. Keep `EXCLUDE_PL=1` on those articles anyway so older instances stay consistent;
- supplier on (`supplier_enabled=1`) for the unclassified bank article and for expense articles that have an external counterparty.

Unclassified bank lines: one expense article under Expense, `DIRECTION=-1`, `supplier_enabled=1`. Point `banks.default_move_type_id` at that article. Do not point the bank default at a root or at Transfers.

JSON create of a type that omits `direction` stores `0`. Always send `direction` `1` or `-1` for a working article. A child with a parent cannot be saved at direction `0`.

Health after seeding: `ledger.chart_report`, `ledger.transfer_type`, and, when banks is on, `banks.default_move_type`.

## How types feed finance reports

Module `finance` builds the cash-flow matrix and P&L from `base_account_moves` joined to `base_account_move_types`.

### Cash-flow class — `ID_TYPE` on the **type** (`odds_type` in forms; UI label via `ledger.types.odds.*`)

| Value | Meaning | Typical content |
|------:|---------|-----------------|
| `1` | Operating | Sales, consumables, rent, payroll, bank fees, stock receipts |
| `2` | Investing | Capex, asset sales, long-term deposits tied to investments |
| `3` | Financing | Loans, owner draws/dividends, capitalization of equity |

CF sections are: inflows/outflows **per class**, then net CF. Each leaf with a parent and direction `+1` or `-1` becomes a **line** under its class. `EXCLUDE_PL` only marks the CF line; it does not drop the cash-flow amount. Disabled leaves still appear if they have moves — report load does not filter `ENABLED`.

### P&L — class, then `EXCLUDE_PL`

Rough shape in `OpiuEngine` (cash P&L; the balance sheet retained earnings use the same cash result):

1. **Operating revenue** — income leaves with `odds_type=1`, `EXCLUDE_PL=0`, not an asset sale.
2. **Operating costs** — expense leaves with `odds_type=1` and `EXCLUDE_PL=0`.
3. EBITDAS / EBITDA / fund adjustments / EBIT (funds module may add rows).
4. **Investing** block — funds and asset-sale lines. Class `2` capex stays on the cash-flow statement; it is not a separate operating cost.
5. **Financing** block — leaves with `odds_type=3` listed explicitly (dividends via `IS_DIV` when used). Equity capitalization (`IS_EQUITY_CAP`) is omitted from that list.

`EXCLUDE_PL=1`: type still appears in the CF report (marked excluded from P&L) but does not enter operating revenue/costs. Classes `2` and `3` are already outside the operating total. Do not mark ordinary operating costs `EXCLUDE_PL=1` to hide them.

**Design rule:** name leaves the way a generic P&L should read — Revenue, Cost of goods / materials, Payroll, Rent, Marketing, Admin, Taxes, Other opex — hang them under Income or Expense, then assign `odds_type=1` and `EXCLUDE_PL=0`. Add investing/financing leaves only when needed, with classes `2` / `3`.

Budget revenue already counts class `1` with `EXCLUDE_PL=0`. Stock-purchase COGS and some fund pickers already require `PID > 0`. The parent skeleton matches those readers.

## When to run the interview

After ledger enable (or health / empty type list for stickers DPS):

1. `base_accounts` empty (or no enabled rows), **or**
2. `base_account_move_types` empty / no reportable income and expense leaves, **or**
3. Health `ledger.chart_report`, `ledger.transfer_type`, or `ledger.fot_types` warns, **or**
4. Stickers **Create DPS** has no types while receipt acts need DPS, **or**
5. `finance` is enabled but P&L would be empty/nonsense (no operating leaves), **or**
6. Banks is on and `banks.default_move_type` warns.

If a chart already exists — **stop**; only add types the operator requests. Do not rename live roots just to match the examples.

## Interview (ask before insert)

1. **Locale for names** — language of `NAME` strings.
2. **Money accounts** — bank and/or cash; free-form names. Account `ID_TYPE`: `1` credit, `2` debit (usual operating = `2`).
3. **P&L breadth** — minimal (Variant A) vs small generic P&L lines (Variant B). Prefer A unless they list categories.
4. **Payroll** — module `payments`? → need `FOT_KIND=1` and `FOT_KIND=2` types (`ID_PAYMENT_ENABLED=1`) on bank/cash accounts, both under Expense.
5. **Stock receipts** — module `stickers` + DPS from acts? → at least one expense type with `ID_ACT_IN_ENABLED=1`, `DIRECTION=-1`, `PID` = Expense, `ID_ACCOUNT>0`, usually `ID_SUPPLIER_ENABLED=1`, `odds_type=1`, `EXCLUDE_PL=0`.
6. **Banks** — module `banks`? → unclassified expense article, then set `banks.default_move_type_id`.
7. **Financing / investing** — loans, dividends, capex now? If not, skip classes `2`/`3` leaves.
8. **Two or more accounts** — create the Transfers root with `linked_enabled=1`.

## Hard requirements (soft deps)

### `payments` / FOT

- Type `FOT_KIND=1`, `ID_PAYMENT_ENABLED=1`, `ID_ACCOUNT` = bank, parent = Expense, `DIRECTION=-1`.
- Type `FOT_KIND=2`, `ID_PAYMENT_ENABLED=1`, `ID_ACCOUNT` = cash, parent = Expense, `DIRECTION=-1`.
- Recommend `odds_type=1`, `EXCLUDE_PL=0` (operating payroll cost).
- Health: `ledger.fot_types`. Auto-DPS from a payment refuses a FOT type that is a root or has direction `0`.

### `stickers` act DPS

- At least one enabled type: `ID_ACT_IN_ENABLED=1`, `DIRECTION=-1`, parent = Expense, `ID_ACCOUNT>0`.
- Recommend `odds_type=1`, `EXCLUDE_PL=0` (stock purchase = operating cost in P&L).
- Bulk create skips acts that already have a move or zero act sum.

### `finance`

- Operating P&L needs income and expense leaves under a parent, direction `+1` / `-1`, `odds_type=1`, `EXCLUDE_PL=0`.
- Do not put ordinary opex under `odds_type=3`: it leaves operating costs and lands in the financing block.

### `banks`

- Default type is the unclassified **expense** article (`PID` = Expense, `DIRECTION=-1`), not a folder and not Transfers.

### General

- Day-to-day types: `ENABLED>0`, default `ID_ACCOUNT` when posting expects one.
- Ordinary posting refuses a root, a direction-`0` type, and a transfer type. Transfers between company accounts use `/ledger/transfers` and a type with `linked_enabled=1`.
- An old move already posted to a root can still be edited until its type changes. Reclassify it onto a working article when the operator agrees.

## Variant A — Minimal starter

Enough for ledger + stickers DPS + payments FOT + banks unclassified + a readable tiny P&L.

**Accounts**

| Role | Example NAME | Account ID_TYPE |
|------|--------------|----------------:|
| Bank | Bank | 2 |
| Cash | Cash | 2 |

**Roots** (create before leaves)

| Role | Example NAME | PID | DIRECTION | Flags |
|------|--------------|----:|----------:|-------|
| Income | Income | 0 | 0 | — |
| Expense | Expense | 0 | 0 | — |
| Transfers | Transfers | 0 | 0 | `linked_enabled` |

**Leaves** (parent = Income or Expense; operating `odds_type=1`, `EXCLUDE_PL=0` unless noted)

| Role | Parent | DIRECTION | Extra flags | Account | Example NAME |
|------|--------|----------:|-------------|---------|--------------|
| Operating revenue | Income | +1 | — | Bank | Sales |
| Unclassified bank lines | Expense | -1 | `supplier` | Bank | Unclassified |
| Stock / materials | Expense | -1 | `act_in`, `supplier` | Bank | Stock receipts |
| Payroll bank | Expense | -1 | `payment`, `FOT_KIND=1` | Bank | Payroll (bank) |
| Payroll cash | Expense | -1 | `payment`, `FOT_KIND=2` | Cash | Payroll (cash) |

If the operator’s locale is not English, translate these example `NAME` values when inserting — do not leave English labels on a non-English site without asking.

## Variant B — Generic P&L-shaped chart

Start from A, then add **operating** expense leaves the operator confirms (parent = Expense, `odds_type=1`, `EXCLUDE_PL=0`, `DIRECTION=-1`):

| P&L idea | Example NAME |
|----------|--------------|
| Cost of materials (if not only via stickers) | Materials |
| Rent | Rent |
| Marketing | Advertising |
| Admin / office | Office & admin |
| Bank fees | Bank fees |
| Taxes (operating) | Taxes |
| Other opex | Other expenses |

Optional income leaves (parent = Income, `DIRECTION=+1`, `odds_type=1`): Sales, Other income.

Add only when asked. Still hang them under Income or Expense:

| Class | odds_type | Parent | Examples |
|-------|----------:|--------|----------|
| Investing | 2 | Expense / Income | Capex; Asset sale (`IS_ASSET_SALE=1`) |
| Financing | 3 | Income / Expense | Loans in/out; owner capital; Dividends (`IS_DIV=1` on dividend expense if used) |

With `funds` enabled, every type with `odds_type=2` (investing) automatically gets the fund movement link on its moves (meta `fund_link`). For other classes set `fund_enabled=1` explicitly when the operator wants moves of that type tied to funds (e.g. capex booked as operating). Toggle it with a partial JSON update: `POST /account-move-types/{id}/edit?format=json` with just `fund_enabled=1`.

## How to insert

Prefer product UI/JSON:

```text
GET/POST /accounts, /accounts/new
GET/POST /account-move-types, /account-move-types/new
```

Fields of interest on types: `odds_type` (1|2|3), `exclude_pl`, `direction`, `account_id`, `pid`, `num`, flags (`act_in_enabled`, `payment_enabled`, `fot_kind`, `supplier_enabled`, `linked_enabled`, `fund_enabled`, …). JSON updates of an existing type are partial — send only the changed fields. JSON **create** is not partial: omitted `direction` becomes `0`.

On virgin DB with SQL access: insert accounts first, then the three roots, then leaves (`PID` after parents exist). No second table-prefix family.

Verify:

```bash
php bin/freesaas.php health --module=ledger --format=json
php bin/freesaas.php health --module=banks --format=json
# If finance enabled, open /finance/balance and confirm operating lines are not empty
```

Stickers: `/stickers/receipts` → bulk **Create DPS** → type list non-empty.

## Anti-patterns

- Hardcoding specific type **names** into product modules.
- Schema migration that always inserts a fixed chart.
- Naming in the wrong language without asking.
- Flat chart: working articles with `PID=0`.
- Working article with direction `0`, or posting onto Income / Expense.
- `act_in` / FOT types with `ID_ACCOUNT=0`, or FOT types that are roots.
- Bank default pointing at a folder, a root, or the transfer type.
- Ordinary opex as `odds_type=3` (leaves operating costs, pollutes financing P&L).
- Marking normal operating costs `EXCLUDE_PL=1` “to hide them” — they disappear from P&L for the wrong reason.
- Assuming stable numeric IDs across instances.
- Rewriting a live chart, or renaming roots, without the operator’s OK.

## Checklist

1. Detect empty/incomplete chart (counts, `ledger.chart_report`, `ledger.transfer_type`, `ledger.fot_types`, bank default, stickers type list, finance usefulness).
2. Interview (locale, accounts, P&L breadth, payroll, stock, banks, invest/fin, transfers).
3. Propose Variant A or B on the three-root skeleton; get OK.
4. Insert accounts → roots → leaves with parent, direction, `odds_type`, and integration flags. Set the bank default when banks is on.
5. Health + spot-check finance P&L/CF + one stickers/payments DPS if those modules are on.
6. Tell humans where to rename/reorder (`/account-move-types`, `NUM` / folders).
