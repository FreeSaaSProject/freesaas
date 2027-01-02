# Account ledger (DPS)

Product module `ledger`: company accounts, move types, account moves, bank reconciliations, promised payments, optional auto-DPS from `payments`.

## Enable

```bash
php bin/freesaas.php module enable ledger --format=json
# optional soft deps:
# php bin/freesaas.php module enable payments stickers suppliers funds --format=json
```

Mark payroll move types on `/account-move-types` via **FOT role** (`FOT_KIND`: bank=1 / cash=2) — that **is** the payout family (no extra “FOT family” checkbox). Employer tax/contribution types get **`IS_PAYROLL_BURDEN`** (НДФЛ/ПФР/…); finance directions use accrued % + burden×share, not raw cash `FOT_KIND` as direct DPS. Names are free-form (any locale).

**P&L direction (`ID_PROCEDURE_TYPE` = `procedure_type`):** set per move on `/ledger/moves/{id}/edit`, bulk **Set P&L direction** on `/ledger/moves`, or default on the move type (`procedure_type_id` + optional `apply_procedure_type_to_moves=1` to overwrite all DPS of that type). New moves inherit the type default when procedure_type is empty.

**No built-in chart seed.** After enable, if accounts/types are empty (or FOT/act-in missing for soft deps), the agent must interview the operator and create a structure — see **[ledger-chart.md](ledger-chart.md)**. The skeleton is mandatory: roots Income, Expense, and Transfers (`linked_enabled` on Transfers); every working article sits under Income or Expense with direction `+1` or `-1`. Reports ignore folder names and skip roots and direction `0`. Do not hardcode brand-specific type names into modules. Health: `ledger.chart_report`, `ledger.transfer_type`, `ledger.fot_types`.

Stickers receipt list: bulk **Create DPS…** picks a move type with `ID_ACT_IN_ENABLED` (needs `ledger.edit`); there are no fixed “consumables/tea/…” actions.

## Human UI

| Path | Role |
|------|------|
| `/accounts` | Company accounts (director `SUPERADMIN_ACCESS`; staff ACL does not open this screen) |
| `/account-move-types` | Move types + field flags |
| `/ledger/moves` | Moves list, filters, recon when account selected |
| `/ledger/moves/new` · `/{id}/edit` | Create/edit (type-gated fields, promised dates) |
| `/ledger/moves/attach-act` | Attach stickers receipt act |
| `/ledger/transfers/new` · `/{id}/edit` | Paired transfer (both legs); linked moves redirect here from `/ledger/moves/{id}/edit` |
| `/ledger/settings` | Director: show/hide Split, accrual-spread, and P&L direction. Split/accrual off is refused until those moves are cleared (`?is_split=1`, `?accrual=1`). Direction can be hidden even if some moves already have `ID_PROCEDURE_TYPE`; stored tags stay in reports. |

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. Ops: `module.json` → `agent.ops`.

```bash
curl -sS -b jar.txt 'https://example/ledger/moves?format=json&account_id=20&promise=3'
curl -sS -b jar.txt 'https://example/ledger/moves/123/edit?format=json'
curl -sS -b jar.txt -X POST 'https://example/ledger/moves/new?format=json' \
  -d 'type_id=4&account_id=20&direction=-1&summ=1%20203%20323,23&dt=2026-10-31T12:00&descr=test'
curl -sS -b jar.txt -X POST 'https://example/ledger/moves/123/edit?format=json' \
  -d 'action=copy'
curl -sS -b jar.txt -X POST 'https://example/ledger/moves/123/edit?format=json' \
  -d 'action=delete'
curl -sS -b jar.txt -X POST 'https://example/ledger/moves?format=json' \
  -d 'recon_action=save&recon_account_id=20&bank_balance=1000'
curl -sS -b jar.txt 'https://example/ledger/moves/attach-act?format=json&id=123'
curl -sS -b jar.txt -X POST 'https://example/ledger/moves/attach-act?format=json' \
  -d 'ids=123&act2_in=456'
```

### Transfers

Paired moves (`ID_MOVEMENT_LINKED`) open only via `/ledger/transfers/{id}/edit` (either leg). Opening `/ledger/moves/{id}/edit` redirects there.

### Copy / delete

| Op | Form |
|----|------|
| `ledger.moves.copy` | `POST /ledger/moves/{id}/edit` · `action=copy` → new move (dt=now, `(copy)` in descr), JSON `{id, source_id, row}` |
| `ledger.moves.delete` | `POST /ledger/moves/{id}/edit` · `action=delete` soft-delete |

UI bulk **Copy and open** is the same copy for a single selected row (`max_selection=1`).

Sums (`summ`, recon `bank_balance`) accept clipboard forms like `1 203 323,23`.

### Filters on `/ledger/moves`

`q`, `account_id`, `type_id`, `type_ids` (several types: comma list `5,7` or `type_ids[]=5&type_ids[]=7`; the UI filter is a checkbox dropdown; legacy `type_id` is merged in), `direction` (`1` income / `-1` expense), `date_from` / `date_to` (inclusive `YYYY-MM-DD`), `year`, `month`, `payment_id`, `supplier_id`, `promise` (`1` open / `2` done / `3` overdue).

With `account_id`, JSON includes `balance`, `recon_today`, `recs_by_move_id`, `orphan_recs`.

### Period lock (RM-11) + account ACL

On an **active** reconciliation with `|bank − system| ≈ 0`, staff with `ledger.period_lock` can set **Close period**. That blocks create/update/delete/transfer/rollback of DPS with accounting date `DT` ≤ end of that recon day for the account (transfers blocked if **either** side is locked). Unlock does not require zero delta; lock does not clear revision history. Bank statement ingest (`banks` sync / file import) still creates and links DPS in a locked period: the cash already moved at the bank. Staff card edits stay blocked.

```bash
curl -sS -b jar.txt -X POST 'https://example/ledger/moves?format=json' \
  -d 'recon_action=period_lock&recon_account_id=20&recon_id=55&period_locked=1'
```

Staff ACL on `/accounts/{id}/edit` (`acl_user_ids[]`): empty = **superadmin only**. Staff need `ledger.view` or `ledger.edit` **and** an explicit ACL checkbox on each account. The checkbox list omits superadmin, `IS_HIDDEN`, and users without ledger rights (so a checked box always means they can enter ledger and use the account). `/ledger/moves` lists only DPS of allowed accounts; pickers show only those accounts. `/accounts` stays director-only: ACL grants work on DPS, not chart edit.

Move edit shows revision history; `action=restore_revision&revision_id=N` restores a snapshot while the period is open.

### Move types (`ledger.types.*`)

`POST /account-move-types/{id}/edit?format=json` is a **partial** update: omitted fields keep their current values, so send only what changes (e.g. `fund_enabled=1`). The HTML form still treats an unchecked checkbox as `0`. Create (`/account-move-types/new`) needs `name`; omitted flags default to `0`.

`ledger.types.get` / `.list` return the raw flags plus keys added by enabled modules through `ledger.types.meta` (for example `fund_link` from `funds`).

### Extension hooks

Ledger does not know about other modules; they plug in via EventBus:

| Event | Payload | Use |
|-------|---------|-----|
| `ledger.types.meta` | `{meta: {typeId: row}}` | Add derived keys to type metadata (form gating, JSON) |
| `ledger.moves.form.fields` | `{id, row, type, type_meta, html[]}` | Extra fields inside the move form. Wrap them in `data-ledger-requires-meta="<key>"` to show only when the selected type has `meta[key] > 0` (inputs inside are disabled otherwise) |
| `ledger.moves.validate` | `{data, type, post, move_id, existing, error}` | Validate before save; set `error` to reject (400 in JSON). Only `fund_movement_id` in `data` is writable |
| `ledger.moves.preview` | `{id, existing, type, data{account_id,type_id,direction,summ,dt}, html[], warnings[]}` | Live, side-effect-free hints for the typed move (`GET /ledger/moves/preview`, called by the form JS on input). Subscribers append HTML chunks (escape yourself) and/or warnings; never block here (use `ledger.moves.validate` to reject) |
| `ledger.moves.edit.sections` | `{id, row, type, html[], data{}}` | Sections under the form; `data.<module>` is returned to agents as `extensions.<module>` in `ledger.moves.get` |
| `ledger.moves.badges` | `{ids, type_by_move, by_id}` | Chips in list / edit header |
| `ledger.moves.counterparties` | `{moves{id: descr}, by_id{id: {name, inn}}}` | Prefill for quick counterparty creation (`ledger.moves.supplier.create`); `banks` answers from the statement |

`fund_movement_id` is ledger's own column (`ID_FUND_MOVEMENT`): when the form or agent omits it, the current value is kept. Without a `funds` listener it is stored as sent.

### Reconciliations (`ledger.reconcile`)

Advisory bank-balance markers only — they do **not** lock create/edit/delete of moves.

Embedded on `/ledger/moves?account_id=…` (single account). Cross-account **day board**: optional module [`recons`](../../recons/docs/agent.md) (`/recons/day`, ops `recons.day` / `recons.day.write`).

POST `/ledger/moves` with `recon_action` (op `ledger.moves.recon`):

| Action | Fields |
|--------|--------|
| `save` | `recon_account_id`, `bank_balance` |
| `update` | `recon_id`, `recon_account_id`, `bank_balance` |
| `delete` | `recon_id`, `recon_account_id` (today only) |
| `disable` | `recon_id`, `reason` (past only) |

### Promised payments

- `dt` = posted/accounting date (balance & reports)
- `dt_promised` = physical execution day (empty = off)
- `promise_executed` only when promise date ≤ now

**Not a refund.** A promised payment is “booked now, cash later”. A refund is “cash moves now, but exclude from P&L”.

### Card settings

`/ledger/settings` (superadmin): **Enable split**, **Enable accrual spread**, **Show P&L direction**. Default on. The page counts live moves with `IS_SPLIT=1`, `ACCRUAL_MONTHS>1`, and `ID_PROCEDURE_TYPE>0`. Split/accrual off is refused while that count is above zero: reports still use the stored lines, but without the editor a later amount change would desync cash and type attribution. Direction hide is allowed with tagged moves: amounts stay, reports keep the stored tags. `/finance/directions` has no separate switch; it exists while the `finance` module is enabled. Refund («out of P&L») is independent of split and accrual; it only excludes split on the same card.

### Splits (one bank amount → several types)

**When:** one bank/POS line mixes articles (rent+utilities, goods+fixed assets, two business lines).

**Human UI** on `/ledger/moves/{id}/edit`:

1. Enter account, direction, **total** `summ` (bank amount).
2. Open **Split by type** → **Add line** (≥2 rows).
3. Each row: move type + amount. Σ rows must equal `summ` (save rejects otherwise).
4. Parent `type_id` becomes the first split type (list filters still work).

**Agent:**

```bash
# Create split (sum of splits = summ)
curl -sS -b jar.txt -X POST 'https://example/ledger/moves/new?format=json' \
  -d 'account_id=3&type_id=8&direction=-1&summ=85000&descr=rent%2Butils' \
  -d 'splits[0][type_id]=8&splits[0][summ]=70000' \
  -d 'splits[1][type_id]=16&splits[1][summ]=15000'
```

Or JSON body with `"splits":[{"type_id":8,"summ":"70000"},{"type_id":16,"summ":"15000"}]`.

Omit `splits` / `split_editor` on update to leave existing lines unchanged. Send empty splits (HTML always posts `split_editor=1`) to clear.

**Reports:** cash/account balance uses the **parent** once. ODDS type lines and P&L use **split lines** via `EffectiveMovesSql` (no double-count).

### Refunds (flag for UX / pairing; same signed amounts in ODDS and cash P&L)

**When:** returning money to a client/supplier. Mark the refunding move so UI can pair it with the original. Cash P&L keeps both legs (net like ODDS) — stripping only the refund leg created phantom P&L and broke balance A=L.

1. Create the cash move (usually opposite direction to the original).
2. Open **Refund** → check **This is a refund**.
3. Optionally set **Original move** ID. Suggestions = recent moves on the **same account**, ranked by opposite direction + similar amount.

```bash
curl -sS -b jar.txt -X POST 'https://example/ledger/moves/new?format=json' \
  -d 'account_id=3&type_id=12&direction=-1&summ=5000&descr=refund' \
  -d 'is_refund=1&refund_of_move_id=7482'
```

**Split XOR refund:** do not combine on one move. UI hides the split block when refund is checked (and clears split lines); server rejects `is_refund=1` with non-empty `splits`.

**Directions of cash:** refunds apply to **both** cases — refund of client income (usually outflow) and refund from a supplier of a prior expense (usually inflow). Flag goes on the **refunding** move, not on the original. Not limited to expenses.

### P&L direction (`ID_PROCEDURE_TYPE`)

Equals `base_procedure_types.ID` (same axis as rates/skills). **Not** a catalog folder and **not** the DPS move type (`ID_TYPE` on moves → `base_account_move_types`). API/UI field: `procedure_type_id`. Default on the move type; bulk `set_procedure_type` on the moves list.

### Demo rows on this instance

Marked `[RM01-DEMO]` in description (safe to delete before prod migrate):

| Kind | Open |
|------|------|
| Split rent+IT | `/ledger/moves/7481/edit` |
| Original income | `/ledger/moves/7482/edit` |
| Refund of #7482 | `/ledger/moves/7483/edit` |
| Promised (contrast) | `/ledger/moves/7484/edit` |

## Soft deps

| Module | Effect |
|--------|--------|
| `payments` | Payment ID + multi-allocation (`base_payment_move_links`) via `ledger.moves.edit.sections`; links cleared on `ledger.moves.deleted`; auto-DPS (`ledger.from_payment`) still available |
| `banks` | Statement sync toolbar on `/ledger/moves` when account is linked (`ledger.moves.list.toolbar` → `/banks/sync-account`); badges; filter `bank_review=1` for unclassified bank moves |
| `remittances` | Badges on matching inflows; `ledger.moves.list.where` / `.filters` / `.forms` for `remit_review` and acknowledgement |
| `suppliers` | Counterparty field |
| `stickers` | Act-in attach |
| `funds` | Fund movement select, «create fund movement from this move», fund badge, `extensions.funds`; type meta `fund_link` = flag `ID_FUND_ENABLED` or cash-flow class Investments — see [funds.md](../../funds/docs/agent.md) |

## Health

`ledger.fot_types` — warns if no enabled move type has `FOT_KIND=1` (bank) and/or `FOT_KIND=2` (cash).
