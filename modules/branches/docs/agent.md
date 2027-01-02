# Branches (`branches`)

Multi-location module (`runtime: both`, beta) for networks that combine **shared** capabilities (single client database, call center, loyalty/certificates, cross-branch BI) with **per-branch** operations (`ID_BRANCH = 0` shared/network vs `ID_BRANCH = N` specific branch).

For 100% independent legal entities or franchisees with zero shared clients/call-center/modules, deploy separate FreeSaaS instances instead.

## Owned tables

- `base_branches` — branch directory, working hours override, default price column (`price`..`price5`), allowed catalog root folders (`CATALOG_ROOT_IDS`).
- `base_staff_branches` — staff user ↔ allowed branch IDs.
- `base_branch_products` — per-branch service enable/disable and optional `PRICE_OVERRIDE`.

Additive foreign columns (`ID_BRANCH INT UNSIGNED NOT NULL DEFAULT 0`, documented in `docs/TABLE_MAP.md`, not in `tables[]`): `base_workweeks`, `base_events`, `base_orders`, `base_procedures`, `base_tables`, `base_resources`, `base_cabinets`, `base_stocks`, `base_accounts`, `base_site_hosts`, `base_calls`; plus role capability `BRANCHES_ALL` on `base_admin_statuses`.

## Enable

```bash
php bin/freesaas.php module enable branches --accept-risk --format=json
php bin/freesaas.php migrate run --module=branches --format=json
```

## Staff ACL & Context Switcher

- Role flag **`BRANCHES_ALL`** (or `SUPERADMIN_ACCESS`): sees all branches and can select **All branches (`0`)** in the rail switcher (call center, accounting, network managers).
- Receptionists / local managers: assign allowed branches on `/users/{id}/edit` (`base_staff_branches`); `BranchContext::currentBranchId()` clamps their session to an allowed branch.
- Switcher endpoint: `GET|POST /branches/switch` (`branch_id`).

## Readiness (`ID_BRANCH = 0` means "not assigned")

Required in a branch once the module is active: shifts, visits, orders, procedures, tables, resources, cabinets (`base_cabinets.ID_BRANCH`). They are **hidden** inside a branch context while `ID_BRANCH = 0` and **rejected on write** from an interactive staff session (`BranchContext::requireWriteBranch`; a single enabled branch is auto-used). `0` stays legitimate for shared scopes: stocks, DPS accounts, site hosts, calls.

- `/branches/readiness` (`branches.edit`) — counts per scope + attach as LongJob `branches.readiness_assign` (POST `action=job_start|job_tick|job_cancel`, ID chunks of 5000 per step; journals have hundreds of thousands of rows on MyISAM). Order: shifts (staff with a single assigned branch go there, `by_staff=1`) → visits/procedures/orders inherit the branch of the linked visit or the operator's shift of that day → remainder to `target_branch_id`. `dry_run=1` only counts (simulated: no transaction rollback on MyISAM). An interrupted apply is safe to restart (only `ID_BRANCH = 0` rows are touched).
- First branch: the create form offers "attach all existing data" (default on) → redirects to readiness and auto-starts the job.
- System chip «Branches!» (`core.notices.collect`) shows while required scopes still have unassigned rows.
- A shift cannot be placed on staff in a branch outside their `base_staff_branches` (when they have explicit assignments and no `BRANCHES_ALL`).

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `modules/branches/module.json` → `agent.ops`:

- `branches.list` — `GET /branches`
- `branches.get` — `GET /branches/{id}/edit`
- `branches.create` — `POST /branches/new`
- `branches.update` — `POST /branches/{id}/edit`
- `branches.delete` — `POST /branches/{id}/edit` (`action=delete`)
- `branches.catalog.get` / `branches.catalog.save` — `/branches/{id}/catalog` (`action=save|reset`)
- `branches.context.get` / `branches.context.switch` — `/branches/switch`
- `branches.readiness` / `branches.readiness.assign` — `/branches/readiness` (`target_branch_id`, `scopes[]`, `by_staff`, `action=preview|apply`)
