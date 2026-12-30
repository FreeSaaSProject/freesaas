# AGENTS.md — FreeSaaS

Instructions for coding agents working in this repository. Human guide: [`docs/GUIDE.md`](docs/GUIDE.md). Table ownership: [`docs/TABLE_MAP.md`](docs/TABLE_MAP.md). Agent-native audit and platform/module requirements: [`docs/agent-native-audit.md`](docs/agent-native-audit.md). Operation runbooks: [`docs/agents/`](docs/agents/). Quick path: [`docs/agents/QUICKSTART.md`](docs/agents/QUICKSTART.md). Auth surfaces: [`docs/agents/agent-surfaces.md`](docs/agents/agent-surfaces.md).

**License / contributions:** AGPL-3.0-or-later ([`LICENSE`](LICENSE)); optional commercial terms ([`COMMERCIAL-LICENSE.md`](COMMERCIAL-LICENSE.md)). External PRs require a CLA — [`CONTRIBUTING.md`](CONTRIBUTING.md) / [`CLA.md`](CLA.md).

## Stack

- PHP 8.1+ (CI matrix 8.1 / 8.2 / 8.4) with `declare(strict_types=1);`, no Composer framework. Do not add 7.x-only workarounds; avoid functions deprecated in 8.5 (`bin/check-php-deprecated.php`).
- Front controllers: `index.php` (admin) / `site.php` (storefront) → `app/bootstrap.php` → `Router::dispatch()`. Role: `AppRuntime` + optional `module.json` `runtime` (`admin`\|`storefront`\|`both`).
- MySQL via PDO (`app/Database.php`). Platform config: `cfg/config.ini`; module settings: `cfg/modules/<id>.ini`.
- Modules under `modules/<id>/` with `module.json` + `bootstrap.php`.
- Agent/ops CLI: `php bin/freesaas.php` (see GUIDE CLI / `docs/agent-native-audit.md`). First install: `bootstrap` or `POST /agent/bootstrap` ([`docs/agents/install.md`](docs/agents/install.md)). HTTP twin for shared hosting: `/agent/*` + `app.agent_token` ([`docs/agents/remote-api.md`](docs/agents/remote-api.md)). Smoke: `php bin/smoke.php`.

## Hard rules (do not violate)

1. **Runtime SQL only against `base_*` tables** (and `information_schema` probes). Do not invent a second table-prefix family. Own tables go in the module’s `module.json` → `tables` and additive migrations.
2. **New tables / columns use `base_*`.** Prefer additive migrations (`CREATE IF NOT EXISTS`, `ALTER` with existence checks).
3. **Do not invent a second routing/DI layer.** Register routes in module `bootstrap.php` via `ModuleManager::registerRoute`. Use `View::render`, `EventBus`, existing repositories.
4. **Cross-module UI/behavior goes through EventBus**, not by hard-coupling pages of another module when a hook already exists (see `hooks` in each `module.json`).
5. **UI chrome via i18n (mandatory for every module):** use `t('module.key')` / `te()` / `tj()`; catalogs in `modules/<id>/lang/{ru,en,zh}.php` (and `app/lang/` for shared). New modules ship **ru + en + zh** from day one (platform locales). Omitting `zh.php` falls back to Russian for that module — do not rely on it for new work. Do not hardcode UI language in views/pages/`module.json` labels. English for code identifiers; short focused diffs; no drive-by refactors or unsolicited markdown docs. UGC and DB status `NAME` values are not translated. **Words people say or type** (confirm phrases, units, column titles, «other») are dictionary keys too: `<module>.words.<name>` = `a|b|stem*` in every locale, read with `I18n::words()` / `I18n::wordsRe()` across all languages — never a word list or a regex of one language in code; to recognise an own error message use `I18n::isText($message, $key)` (`bin/check-words.php`). Exceptions: fields of external formats (1C, banks, SBIS), transliteration and stemming tables, prompts, migrations. `agent.ops` texts are English only.
6. **Do not commit secrets** (`cfg/config.ini`, `cfg/modules/*.ini` with real passwords). Platform keys go in `config.example.ini`; product keys in `modules/<id>/config.example.ini` only.
7. **Do not disable or remove `core`.** Module enable/disable is via `Config::setModuleEnabled` / UI `/modules` / `[modules]` in ini.
8. **Do not hardcode product module UI/config into `app/` or core views.** Rail group weights: `ModuleManager::registerMenuGroup`. Module CSS/JS: `Assets::register`. Staff edit fields: `EventBus` `core.user_edit.sections` / `save` / `profile`. Role flags: `StatusesRepository::registerFieldGroup`. Module ini sections: `cfg/modules/<section>.ini` (not new blocks in `config.example.ini`). Shared `core.menu.group.*` weights only in `modules/core/bootstrap.php`.
9. **Least privilege for staff roles.** `SUPERADMIN_ACCESS` is a bypass, not a permission set: it skips every `Auth::can()` check. Give it to the director / first admin only — never to product staff, and never copy it into a new role. Ordinary admin roles get explicit `permissions[]` on the user plus the flags they actually use (`CONTROL_ACCESS`, `EVT_ASSIGN`, `CAN_BE_ASSIGNED`, `SHOW_ADMINISTRATOR_DATA`, …). Screens gated with `'capability' => 'SUPERADMIN_ACCESS'` (module settings, statuses/roles, updates, OAuth/MCP) stay director-only by design. Staff pickers must use `UsersRepository::listEnabledStaff()` / `staffNamesIncluding()`; `listForCopy()` is only for copyFrom templates and intentionally hides `SUPERADMIN_ACCESS` roles. **Filter selectors on list pages** (`?user_id=`, `?manager_id=`, `?project_id=`, …) show only entities that actually appear in the visible dataset: collect DISTINCT ids with the same visibility and excluded rules as the list (ignore the other filters), then pass them to the owning helper — `UsersRepository::staffFilterOptions($ids, $selectedIdFromUrl)` for staff, `ProjectsRepository::filterOptions($ids, $selectedIdFromUrl)` for projects. Never feed `listEnabledStaff()` or `listProjects()` into a filter selector. Form selects (assignees, pickers in create/edit forms) keep the full list.
10. **One place for module versions (updates).** UpdateEngine reads only `modules/<id>/module.json` → `version` (platform = `modules/core/module.json`). Prefer `php bin/freesaas.php module bump <id>` (`--patch` default, or `--minor` / `--major` / `--set=x.y.z`). Do **not** edit root `VERSION` by hand (derived copy of core, synced by bump/release). Do not bump versions inside `modules-catalog.json` manually.
11. **Declare personal data in `module.json` → `data`.** Every product module lists columns of its tables that hold personal/health/biometric/financial/secret data (`data.tables`, `data.keys`, `data.ignore`) so the AI egress control and test-copy sanitizing know them; never hardcode country-specific patterns in code — text patterns go in the security module's JSON packs. After adding a column run `php bin/check-data-classes.php` (must report 0 unclassified).

## Request flow (mental model)

```
index.php → Config + Auth session → ModuleManager::discover + bootEnabled
→ Router: match path/{params}, methods, public|Auth::check, Auth::can(permission)
→ handler (usually require modules/<id>/pages/*.php) → View::render
```

Route params: `Router::param('id')`. Redirect: `redirect('/path')`. Escape output: `e()`, `e_nl()`, `safe_html()`, `comment_html()`. UI strings: `t()` / `te()` / `tj()` (see I18n).

## Where to put code

| Need | Place |
|------|--------|
| Shared platform service | `app/*.php` (only if truly cross-module; prefer module lib otherwise). Examples: `ListQuery` (pager + column sort), `I18n`, `Cron` (hard tick registry), `LongJob` (heavy start/tick/cancel — [`docs/agents/long-jobs.md`](docs/agents/long-jobs.md)). Self-update: facade `UpdateEngine` + `app/Update/*`. DB hub: facade `DbTools` + `app/Db/*`. |
| Long / heavy staff op | `LongJob::register` in module `bootstrap.php` (module-owned `defaults`/`contexts` for `tick_seconds`); POST start/tick/cancel on module routes; UI `LongJobPanel` + `_longjob_panel`. Not Cron; not edge `jobs/*`. |
| Scheduled background job | `Cron::register` in module `bootstrap.php` (`every` or `daily_at` + handler). Host: one `*/5` → `/cron/tick` (AgentAuth) or `php bin/freesaas.php cron tick`. Journal UI `/cron`. See [`docs/agents/cron.md`](docs/agents/cron.md). Do not add per-task host crontab lines. |
| UI translation strings | `modules/<id>/lang/{ru,en,zh}.php` or `app/lang/` for shared chrome; keys like `core.layout.logout` |
| New product feature | New or existing `modules/<id>/` |
| HTTP endpoint | `ModuleManager::registerRoute` in that module’s `bootstrap.php` + `pages/` |
| HTML for a page | `modules/<id>/views/` + `View::render($name, $data, 'layout', $moduleId)`. Action row: **`page-actions`**. Edit delete: `EntityDelete::form` after `</form>` — see GUIDE. |
| SQL / domain logic | `modules/<id>/lib/*Repository.php` |
| Schema change | `modules/<id>/migrations/NNN_description.php` returning `function (PDO $pdo): void` |
| One-time data seed/import | `modules/<id>/migrators/<id>.php` + entry in `module.json` `migrators` |
| Extend home widgets / news card / comment form | `EventBus::on(...)` in `bootstrap.php` |
| List row selection / group ops | `BulkActions::register($listId, $action, …)` in bootstrap; view helpers `th`/`td`/`bar`; dependency blocks via `EventBus::on('core.bulk.check_item')` |
| Breadcrumb trail UI | Page passes `breadcrumbs` (+ optional `breadcrumbs_aria`) to `View::render`; layout always draws them at top of `<main>` via `Breadcrumbs` (`modules/core/lib/Breadcrumbs.php`). If omitted, auto from menu + page title. Ancestor hrefs get `NavContext::up()` (keep list filters when `ret` path matches). Layout shows `[Return]` via `NavContext::returnUrl()` when `ret` is set. |
| Return / list filters | Automatic via `NavContext` (`app/NavContext.php`): `View::enrichContent` on render, `redirect()` → `redirectUrl()`, breadcrumbs `[Return]`, `core.js` for dynamic links. Modules should not wire `ret=` manually. Opt-out: `data-nav-no-ret`. Do not invent per-module open-redirect helpers. |
| Module CSS/JS | `modules/<id>/assets/{css,js}/` + `Assets::register($id, …)` in bootstrap. `View::render(..., $id)` auto-queues; embeds call `Assets::need('other')`. Core chrome: `assets/css/core.css`, `assets/js/core.js`. |
| Product JSON for agents | Optional `module.json` → `agent.ops[]` (id/method/path/permission/description). Same routes as UI; respond when `AgentHttp::wantsJson()` via `AgentHttp::emit` / `error`. Session + module permissions — not platform `/agent/*`. See [`docs/agents/module-agent-api.md`](docs/agents/module-agent-api.md). |
| Rail menu group order | Owning module: `ModuleManager::registerMenuGroup('myid.menu.group', 35)` in bootstrap (same key as `menu[].group`). Optional 3rd arg = section landing path (title click). Shared chrome groups (`core.menu.group.*`) only in `modules/core/bootstrap.php` (`core.menu.group.data_security` «Data & security» holds security, backups, `/db`, import, onec — set `menu[].group` to it, never re-register). Never append product keys to `app/ModuleManager.php`. Optional `menu[].when_config: "section.key"` hides the item unless that ini flag is truthy (opt-in features). Same translated group title merges into one rail section. Within a section, optional `menu[].kind`: `work` (default) → `crud` → `settings` (paths like `/module/settings` auto-`settings`), then `num`. The rail collapses every visible `kind=settings` item of a section into one «Settings» link; those screens appear as tabs (`ModuleManager::settingsTabsForPath`). Last group `core.menu.group.system` is «System», not «Settings». |
| Staff user edit fields | `EventBus::on('core.user_edit.sections'|'save'|'profile')` in owning module; do not add product checkboxes to `modules/core/views/user_edit.php`. |
| Role status flag groups | `StatusesRepository::registerFieldGroup([...])` in owning bootstrap (`when` = module id). Core keeps only `when=always` groups. |
| Module config / secrets | Live: `cfg/modules/<id>.ini` (gitignored). Example: `modules/<id>/config.example.ini`. Platform only in `cfg/config.ini` (`connect`/`app`/`salts`/`modules`). `Config::get/set` unchanged for callers. Credentials at rest: opt-in `[app] secrets_encrypt=1` (`app/Secrets.php`, key `cfg/secret.key`); a DB column holding a reversible credential is sealed only after its repository calls `Secrets::openDb/openRow` on read and `Secrets::protectDb` on write, then declare it in `module.json` → `data.sealed` ([`docs/agents/security.md`](docs/agents/security.md)). |

Layouts always live in `modules/core/views/` (`layout`, `layout_auth`, `error`).

## Module checklist (new module)

Create `modules/<id>/` with:

1. `module.json` — required keys: `id`, `name`, `version`, `type` (`product`), `requires` (at least `"core": ">=0.3.0"`), `permissions`, `menu` (if nav), `tables`, `hooks` (document emit/subscribe), `routes.pages` (list paths for humans; real routes are in bootstrap). Recommended: `description` (i18n key `{id}.module.description`), `catalog` (`categories[]` many-to-many / `maturity`=`alpha|beta|release` / `tags` / `screenshots` — allowlists in `app/ModuleCatalog.php`). Optional: `agent.ops` for product JSON ([`docs/agents/module-agent-api.md`](docs/agents/module-agent-api.md)). Optional `majorChanges[]` (`id`, `version`, `date` YYYY-MM-DD, `title`/`benefit` i18n keys `<id>.change.<key>.*`, `path?`, `area?`): add **one entry in the same commit** as every version bump that changes what a user sees or can do (new screen/setting/flow/report) — it feeds the advisor «Improvements» journal; fixes and mass patch bumps get none ([`docs/agents/advisor.md`](docs/agents/advisor.md)).
2. **i18n (required):** `lang/ru.php` + `lang/en.php` + `lang/zh.php` with all UI chrome strings. `module.json` `name`, `description`, `menu[].title|group`, and `permissions[].label` must be translation **keys** (e.g. `myid.menu.list`), not hardcoded language text. Also ship `{id}.module.summary` (when to enable / deps in words) for the modules catalog and agents. Views/pages/bootstrap/lib labels use `t()` / `te()` / `tj()` — never hardcode Russian, English, or Chinese UI copy.
3. `bootstrap.php` — `require_once` libs; `Assets::register` if CSS/JS; `ModuleManager::registerMenuGroup` if own rail group; `StatusesRepository::registerFieldGroup` if role flags; register routes; subscribe EventBus (incl. `core.user_edit.*` when adding staff fields).
4. Optional: `pages/`, `views/`, `lib/`, `migrations/`, `assets/{css,js}/`, `assets/catalog/` screenshots, `config.example.ini`.
5. Activate: UI `/modules/{id}/activate` or `module activate` (enable + grants + `setup.steps`; absent `[modules]` key = off). Copy module config example → `cfg/modules/<id>.ini` if the module needs ini settings. Declare `setup.steps` in `module.json` (may be `[]`).
6. New product module in the monorepo: regenerate and commit `modules-catalog.json` (`php bin/build-modules-catalog.php`) so other instances can see it under **Modules → Available to install** (UpdateEngine).
7. **Customer offer (required for public modules):** add a `configurator` block to `module.json` — `role` (`feature`\|`option`\|`integration`\|`part`\|`base`\|`system`\|`hidden`) plus `area` / `of` / `group`, and for anything a customer can pick the keys `<id>.module.offer` (≤ 30 chars) and `<id>.module.pitch` (≤ 70 chars) in ru + en + zh: what the customer gets, not the module name. Dependencies are taken from `requires`. Private instance packs carry no block. Check: `php bin/check-configurator.php` ([`docs/agents/configurator.md`](docs/agents/configurator.md)).

Do **not** translate UGC or DB reference `NAME` fields; only chrome (buttons, flashes, menu, column headers, empty states, JS prompts).

Route registration shape:

```php
ModuleManager::registerRoute('/path/{id}', [
 'module' => 'myid',
 'methods' => ['GET', 'POST'],
 'permission' => 'myid.view', // or 'public' => true; optional 'capability' => 'SUPERADMIN_ACCESS'
 'handler' => static function (): void {
 require base_path('modules/myid/pages/foo.php');
 },
]);
```

Page ends with:

```php
View::render('foo', [/* vars */], 'layout', 'myid');
```

### Breadcrumbs

Breadcrumb trail rendered by the **layout** at the top of every authenticated page. Pages build items and pass them to `View::render` (or call `Breadcrumbs::set()`). Always start from system Home via `withHome()`:

```php
View::render('foo', [
    'title' => $title,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('myid.menu.list'), 'current' => true],
        // deeper levels when needed:
        // ['label' => $folderName, 'current' => true],
    ]),
    'breadcrumbs_aria' => t('myid.folder_aria'), // optional
], 'layout', 'myid');
```

Do **not** call `Breadcrumbs::render` inside module views — chrome owns placement. If `breadcrumbs` is omitted, layout auto-builds `Home / {best menu match} / {page title}` so every screen still has a path.

On an **exact menu list path**, layout automatically turns the leaf crumb into a link to the clean list URL whenever the query is non-empty (filters, pager, sort — ignoring `ret`, empty values, `page=1`). Modules do not opt in; omit query on the default list URL so the crumb stays plain text.

Item keys: `label` (required), `href` (optional), `current` (optional). Ancestors stay links.

## Improvements journal (`majorChanges`)

The advisor tab «Improvements» (`/advisor?tab=changes`) lists what changed in the system. Rule for every agent: **a version bump that changes what a user sees or can do (new screen, setting, flow, report, integration) adds one `majorChanges` entry to that module's `module.json` in the same commit.** Fixes, refactors, perf and mass patch bumps get none. Never delete old entries.

Wording is i18n like any UI chrome: `title` / `benefit` hold **keys**, texts go to `modules/<id>/lang/{ru,en,zh}.php` (all three locales, written for the end user — what it gives them, not the commit message):

```json
"majorChanges": [
  {"id": "meetings", "version": "1.1.0", "date": "2026-12-16", "path": "/calendar/meetings",
   "title": "calendar.change.meetings.title", "benefit": "calendar.change.meetings.benefit"}
]
```

```php
'calendar.change.meetings.title'   => 'Календарь: встречи сотрудников',
'calendar.change.meetings.benefit' => 'Встречи с приглашением и ответами живут рядом с записями.',
```

`id` is unique within the module; `date` is `YYYY-MM-DD` and mandatory (the commit date; entries without it are not shown and `module validate` fails); `path` (same-site, optional) opens the feature; `area` (optional) overrides the section derived from `catalog.categories` (`sales|clients|finance|team|platform|analytics`). New modules need no entry — they appear from `base_modules.installed_at`. Backfill old history: `php bin/changelog-from-git.php --since=YYYY-MM-DD` gives candidates, the agent writes the wording ([`docs/agents/advisor.md`](docs/agents/advisor.md)).

## Module maturity (alpha / beta / release)

FreeSaaS is an **open** system: source in the repo + an agent with tools. Unlike classical SaaS (hide internals, polish until the user cannot self-repair), an imperfect module can still have practical value early.

| Maturity | Meaning | Enable |
|----------|---------|--------|
| `alpha` | Experimental; expect instability | UI risk panel; agent/CLI needs `accept_risk` / `--accept-risk` |
| `beta` | Mostly usable; rough edges remain | same risk ack |
| `release` | Stability promised | normal enable |

**Agent note (alpha):** «Alpha — expect instability; be ready to diagnose and repair.»

**When an alpha/beta module fails**, do **not** stop at «HTTP 500, contact an administrator». Diagnose, repair locally when possible, then offer upstream. Example tone: «Module is experimental. Found a migration error after update. Fixed locally, tests pass. Create an issue/PR to the main repo?»

**Policy (also on `GET /agent/modules` as `maturity_policy`):**

- **Alpha/Beta:** agent may diagnose and propose a local fix. If the bug is in FreeSaaS code and reproducible — check existing issues; if no duplicate, create an issue. If the agent fixed it and tests pass — attach a patch/PR to the issue.
- **Release:** same process, but the bug gets **higher priority** because the stability promise was broken.

Declare `catalog.maturity` in `module.json`. Catalog UI badges + filter; list/inspect expose `maturity`, `requires_risk_ack`, `agent_note`.

## Auth

- Session name `freesaas`. Keys: `user_id`, `login`, `user_name`, `permissions`, `status_id`, `status_flags`.
- Route gate: `Auth::can('module.perm')` (superadmin always true).
- Menu visibility: `Auth::canSeeInMenu('module.perm')` — personal checkboxes even for superadmin (hide unused modules from the rail).
- Role flags from `base_admin_statuses`: `Auth::capability('FLAG_NAME')` (e.g. `CONTROL_ACCESS`, `SUPERADMIN_ACCESS`).
- Password: new writes use `password_hash` (argon2id/bcrypt). Legacy rows `sha1(md5(plain . salts.site))` still verify; rehash-on-login upgrades them. Never rotate `salts.site`. Lockout via `retries` + `locked_until`; unlock/login-link/logout-all: `php bin/freesaas.php user …`.
- Sessions: `Auth::check()` revalidates `enabled` / `auth_epoch` / permissions (throttled ~60s; always on POST and capability routes). Bump `auth_epoch` on password/role/enabled/permission changes. Idle: `session_idle_minutes` (default 120) only when remember is off; with remember, `session_remember_days` binds (sliding cookie, refreshed after `session_regenerate_id`). Never share one `session_cookie_domain` across two installs without distinct `session_name`.
- CSRF: `Router::dispatch()` calls `Csrf::enforce()` centrally for all non-exempt POST routes and injects the token into HTML forms automatically. Do **not** call `Csrf::requireValid()` (no such method) in module pages; use `Csrf::verify()` only for custom non-router checks, and `UsersRepository::listEnabledStaff()` returns lowercase keys (`id`, `login`, `name`).

## EventBus conventions

- `EventBus::emit($event, $payload)` returns mutated payload; listeners must `return $payload`.
- Prefer array payloads with clear keys; set `error` / `handled` / `html` / `redirect` as established by existing subscribers.
- Document events in `module.json` → `hooks.publish` / `hooks.subscribe`.
- Important existing events: `core.dashboard.catalog`, `core.dashboard.widgets`, `core.notices.collect`, `core.layout.gate` (layout chrome: `blocked`/`html`/`chrome`/`js_i18n` — no product keys in core), `core.news_item.*`, `comments.prepare_add`, `comments.form.*`, `comments.render_actions`, `comments.counts`, `core.auth.after_login`, `core.auth.before_logout`, `core.user_edit.*`, `core.bulk.check_item`, `core.settings.sections`, `core.settings.save`. Product module settings live on `/<id>/settings` (superadmin `capability`); sibling modules may extend via `<id>.settings.sections` / `.save` (e.g. `audio.settings.*`).

## Migrations

- Filename sorted lexicographically; basename without `.php` = migration id.
- Idempotent where possible; stop module on first error (`SchemaMigrator`).
- Run: `php bin/freesaas.php migrate run` (or `--module=id`); legacy: `php bin/schema-migrate.php` / `php bin/data-migrate.php`.
- Enabling a module via UI runs that module’s schema migrations first.
- **Legacy (oper) schema.** The old admin no longer shares the database, so "shared with legacy oper — keep uppercase columns" in older migration headers is history, not a constraint. Columns/tables that only the old admin used may be retired by a migration, provided no code references them (grep first) and nothing is lost silently: drop a column only when it holds no data (see `modules/core/migrations/032_drop_unused_user_columns.php`), otherwise move the data first. New code must not depend on legacy columns. An `INSERT` into a table that may still carry unknown `NOT NULL` columns without `DEFAULT` appends `Database::requiredColumnDefaults($table, $columns)` instead of guessing column names.
- **Cross-module purge/policy hooks live in a class, not inline.** A module that answers a platform hook with more than a line or two (for example `import.pseudo.purge.targets`) puts the code in `modules/<id>/lib/<Id>…Hooks.php` and registers it with one line next to its other `EventBus::on(...)` calls, never between `require_once` lines.

## Existing modules (do not reinvent)

| id | Role |
|----|------|
| `core` | Auth, home, users, statuses, news/tickets, settings, modules UI, migrate |
| `demo` | Public demo seed/provision (`php bin/freesaas.php demo …`); enable only with `app.demo_readonly=1` — thin guards stay in `app/DemoMode.php` |
| `comments` | Comment thread on news items; no own menu routes |
| `contracts` | Offers/contracts; depends on `core` + `comments` |
| `clients` | Client CRM (`base_clients`) + client statuses; login identity = phone |
| `acquisition` | Soft first-touch sources + inquiry/call journal (`base_promo_sources`, `base_calls`); hooks clients/ledger/orders/calendar; beta — [`docs/agents/acquisition.md`](docs/agents/acquisition.md) |
| `crm` | Sales CRM: companies, deals/leads + pipelines/stages, custom fields, notes (`base_crm_*`); requires `clients`; opt-in `/crm/contact-center` hub (`contact_center=1`, EventBus `crm.contact_center.tiles`) and deal-card docs placeholder (`docs_panel=1`); opt-in deal line items (`deal_products=1`, `base_crm_deal_products`), robots `/crm/robots` (`robots=1`, `base_crm_robots`), lead→sale convert on the deal card, mail «Create CRM lead» via `mail.inbox.message_actions`; alpha |
| `intake` | Webhook intake → client + lead deal with UTM (`base_intake_sources`, `base_intake_requests`): public `POST /intake/hook/{code}` (`X-Intake-Secret` or `?secret=`, no CSRF), journal `/intake`, sources `/intake/sources`, EventBus `intake.request.accepted`; requires `clients` + `crm`; alpha — [`docs/agents/intake.md`](docs/agents/intake.md) |
| `sales_sla` | Sales-control dashboard `/sales-sla` over CRM deals (no own tables): new deals, first-touch SLA (`sla_hours` in `cfg/modules/sales_sla.ini`), overdue activities, S/F conversion; `sales_sla.view` own / `sales_sla.team` all; requires `crm`, soft `acquisition`/`activity`; alpha — [`docs/agents/sales_sla.md`](docs/agents/sales_sla.md) |
| `configurator` | Needs configurator (no own tables; `base_crm_deals.configurator_json` + `base_site_hosts.configurator`): customer catalog built from the `configurator` block of every module.json (roles `feature`\|`option`\|`integration`\|`part`\|`base`\|`system`\|`hidden`, ultra-short `<id>.module.offer` / `.pitch`), industry presets, queues now/next/later/no with dependencies resolved by `ConfiguratorEngine`; site widget per host (switch in the host card, `/configurator`, marker `{{configurator}}`, `ConfiguratorWidget::html()`), request → `intake` lead with the picks; deal panel + scope page `/configurator/deals/{id}` with rollout plan and signed client link `/configurator/d/{token}`; `bin/check-configurator.php`; requires `clients`+`crm`, soft `sites`/`intake`; alpha — [`docs/agents/configurator.md`](docs/agents/configurator.md) |
| `bitrix` | Bitrix24 dual-run bridge (outbox / webhook; id map via `import` `base_import_id_map`) into `clients` + `crm`; alpha |
| `amocrm` | AmoCRM/Kommo dual-run bridge (id map via `import`) into `clients` + `crm`; alpha |
| `import` | Import hub: POS `/agent/pos/ingest`, tabular CSV/XLSX, batch journal + canonical `base_import_id_map`; soft clients/catalog/procedures/ledger; opt-in `[import] data_mode=pseudonymized` = **analytics-only** instance (minimised pseudonyms in the standard tables, direct client writers refused via `clients.write.guard`, exit = purge + re-import; not a CRM); alpha — [`docs/agents/import.md`](docs/agents/import.md) |
| `yclients` | YClients pull-only bridge: clients/staff + records→procedures via `import` (`base_yclients_sync_state`; id map in `base_import_id_map`); requires `clients`; soft `import`; beta — [`docs/agents/yclients.md`](docs/agents/yclients.md) |
| `onec` | 1C hub (read-only OData pull, `/onec`, `base_onec_connections` / `base_onec_sync_state` / `base_onec_runs`): configuration plugins (`type: onec`) declare a field allowlist (`class` + `pseudo`), the hub requests only that list, maps it and writes through `import` (`SOURCE=onec`, `TENANT`=connection code), so the pseudonymized data mode, id map, batch journal and purge apply unchanged; bounded runs with cursors (cron `onec.sync`, LongJob `onec.sync`), simulator transport for acceptance; rail group «Data & security»; requires `import`; alpha — [`docs/agents/onec.md`](docs/agents/onec.md), plugin guide [`docs/agents/onec-plugin.md`](docs/agents/onec-plugin.md) |
| `onec_bit_umc` | 1C plugin for the BIT.UMC medical configuration (patients, doctors, services, visits, payments, refunds); DRAFT field map not yet checked against a real base; requires `onec`; alpha — [`docs/agents/onec-plugin.md`](docs/agents/onec-plugin.md) |
| `onec_buh` | 1C plugin for 1C:Accounting (cash and bank documents into the ledger; expense cash orders on by default, bank/income off to avoid double counting); DRAFT; requires `onec`; alpha — [`docs/agents/onec-plugin.md`](docs/agents/onec-plugin.md) |
| `clientics` | Clientics dual-run bridge: clients, appointments, outbox (`base_clientics_*`); id map via `import`; optional `import_procedures`→procedures; requires `clients`; beta — [`docs/agents/clientics.md`](docs/agents/clientics.md) |
| `gcal` | Google Calendar sync of my-tasks (+ optional events/orders/availability); timed tasks + parallel; cross-instance mirrors; per-staff OAuth; `/agent/gcal/*`; beta — [`docs/agents/gcal.md`](docs/agents/gcal.md) |
| `units` | Units of measure (`base_units`) |
| `suppliers` | Suppliers (`base_suppliers`) |
| `cabinets` | Rooms (`base_cabinets`); used by stocks `ID_CABINET` and staff `skin` |
| `branches` | Multi-branch network locations (`base_branches`, `base_staff_branches`, `base_branch_products`): `ID_BRANCH = 0` shared/network vs `>0` branch across shifts, calendar, booking, sites, stocks, ledger, BI; rail switcher + `BRANCHES_ALL`; beta — [`docs/agents/branches.md`](docs/agents/branches.md) |
| `tables` | Massage tables (`base_tables`); optional — without it `ID_TABLE` defaults to `1` |
| `resources` | Shared bookable capacity (`base_resources*`); bind on catalog products; booking/calendar/procedures respect qty; alpha — [`docs/agents/resources.md`](docs/agents/resources.md) |
| `workweeks` | Day shifts (`base_workweeks`); menu under Team; embedded in calendar day |
| `catalog` | Categories, products, product relations; stock qty in `stocks`/`stickers` |
| `stocks` | Warehouses (`base_stocks`) + leftovers report |
| `stickers` | Receipt/writeoff acts + sticker ins/outs + writeoff service |
| `norms` | Default consumptions (`base_good_defaults`); embed on catalog product edit |
| `laundry` | Wash-cycle linen SoT (`base_laundry_*`): ship/accept by item type, inventory opening; ticket embed; disableable |
| `likespa` | Spa instance pack: flyer + promoter discounts (`/likespa/settings`), term scans, promoter bonus + dops on `/audio/calendar`; procedure restores + settlement (ACCOUNT=0); employee-as-client `/t` settle (`employee_settle_*`); optional legacy drop-in `/api_termy.php` `/api.php` `/api1c.php` (`legacy_api_enabled`); staff public profile; disableable. CMS moved to `sites`. |
| `sites` | Storefront + CMS: multi-host (`base_site_hosts`, `kind` storefront\|external), SEO, articles, promo, redirects, themes (`site.php`); shop/cart + booking wizard; agent diagnose `GET /sites/status` — [`docs/agents/sites.md`](docs/agents/sites.md); themes: [`docs/agents/themes.md`](docs/agents/themes.md) |
| `webanalytics` | Cookieless web analytics (`base_webanalytics_*`): daily aggregates for `base_site_hosts`, public collect, optional daily HLL uniques, local GeoIP upload; dashboard via BI; requires `sites`+`bi`; alpha — [`docs/agents/webanalytics.md`](docs/agents/webanalytics.md) |
| `booking` | Slot engine + advance order book (`base_orders`); UI `/booking/new` in Calendar rail (not event slot-click); alpha; agent `/booking/availability` `/booking/book` `/booking/orders` `/booking/cancel`; storefront `/cart` wizard when enabled — [`docs/agents/booking.md`](docs/agents/booking.md) |
| `client_mcp` | Public anonymous MCP `/mcp`, one server per storefront host (own switch, consent, tools, sessions; admin host → 404). Tool registry via EventBus `client_mcp.tools` + `ClientMcpContext`; built-in `business_info`, `identify_client`, booking tools (`create_booking` → `BookingBook` `source=mcp`, own bookings/cancel, `client_mcp.payment`). Server card per host; entry in sites `/.well-known/ai-catalog.json`; alpha — [`docs/agents/client-mcp.md`](docs/agents/client-mcp.md) |
| `terminals` | Device registry + bracelets + therm occupancy; live `/t` floor shell; 1C sale/bracelet + sync jobs (`cfg/modules/terminals.ini`); disableable — [`docs/agents/terminals.md`](docs/agents/terminals.md) |
| `staff_reports` | Staff quality day reports (traffic lights by position); rewards on `/audio/calendar`; generate via Re-® / `/staff-reports/generate` |
| `bi` | JSON-recipe BI **engine** (constructor `/bi/families`, legend `/bi/legend`); datasets/recipes/derive via EventBus from product modules; director `bi.manage`; share `/bi/s/{token}` — [`docs/agents/bi.md`](docs/agents/bi.md) |
| `procedures` | Procedure types + journal (`base_procedure_types`, `base_procedures`, `base_procedure_restores` schema); restore UI in optional spa instance pack |
| `orders` | Website orders (`base_orders`, shared with storefront); notice chips; `orders.for_day` for calendar |
| `polls` | Poll definitions tree (`base_polls`); universal; channels via EventBus |
| `poll_invites` | Poll invite instances + staff fill (`base_poll_invites`); requires `polls`; publish `poll_invites.*` for bots/site |
| `poll_speech` | Oral feedback channel: calendar «review asked» + fill invites from `audio_dicts` keys after Re-® (`audio_reports.day.analyzed`); requires `polls`+`poll_invites`; alpha — [`docs/agents/poll_speech.md`](docs/agents/poll_speech.md) |
| `calendar` | Day view + event CRUD (`base_events*`); requires `workweeks`; can create procedures from event; opt-in staff meetings (`KIND=meeting`, `base_event_attendees`, `/calendar/meetings`, `meetings_enabled=1`; gcal stays per-user OAuth) |
| `docs` | Document engine + medical cards (`base_doc_*`): versioned schema/template definitions, filled instances, frozen print, optional QR archive, fill templates (clinic/doctor), audio/LLM/bot autofill; URL prefix `/documents`; beta — [`docs/agents/docs.md`](docs/agents/docs.md) |
| `medcard_audio` | Staff bot: voice → ASR → LLM → visit medcard (no cabin analytics); soft `bots`; alpha — [`docs/agents/medcard-audio.md`](docs/agents/medcard-audio.md) |
| `egisz` | EGISZ/REMD prep: SEMD builders from medcards, SNILS/OID/ICD identity, outbox journal; IIS transport + UKEP later; alpha — [`docs/agents/egisz.md`](docs/agents/egisz.md) |
| `docs_tochka` | Bridge: docs invoice → Tochka Invoice API (`ManageInvoiceData`); journal `base_docs_tochka_invoices`; hard `docs`+`banks_tochka`; MCP/EDO not product path; alpha — [`docs/agents/docs-tochka.md`](docs/agents/docs-tochka.md) |
| `rates` | Specialist commission rates (`base_procent_history`) + month plans/norms/bonus tiers (`base_staff_plans`); requires `procedures` |
| `procents` | Read-only commission accrual report; requires `rates` + `procedures` + `workweeks` |
| `asr` | Voice queue + shared Whisper worker token (`/asr/voice-transcribe/*`); requires `core` only; soft `bots` |
| `audio` | Cabin records + badges + FileStorage; soft `workweeks`; badge USB loader = workers plugin `audioloader` ([`docs/agents/audioloader.md`](docs/agents/audioloader.md)) |
| `audio_dicts` | Dicts/keys/scripts/trash for recognition; requires `audio` |
| `audio_pipeline` | Cabin ingest/ASR/stem/collect jobs; requires `asr` + `audio` + `audio_dicts`; edge host [`docs/agents/workers.md`](docs/agents/workers.md) |
| `audio_diarize` | Cabin speaker diarization + voice profiles (WeSpeaker on edge); soft `audio_pipeline`; beta — same worker URLs `/audio/asr/diarize-*` |
| `audio_reports` | Records calendar + summary reports; requires `audio` + `audio_dicts` + `workweeks` |
| `llm` | OpenAI-compatible LLM client + token profiles UI (`cfg/modules/llm.ini`); spending per model/user with day and month limits (`LlmUsage`, `base_llm_usage`, `/llm/usage`); OAuth/MCP server with per-agent allowlist (`oauth_agents_allowed`, `OAuthAgentPolicy`, `/llm/oauth`); shared by studies/bots/agents |
| `websearch` | Internet search and page reading for the assistant (`websearch.search` / `websearch.open`, `base_web_pages` = own addresses + text for 7 days): all network work is done by the `web` plugin of an edge host, optional Yandex / Brave keys on `/websearch/settings`; a model opens only addresses from the user, search or opened pages; alpha — [`docs/agents/websearch.md`](docs/agents/websearch.md) |
| `factcheck` | Fact check of up to 5 statements against independent sites (`factcheck.check`, `/factcheck`, `base_fact_checks` per owner): the model marks sources and quotes, the server verifies quotes, groups dependent sources and decides the verdict; card in the chat via `assistant.block.render`; requires `websearch` + `llm`; alpha — [`docs/agents/factcheck.md`](docs/agents/factcheck.md) |
| `bots` | Telegram/Max transport + `base_telegram_sends` queue + `base_bot_links` identities + webhooks; **all bot credentials live here**: legacy `staff`/`client` + dedicated bots in the `BotRegistry` (`bot.<code>.<platform>.*`, webhook `/bots/webhook/<platform>/<code>`, `bots.purposes.collect`, queue `bot`/`purpose`) — other modules never hold a token, they declare a purpose; domain adapters via `BotPlugins` (`purpose`) / `bots.send` — [`docs/agents/bots.md`](docs/agents/bots.md) |
| `mail` | SMTP queue `base_mail_sends` + drafts/IMAP (`base_mail_drafts`/`accounts`/`messages`), `mail.send` / `mail.message.received`, cron drain+imap_poll, `/mail/drafts` `/mail/inbox` `/mail/settings`, `/agent/mail/*`; alpha — [`docs/agents/mail.md`](docs/agents/mail.md) |
| `social` | Editorial hub: materials → multilingual posts → account channels → outbox (`base_social_*`); drivers manual/Telegram/Max/sites/Instagram/Threads; video library + hashtags + policy; cron `social.outbox_tick`; `/social/*` `/agent/social/*`; soft `media`/`sites`/`bots`; alpha — [`docs/agents/social.md`](docs/agents/social.md) |
| `media` | Attachments + photo requirements (`base_media_*`); owner table+id ACL; resize/FTP; procedure panel; alpha — [`docs/agents/media.md`](docs/agents/media.md) |
| `notify` | Notification + confirmation rules (`base_notify_*`): JSON recipes, template library, visit compose, cascade telegram/max/sms, catalog/`notify.event`, journal, confirm tasks + `nt:` bot callbacks; soft `bots`/`mail`/`sms`/`calendar`; alpha — [`docs/agents/notify.md`](docs/agents/notify.md) |
| `sms` | SMS hub: queue `base_sms_sends`, drain/status, `/sms`; plugins `type=sms`; alpha — [`docs/agents/sms.md`](docs/agents/sms.md) |
| `sms_prostor` | SMS plugin Prostor-SMS JSON V2; requires `sms`; alpha |
| `sms_alfasms` | SMS plugin AlfaSMS (`push_msg`, token, IP allow-list); requires `sms`; alpha |
| `messages` | Personal message hub (`base_messages_*`): owner-only dialogs, contacts, outbox; `/messages`; alpha — [`docs/agents/messages.md`](docs/agents/messages.md) |
| `messages_max` | MAX channel for the messages hub; edge service `messages` on the Mac host, one window per account (`slot` on `/v1/messages/jobs`); requires `messages`; alpha |
| `messages_telegram` | Personal Telegram for the messages hub via TDLib; edge service `messages_telegram` port 18485, one session per account; requires `messages`; alpha |
| `messages_whatsapp` | Personal WhatsApp Web for the messages hub; edge service `messages_whatsapp` port 18486, one window per account; requires `messages`; alpha |
| `messages_instagram` | Personal Instagram Direct for the messages hub; edge service `messages_instagram` port 18487, one window per account; requires `messages`; alpha |
| `messages_sim` | Second in-process test channel for the messages hub; requires `messages`; alpha |
| `assistant` | In-system LLM assistant (chat for every staff user + bot; tools over `agent.ops`, confirm writes; `base_assistant_*`; separate chats and project folders when `memory` is on, switchable in the bot; voice questions when `asr` is connected; other FreeSaaS installations connected by address, `/assistant/connections`, `AssistantConnections`); requires `llm` — [`docs/agents/assistant.md`](docs/agents/assistant.md) |
| `memory` | Personal long-term memory (`base_mem_*`): chat storage, ChatGPT export import with files (LongJob `memory.import`), hybrid search, facts found by a model and overviews of the owner and projects built from them without manual approval (`MemOverview`, `MemRefresh`: LongJob and night cron `memory.refresh`), recall for the assistant; MCP tools `memory.history.find` / `memory.history.save` let an outside model add the current conversation to its stored copy, `memory.history.news` lets it read what was said here since (`MemSync`); strictly per-owner, no `SUPERADMIN_ACCESS` bypass; no own screens (UI is `/assistant`, `/assistant/import`, `/assistant/memory`); requires `llm` + `projects`, soft `assistant`/`media`/`security`; alpha |
| `assistant_groups` | Assistant in Max staff groups: mention → draft → manager confirm; requires `assistant` + `bots` — [`docs/agents/assistant-groups.md`](docs/agents/assistant-groups.md) |
| `audio_llm` | LLM studies (`base_records_llm_studies*`); cyclic templates + staff day-report spawn; requires `llm` + `audio` |
| `audio_phrases` | Stable phrase discovery from transcripts (daily N-grams), classifier, export to dicts/keys (`base_records_phrases*`); requires `audio` + `audio_dicts` + `audio_pipeline`; alpha — [`docs/agents/audio_phrases.md`](docs/agents/audio_phrases.md) |
| `audio_script_coach` | Day investigation → LLM proposals to enrich script dicts/keys (alpha; soft successor to `audio_phrases` for enrichment) |
| `payments` | Staff settlements (`base_payments`); contracts pay CTA; auto-DPS when `ledger` on |
| `bonuses` | Client loyalty ledger (`base_bonus_moves`) + event settle (allocate/apply); EventBus on calendar event edit |
| `certificates` | Gift certificates and abonements with a money ledger (`base_certificates`, `base_certificate_ledger`); calendar apply + storefront redeem; requires `clients` + `catalog` + `procedures` — [`docs/agents/certificates.md`](docs/agents/certificates.md) |
| `vacations` | Leave register (`base_vacations`) + self-service date wizard `/vacations/book` + sign workflow; Payroll rail; calendar «О:» marker |
| `ledger` | Accounts + move types + DPS (cash-flow moves) + transfers + reconciliations (`base_accounts*`) |
| `backups` | Scheduled DB+files → FTP/FTPS (`base_backup_runs`); CDC hourly incr (`base_backup_changes`); encrypt optional; restore wizard; warm standby — [`docs/agents/backups.md`](docs/agents/backups.md) [`docs/agents/standby.md`](docs/agents/standby.md) |
| `updates` | Self-update UI `/updates` + settings (`cfg/updates.ini`): core, private modules and themes; engine is `UpdateEngine` in `app/` — [`docs/agents/update.md`](docs/agents/update.md) |
| `recons` | Day board of account reconciliations (`tables: []`, uses ledger `base_account_reconciliations`); `/recons/day` |
| `remittances` | Agency/acquiring remittance agreements; parse DPS purpose; badges on `/ledger/moves`; expected via EventBus (likespa `spa_ops`); beta |
| `funds` | Fund tree + CAPUSE/REFUND movements + accumulating funding: accrual rules, DPS-type auto expenses, transfers, statement, overdraft (`base_funds*`, `base_fund_*`); `/agent/funds/*`; requires `ledger` — [`docs/agents/funds.md`](docs/agents/funds.md) |
| `budget` | Monthly budget: articles bound to ledger move types, plans as % / amount of target revenue per month and branch (`base_budget_*`), plan-vs-fact sheet, break-even, spend analytics + scenarios; income planning `/budget/income` (metric registry, specialist × service plan vs fact by month / weeks, autofill; `base_budget_income_*`; feeds `rates` plan sums via `budget.income.saved`); branch-aware (soft `branches`); hooks `budget.*` for overlay packs; `/agent/budget/*`; requires `ledger`; alpha — [`docs/agents/budget.md`](docs/agents/budget.md) |
| `planner` | Interactive planning `/planner` (`base_planner_models`): funnel, cash by direction, specialist load and budget funds on one model with sliders, locks and goal seek; three scenarios; draft does not touch the budget until apply writes `BudgetPlan` and the income plan; profiles `services` / `generic`; requires `core`+`ledger`+`budget`; alpha — [`docs/agents/planner.md`](docs/agents/planner.md) |
| `abcd` | Service matrix by volume share + contribution margin (norm materials + rates pay); `/abcd`, service drill-down, procedure edit/list hooks, soft budget sheet link; soft `norms`/`rates`/`stickers`; alpha — [`docs/agents/abcd.md`](docs/agents/abcd.md) |
| `finance` | Balance/ODDS + P&L cash\|accrual + by procedure_type directions (`OpiuEngine`); soft `funds` for FUND_MATRIX |
| `liquid_assets` | Liquid assets report + T-Invest accounts/sync (broker snapshots); requires `ledger`; soft `funds` for REVAL; disableable |
| `wellness` | Personal food / workout / weight / wellbeing diary (`base_fit_*`, `base_healths_*`); strictly per-author data, no `SUPERADMIN_ACCESS` bypass; soft `asr` + `bots` — [`docs/agents/wellness.md`](docs/agents/wellness.md) |
| `banks` | Bank **hub**: OAuth/file ingest → link `base_accounts`, sync statements into DPS; soft `llm` classify; providers are `type=bank` plugins ([`docs/agents/bank-plugin.md`](docs/agents/bank-plugin.md)); disableable |
| `banks_tochka` | Bank plugin `tochka` (OAuth/API); requires `banks` |
| `banks_alfa_ul` | Bank plugin `alfa_ul` (mTLS/OAuth UL); requires `banks` |
| `banks_alfa_fl` | Bank plugin `alfa_fl` (alpha/unverified); requires `banks` |
| `banks_tbank_ul` | Bank plugin `tbank_ul`; requires `banks` |
| `banks_tbank_fl` | Bank plugin `tbank_fl`; requires `banks` |
| `banks_sber_ul` | Bank plugin `sber_ul`; requires `banks` |
| `banks_sber_fl` | Bank plugin `sber_fl`; requires `banks` |
| `banks_1c_file` | File plugin `1c_client_bank` + `mail.inbound.route` 1С attachment path; requires `banks` |
| `banks_card_csv` | File plugin `card_csv` (was `psb_card`); requires `banks` |
| `banks_csv` | File plugin `bank_csv` (was `tochka_csv`); requires `banks` |
| `video` | Post/zone presence (N cams), schedule + optional cascade/ack, YOLO or RF-DETR+SigLIP2 via edge worker, BI embeds, dual-phase collect; soft `bots`/`notify`/`bi`/`video_label`; alpha — [`docs/agents/video.md`](docs/agents/video.md); edge host [`docs/agents/workers.md`](docs/agents/workers.md) |
| `video_label` | YOLO labeling projects + workspace; requires `video`; alpha — [`docs/agents/video-label.md`](docs/agents/video-label.md) |
| `client_portal` | Storefront client cabinet `/cabinet` + section EventBus + visibility settings; alpha — [`docs/agents/client_portal.md`](docs/agents/client_portal.md) |
| `acquiring` | Multi-provider online payments (`base_acquiring_*`); soft `orders`/`client_mcp`; alpha — [`docs/agents/acquiring.md`](docs/agents/acquiring.md) |
| `courses` | LMS programs + client/staff enrollments + protected media; soft portal/acquiring; alpha — [`docs/agents/courses.md`](docs/agents/courses.md) |
| `security` | Unified fact journal (`base_journal` + `base_journal_detail`, streams `security`\|`agent`\|`activity`): sign-ins/failures, policy changes, agent tool calls (`agent.tool.executed`), staff actions and eternal workday rollups (`base_activity_*`); AI egress control (`AiEgress`); personal-data classifier (`DataClass`); `/security` journal, `/security/workday`, `/security/settings`, `/security/data`, `/security/patterns`; audit and access live on `/advisor` tabs; alpha — [`docs/agents/security.md`](docs/agents/security.md), human docs [`docs/security/`](docs/security/) |
| `advisor` | Recommendations & health (`/advisor`, `base_advisor_state`): thin aggregator — every module (incl. `core`) reports items via EventBus `advisor.collect` / `advisor.deep_steps` (`why` + `risk` required); snooze 30d per user, hide instance-wide (`advisor.manage`, «I am sure»); platform `Health::run()` live; tabs for protection measures, security audit and access/exports via EventBus `advisor.hub`; recalc = LongJob `advisor.recalc` (AgentCoverage of enabled modules + module deep steps); tab «Improvements» = journal from `module.json` `majorChanges[]` (date mandatory) + new modules (`installed_at`), backfill `bin/changelog-from-git.php`; `module.json` `recommended` / `recommend_when` / `recommend_reason`; on by default, disableable; beta — [`docs/agents/advisor.md`](docs/agents/advisor.md) |
| `appearance` | Admin UI theme-packs (`/appearance`, packs under `modules/appearance/packs/` + `var/appearance/packs/`): CSS overlays on `core.css` (`data-theme-pack`); free per-user pack pick + chrome picker (pack × light/dark/system); upload/export/delete (except default); not storefront `themes/`; beta — [`docs/agents/appearance.md`](docs/agents/appearance.md) |
| `ai_employees` | Digital employees (`/ai-employees`, `base_ai_employees`, `base_ai_emp_*`): state cards (persona, instructions, memory, skills, KB, goals, task leases, approvals, journal) + hashed runtime tokens `fsae_*`; FreeSaaS stores state, external runtimes execute; manager actions (answer / cancel / resolve / emergency stop) + events + `AiEmpDigest`; alpha — [`docs/agents/ai-employees.md`](docs/agents/ai-employees.md) |
| `ai_employees_bot` | Manager bot for digital employees in Max/Telegram DM (`/ai-employees-bot`, `tables: []`): what they do now, tasks, journal, inbox (approve/reject, answer questions, uncertain-op retry/close), give a task, two-step cancel / emergency stop, pushes + daily digest; hard requires `ai_employees` + `bots`, uses the bot pinned to purpose `ai_employees` (staff bot otherwise); alpha — [`docs/agents/ai-employees-bot.md`](docs/agents/ai-employees-bot.md) |
| `projects` | Standalone project registry (`base_projects`, `base_project_members`): flat project list, personal owner-only projects, statuses, aliases, staff & optional AI employee members, `projects.card.sections` EventBus hook, MCP `agent.ops`; alpha — [`docs/agents/projects.md`](docs/agents/projects.md) |
| `timetrack` | Human & AI agent time tracking per project (`base_timetrack_*`): device-token ingest (`/agent/timetrack/ingest` from `workers/plugins/timetrack_cursor`), `Project: Work` classifier + folder rules, agent/subagent/human intervals, Inbox, summaries, MCP `agent.ops`, `projects.card.sections` widget; requires `projects`; alpha — [`docs/agents/timetrack.md`](docs/agents/timetrack.md) |
| `saby` | Saby (SBIS) polling (`base_saby_items`): service OAuth → assigned tasks, documents to sign, proactive SFR ELN notices, unread document messages aggregated as comments in one `core` ticket with view-mark reset and in-work/done status transitions; requires `core` + `comments`; alpha — [`docs/agents/saby.md`](docs/agents/saby.md) |
| `prodoctorov` | ProDoctorov / MedFlex integration (`base_prodoctorov_*`): doctor & service binding, storefront widgets (`ProdoctorovWidget`), schedule/price export (`BookingAvailability`), inbound booking/cancel webhook (`BookingBook` `source=prodoctorov`), stub/live transport; requires `clients`+`booking`+`catalog`+`workweeks`; alpha — [`docs/agents/prodoctorov.md`](docs/agents/prodoctorov.md) |
| `yandex_maps` | Yandex Maps / Yandex Business (`base_yandex_maps_*`): public YML feed + CSV price export, storefront UTM booking deep-links, reviews widget (`YandexMapsWidget`), stub/live Partner Booking API + inbound webhook (`BookingBook` `source=yandex_maps`); requires `catalog`+`booking`+`clients`; alpha — [`docs/agents/yandex-maps.md`](docs/agents/yandex-maps.md) |
| `twogis` | 2GIS / 2GIS Pro (`base_twogis_*`): public YML feed + CSV price export, storefront UTM booking deep-links, reviews widget (`TwogisWidget`), stub/live Partner Booking API + inbound webhook (`BookingBook` `source=twogis`); requires `catalog`+`booking`+`clients`; alpha — [`docs/agents/twogis.md`](docs/agents/twogis.md) |
| `napopravku` | NaPopravku RTA API integration (`base_napopravku_*`): doctor & service binding, daily catalog push, 10-min 30-day slot export (`BookingAvailability`), inbound appointment polling (`BookingBook` `source=napopravku`), stub/live transport; requires `clients`+`booking`+`catalog`+`workweeks`; alpha — [`docs/agents/napopravku.md`](docs/agents/napopravku.md) |
| `sberzdorovye` | SberZdorovye Partner API integration (`base_sberzdorovye_*`): doctor & service binding, token-gated pull JSON API (`/sberzdorovye/api/{action}` for clinics, doctors, services, slots, appointment create/cancel/status via `BookingAvailability` + `BookingBook` `source=sberzdorovye`), stub/live mode; requires `clients`+`booking`+`catalog`+`workweeks`; alpha — [`docs/agents/sberzdorovye.md`](docs/agents/sberzdorovye.md) |
| `yandex_direct` | Yandex Direct monthly ad spend (`base_yandex_direct_account`, `base_yandex_direct_month`): pasted API token (stored encrypted), Reports API pull (cron `yandex_direct.sync` daily) + manual form / CSV import; `/yandex-direct`; shared rail group `ads.menu.group`; requires `core`; alpha — [`docs/agents/yandex-direct.md`](docs/agents/yandex-direct.md) |
| `google_ads` | Google Ads monthly spend (`base_google_ads_account`, `base_google_ads_month`): Ads Script push — `POST /google-ads/ingest` (public route, `X-Google-Ads-Secret` from `cfg/modules/google_ads.ini` or agent token), script template on `/google-ads/settings`; shared rail group `ads.menu.group`; requires `core`; alpha — [`docs/agents/google-ads.md`](docs/agents/google-ads.md) |

Prefer extending these via hooks before forking page logic.

## Apache / paths

- `.htaccess` forces `/modules` into `index.php` (filesystem `modules/` would 403), **except** existing files under `modules/*/assets/` with extensions `css|js|png|jpe?g|gif|svg|webp|woff2?`.
- `app|cfg|bin|docs` are forbidden from the web.

## Testing / verify locally

- After schema or module changes: `php bin/smoke.php` (system + locale + module validate + health + `check-safe-html` / `check-csrf` / `check-password` / `check-session` / `check-bots-webhook`).
- Prefer CLI: `php bin/freesaas.php module validate <id>`, `health`, `locale validate`.
- Before PR (also in `.github/workflows/ci.yml`): `php -l` on changed PHP, `declare(strict_types=1)` on every first-party tracked PHP file (CI skips `*/vendor/*` and bundled libs like `*/phpqrcode/*`), `bin/check-i18n.php`, `bin/check-routes.php` (public-route allow-list; enable all modules in `cfg/config.ini` first), `bin/check-agent-coverage.php` (every `routes.pages` path / POST `action` keeps an `agent.ops` entry; frozen gaps in `docs/agents/agent-coverage-baseline.json` — new gap or removed op fails; after closing gaps run `--update-baseline`), `bin/check-docs-modules.php` (every module has a row in the «Existing modules» table below and every `tables[]` entry is in `docs/TABLE_MAP.md`), `bin/check-configurator.php` (every public module has a valid `configurator` block with short wording in three locales), plus the `bin/check-*.php` helpers above. CI runs the last two with `--strict`; without it, instance-pack modules absent from `modules-catalog.json` are skipped so smoke stays green on instances with private modules.
- Smoke the affected route in browser if UI changed.
- Keep StageTiming marks only if already used on that page path.
- Lifecycle: `module disable` leaves tables; `module uninstall --confirm` dumps **exclusively owned** `tables[]` then DROP (refused if `uninstall.strategy=leave_tables`). `tables[]` is ownership for DROP, not “tables used”; never list foreign tables you only ALTER. Code on disk remains; see agent-native-audit.

## Out of scope unless asked

- Re-introducing compatibility with the old admin (oper): the cutoff is done, nothing but FreeSaaS reads these tables.
- Composer frameworks, React SPA, new build tooling.
- Force-push, amend, or commits without explicit user request.
