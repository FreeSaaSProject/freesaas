# Terminals & therms

Product module `terminals`: device registry (`base_terminals`, `base_bracelets`), therm occupancy analytics (`base_termloads`, `base_fullstats`), and HTTP sync jobs. Secrets/URLs live in `cfg/modules/terminals.ini` (not platform `config.ini`). Legacy table `base_term_orders` may still exist from older installs; UI/import removed (Volga Termy feed no longer used).

Calendar day/week: chill/rest procedure chips are painted by `calendar.timeline.enrich` in this module (`TerminalsConfig::chillProductId()` + `notice` `chill#…`) — calendar only passes `id_good`/`notice`/`class`, no hardcoded product id. Footer ticket counts (oasis / non-oasis adult / non-oasis child) via `calendar.day.stats` → `FullstatsRepository::dayTypeCounts` (admin-data gate); calendar stays ticket-agnostic.

Live floor shell is **`GET|POST /t`**. **NFC entry stays GET forever** (Android WebView: `terminalid`=device CODE, `braceletid`; server issues `token` via redirect; staff claim / guest resolve on that GET). Navigation (`category`, `adminId`, `gids`, `getTime=1` slot UI, `doStart=2` cancel-confirm screen, `flyerOn`, `rename`) may stay GET. **Writes after page load are POST + CSRF** — same-site check plus session token *or* signed `tform` (HMAC of terminalid+braceletid+token, 24h; `TerminalFormGuard`), because the WebView may not keep the session cookie (slot commit `getTime`≥1e9, cancel with `doConfirm`, `braceletNum`, rename/phone, `unlinkClient`, `resetCache`). Mutating keys on GET are ignored (soft warn), not executed. Procedures written with **TIME_NET** + optional **chill** product (`chill_product_id`, default 16); cancel disables linked chill. Lead: global `lead_sec` for `/t` **listing** (default 180); per-device `base_terminals.LEAD_SEC` overrides when positive (0 = global). **commit** on `/t` uses `lead_sec=0` (oper parity — slot may slip inside the window). `lead_sec_api` for `/terminals/floor` (default 600). Own ini, not booking. `TerminalBooking` asserts the slot **before** 1C sale; on race after sale, best-effort unsale is shown in the `/t` stack. Soft-deps: `booking`, `procedures`, `workweeks`, optional spa instance pack (flyer/promoter discounts + term scans). Termy/legacy HTTP drop-in lives in the instance pack (`/api_termy.php`).

**Staff shift ends:** ini `ignore_staff_shift_windows=1` (default) — `/t` and `/terminals/floor` keep salon `work_hour_*` only and do **not** clip to the masseur’s PRICE_COL window (staff must still be on the day roster). Set to `0` to match site/API clipping. Site, MCP, and legacy API never read this flag.

### Discounts on `/t` (soft spa instance pack)

Settings: `/likespa/settings` → `cfg/modules/likespa.ini` (`flyer_enabled` / `flyer_discount`, `promo_position_ids`, `promo_discounts`, `discount_types` as `typeId:pct,…`). Per-terminal flyer button: `IS_TERMINAL_FLYER_DISCOUNT`.

| Mechanism | Behavior |
|-----------|----------|
| Client status % | From `base_client_statuses.discount` when client known |
| Flyer | Query `flyerOn=1` when terminal + system flyer enabled; replaces client % as base |
| Promoter | First scan that day by staff whose `status_id` ∈ `PROMO_POSITION_ID` writes `base_term_scans` with `DISCOUNT_ACTIVATED=1`; any later admin sees promo for that client (match `ID_1C` / `ID_USER` / `PHONE`) |
| Price | **max**(base, promo%) — not summed; promo capped by `DISCOUNTS_TYPES[type]`; sale uses paid `summ` + list `summ_default` |

Diagnose: `GET /terminals/t/status?format=json` → `terminals_t.discounts` (`promo_positions_configured`, `promo_mechanism_enabled`, `discounts_types_loaded`, flyer flags).

## Enable

```bash
# Copy modules/terminals/config.example.ini → cfg/modules/terminals.ini
# Set 1c_* / worker_token as needed

php bin/freesaas.php module enable terminals --format=json
php bin/freesaas.php module validate terminals
php bin/freesaas.php health --module=terminals
php bin/smoke.php
```

Ini flags: `registry_enabled`, `analytics_enabled`, `sync_enabled`.

Permissions: `terminals.view`, `terminals.edit`, `terminals.sync` (jobs use `worker_token`, not session).

## Human UI

| Path | Role |
|------|------|
| `/terminals` | Device list / CRUD |
| `/terminals/bracelets` | Bracelet UID ↔ NUM |
| `/terminals/termloads` | Day occupancy series |
| `/terminals/fullstats` | Ticket visits; filter `mark=unclassified\|classified`; force-load from 1C (LongJob, `terminals.sync`) |
| `/terminals/onec-map` | One client/day + salon services. Map = fullstats `ID1C_USER`↔CRM. Two local glues: phone ↔ `CLIENT_PHONE` (import); bracelet «Посетитель N» ↔ `CLIENT_VISITOR_CODE`/`nameanonim` (floor/booking + import). Diagnose: `GET /agent/terminals/onec-map-diag?day=`. History: `POST /agent/terminals/tickets-reimport`. |
| `/terminals/fullstats/classify` | Unique unclassified types → regex+LLM propose → apply (`terminals.edit`; soft `llm`) |
| `/terminals/settings` | Superadmin: flags + secrets + floor/API lead + chill product + `ignore_staff_shift_windows` |
| `/t` | Public NFC floor shell (no admin chrome) |
| `/terminals/t/status` | Staff diagnose for /t (claim / 1C / soft-deps) |
| `/terminals/1c` | **1C diagnostics** console (legacy `/1c`): bracelet/client lookup, price, sale/unsale, raw dump. Permission `terminals.edit`. Live API only (`onecLive`); no cheese-password — session auth. Modes: `/terminals/1c/{mode}` |
| `/terminals/floor` | Staff/agent procedure-mode book/cancel |

## Agent JSON (session)

Same routes as UI; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops`. Surface B — not `agent_token`. Public `/t` is not an assistant tool; use `terminals.t.get`.

```bash
curl -sS -b jar.txt 'https://example/terminals?format=json'
curl -sS -b jar.txt 'https://example/terminals/t/status?terminalid=1&format=json'
curl -sS -b jar.txt 'https://example/terminals/1c?format=json'
curl -sS -b jar.txt 'https://example/terminals/1c/clientByCard?NFCUID=503AE7A6&format=json'
curl -sS -b jar.txt -X POST -H 'Content-Type: application/json' -H 'Accept: application/json' \
  'https://example/terminals/floor' \
  -d '{"action":"book","product_id":9,"operator_id":51,"dt_start":1760500800,"terminal_id":1,"disable_1c":true}'
curl -sS -b jar.txt 'https://example/terminals/termloads?day=2026-10-06&format=json'
curl -sS -b jar.txt 'https://example/terminals/settings?format=json'
```

Smoke (no session): `GET /t/?terminalid=RealMe21V244&braceletid=STAFFUID` (or numeric id; token auto-issued via redirect). With `1c_enabled=0` stub bracelet is used; optional `disable1C=1` still works when 1C is on.

## Sync jobs (worker_token)

Header `X-Terminals-Token` (or POST body `token=`). POST only — no GET, no `?token=`.

```bash
curl -sS -X POST -H "X-Terminals-Token: $TOKEN" 'https://example/terminals/jobs/load'
curl -sS -X POST -H "X-Terminals-Token: $TOKEN" \
  'https://example/terminals/jobs/tickets' -d 'day=2026-10-06'
```

- `load` → 1C `club_workload` → `base_termloads` (minute sample)
- `tickets` → 1C `club_workload_detail` → replace day in `base_fullstats` (nested Volga fields; refuses wipe when no valid rows)

Platform Cron: `terminals.tickets` every 15m (today); `terminals.tickets_finalize` daily at 02:00 (yesterday). Staff UI force-load: `/terminals/fullstats` LongJob `terminals.tickets_import` (`from`/`to`, one day per tick).

**Schema (normalized):** visits in `base_fullstats` keep time/`ID1C_USER`/`IS_OASIS` plus `ID_TICKET_TYPE` → `base_fullstats_ticket_types` (name + classification). `TITLE_FULL` is not stored — reconstruct via `FullstatsTicketTitle` from `ONEC_PACKAGE_ID` + `ONEC_DOC_DATE` + `TITLE_NOTE`. Migration `007` only `CREATE`s the types table (cheap — safe for UI schema LongJob). Visit `ADD COLUMN`/`INDEX` (prefer `ALGORITHM=INSTANT` / `INPLACE`) + seed/backfill/junk/`DROP` legacy columns run in LongJob `terminals.fullstats_normalize` (`/terminals/fullstats/normalize`). Migration `008` finalizes DROP only when backfill already complete (no-op otherwise). On large DBs do not rely on schema-migrate UI for the ALTER — run the normalize LongJob (or CLI ticks) after `007`/`008` apply.

Classification enums (oper parity + oasis + abonement) live on the **type** row: `ID_TYPE` 0/1 child/2 senior/3 adult; `IS_LIMITED` 0/1 unlim/2–5 hours/9=1h; `IS_PAYER` 0/1 yes/2 no; `IS_ABONEMENT` 0/1 abonement/2 regular. Visit `IS_OASIS` 0/1 oasis/2 not (0 = provisional not-oasis). Oasis window defaults Sep–Dec 2026 (`oasis_window_start` / `oasis_window_end_excl` in `cfg/modules/terminals.ini`, end exclusive). Unclassified = type `ID_TYPE`/`IS_LIMITED`/`IS_PAYER`/`IS_ABONEMENT` is 0. Rules: certificates → adult + regular (not abonement); child → non-payer; adult/senior → payer; name containing "oasis" → oasis **only** for visits inside the window; name containing «абонемент» / N посещений → abonement, single-day entrance (even безлимит) → regular. BI `tickets_oasis` counts visit `IS_OASIS=1`; BI `tickets_abonement` counts type `IS_ABONEMENT`. Remaining zeros drain via Cron `terminals.oasis_backfill` (every 5m) or LongJob on `/terminals/fullstats`. List search `q=` filters type name / package id. Wizard `/terminals/fullstats/classify` applies by ticket type (updates catalog + visit oasis flags).

## Config keys

| Key | Purpose |
|-----|---------|
| `1c_enabled` | Global 1C link (legacy `1C_ENABLED`). `0` → stub/debug on `/t`, no live sale/unsale/bracelet; sync jobs skip |
| `1c_url`, `1c_auth`, `1c_apikey`, `1c_terminal`, `1c_uid` | 1C club API credentials |
| `worker_token` | Jobs auth |
| `booking_terminal_id`, `booking_admin_id` | Defaults for bots / floor tests |
| `ignore_staff_shift_windows` | `1` (default): `/t` ignores PRICE_COL end; `0`: clip like site/API |
| `oasis_window_start` | `Y-m-d` start of oasis season (default `2026-09-01`) |
| `oasis_window_end_excl` | `Y-m-d` exclusive end (default `2027-01-01` = through 2026-12-31) |

Per-request override: `/t/?…&disable1C=1` (even when `1c_enabled=1`).

Domain smoke (stub claim/book/cancel): `php bin/check-terminals-floor.php` (also section `terminals_floor` in `php bin/smoke.php`).

Per-device `CODE` stays in `base_terminals` and is shown in the `/terminals` list and edit form (not treated as a secret).

## 1C client binding & staff bracelet

Own tables (no ALTER of `base_clients` / `base_users`):

| Table | Role |
|-------|------|
| `base_client_onec_bindings` | Current 1C ticket id for a client (`onec_id` + `dt_valid` unix). Upsert by `client_id`; expire via `ClientOnecBindingsRepository::expireStale`. Visit history stays in `base_fullstats` / `base_procedures`. |
| `base_client_onec_map` | Durable `ID1C_USER` ↔ `client_id` for analytics (PK `onec_id`). Written on floor identity and booking with `onec_client_id`; **not** touched by fullstats day reload. UI `/terminals/onec-map` lists **visits with any salon procedure** same day (enabled, not restored — all TYPE). Cron `terminals.onec_map_purge` (daily, `onec_map_purge_days` default 3) drops map rows older than N days with **no** procedures ever — clients with procedures kept. Empty tickets stay in `base_fullstats` / BI volume. Index `idx_id1c_user` on `base_fullstats` (migration 012). Recipe `tickets_spa_conversion` uses all procedures; attributed revenue is unique per client×day (not multiplied across visits sharing one map); tables show map coverage % by ticket group/type. `tickets_oasis` still filters TYPE 48/49 only. |
| `base_staff_bracelets` | Permanent staff NFC UID ↔ `user_id`. Edit on staff user form via `core.user_edit.*` (persists in this table, not `UsersRepository`). |

Product nomenclature `base_products.onec_id`: column stays on catalog table; UI/save via `catalog.product_edit.sections` / `.save` when `terminals` is on. Catalog create/update never touch the column, so values remain if the module is disabled.

Not the same as `base_bracelets` (locker UID↔NUM registry) or `base_procedures.1C_BRACELET` (sale-time snapshot).

Terminal writers resolve staff with `StaffBraceletsRepository::findByUid` before guest ticket → `ClientOnecBindingsRepository` / `OnecClient::getBraceletInfo`.

### Employee-as-client settlement

When a staff NFC has a linked `base_clients.staff_user_id`, `/t` opens the employee guest floor (fake 1C client `999`, balance `9999`, live 1C off). On book:

1. Procedure `1C_ID` is set to **`999`** (not `stub-*`) so calendar `dayColumnStats` / revenue exclude it.
2. If the spa instance pack is on with `employee_settle_enabled=1` and **payments** is enabled, `EmployeeProcedureSettle::applyOnBook` inserts `base_payments` with `DIRECTION=-1`, `ACCOUNT=0`, `ID_USER` = staff user, `DESCR` = procedure payment line with procedure id (legacy DESCR template in likespa EmployeeProcedureSettle).

Cancel disables the procedure and does **not** delete/reverse that payment. Chill rows are not settled. Settings: `/likespa/settings`.

## Notes

- Column `IS_MASSEUR_MODE` — the live legacy column name uses a Cyrillic Ye in place of Latin E for shared DB compatibility; code must match the real column, not the Latin spelling in this doc.
- When `terminals` is enabled, the instance-pack term-scans UI soft-resolves terminal names.
