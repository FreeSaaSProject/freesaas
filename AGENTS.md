# AGENTS.md — FreeSaaS

Instructions for coding agents working in this repository. Human guide: [`docs/GUIDE.md`](docs/GUIDE.md). Module inventory: [`docs/MODULES.md`](docs/MODULES.md). Table ownership: [`docs/TABLE_MAP.md`](docs/TABLE_MAP.md). Agent-native audit and platform/module requirements: [`docs/agent-native-audit.md`](docs/agent-native-audit.md). Operation runbooks: [`docs/agents/`](docs/agents/). Quick path: [`docs/agents/QUICKSTART.md`](docs/agents/QUICKSTART.md). Auth surfaces: [`docs/agents/agent-surfaces.md`](docs/agents/agent-surfaces.md).

**License / contributions:** AGPL-3.0-or-later ([`LICENSE`](LICENSE)); optional commercial terms ([`COMMERCIAL-LICENSE.md`](COMMERCIAL-LICENSE.md)). External PRs require a CLA — [`CONTRIBUTING.md`](CONTRIBUTING.md) / [`CLA.md`](CLA.md).

## Stack

- PHP 8.1+ (CI matrix 8.1 / 8.2 / 8.4) with `declare(strict_types=1);`, no Composer framework. Do not add 7.x-only workarounds; avoid functions deprecated in 8.5 (`bin/check-php-deprecated.php`).
- Front controllers: `index.php` (admin) / `site.php` (storefront) → `app/bootstrap.php` → `Router::dispatch()`. Role: `AppRuntime` + optional `module.json` `runtime` (`admin`\|`storefront`\|`both`).
- MySQL via PDO (`app/Database.php`). Platform config: `cfg/config.ini`; module settings: `cfg/modules/<id>.ini`.
- Modules under `modules/<id>/` with `module.json` + `bootstrap.php`.
- Agent/ops CLI: `php bin/freesaas.php` (see GUIDE CLI / `docs/agent-native-audit.md`). Platform verbs live in the binary; product commands register from the module bootstrap (`Cli::register`). First install: `bootstrap` or `POST /agent/bootstrap` ([`docs/agents/install.md`](docs/agents/install.md)). HTTP twin for shared hosting: `/agent/*` + `app.agent_token` ([`docs/agents/remote-api.md`](docs/agents/remote-api.md)). CLI twin of a registered Surface A op: `php bin/freesaas.php agent GET\|POST /agent/…`. Smoke: `php bin/smoke.php`.

## Hard rules (do not violate)

1. **Runtime SQL only against `base_*` tables** (and `information_schema` probes). Do not invent a second table-prefix family. Own tables go in the module’s `module.json` → `tables` and additive migrations.
2. **New tables / columns use `base_*`.** Prefer additive migrations (`CREATE IF NOT EXISTS`, `ALTER` with existence checks).
3. **Do not invent a second routing/DI layer.** Register routes in module `bootstrap.php` via `ModuleManager::registerRoute`. Use `View::render`, `EventBus`, existing repositories.
4. **Cross-module UI/behavior goes through EventBus**, not by hard-coupling pages of another module when a hook already exists (see `hooks` in each `module.json`).
5. **UI chrome via i18n (mandatory for every module):** use `t('module.key')` / `te()` / `tj()`; catalogs in `modules/<id>/lang/{ru,en,zh}.php` (and `app/lang/` for shared). New modules ship **ru + en + zh** from day one (platform locales). Omitting `zh.php` falls back to Russian for that module — do not rely on it for new work. Do not hardcode UI language in views/pages/`module.json` labels. English for code identifiers; short focused diffs; no drive-by refactors or unsolicited markdown docs. UGC and DB status `NAME` values are not translated. **Words people say or type** (confirm phrases, units, column titles, «other») are dictionary keys too: `<module>.words.<name>` = `a|b|stem*` in every locale, read with `I18n::words()` / `I18n::wordsRe()` across all languages — never a word list or a regex of one language in code; to recognise an own error message use `I18n::isText($message, $key)` (`bin/check-words.php`). Exceptions: fields of external formats (1C, banks, SBIS), transliteration and stemming tables, prompts, migrations. `agent.ops` texts are English only.
6. **Do not commit secrets** (`cfg/config.ini`, `cfg/modules/*.ini` with real passwords). Platform keys go in `config.example.ini`; product keys in `modules/<id>/config.example.ini` only.
7. **Do not disable or remove `core`.** Module enable/disable is via `Config::setModuleEnabled` / UI `/modules` / `[modules]` in ini.
8. **Do not hardcode product module UI/config into `app/` or core views.** Rail group weights: `ModuleManager::registerMenuGroup`. Module CSS/JS: `Assets::register`. Staff edit fields: `EventBus` `core.user_edit.sections` / `save` / `profile`. Role flags: `StatusesRepository::registerFieldGroup`. Module ini sections: `cfg/modules/<section>.ini` (not new blocks in `config.example.ini`). Shared `core.menu.group.*` weights only in `modules/core/bootstrap.php`. Product landing paths for those groups: `ModuleManager::registerMenuGroupHome`.
9. **Least privilege for staff roles.** `SUPERADMIN_ACCESS` is a bypass, not a permission set: it skips every `Auth::can()` check. Give it to the director / first admin only — never to product staff, and never copy it into a new role. Ordinary admin roles get explicit `permissions[]` on the user plus the flags they actually use (`CONTROL_ACCESS`, `EVT_ASSIGN`, `CAN_BE_ASSIGNED`, `SHOW_ADMINISTRATOR_DATA`, …). Screens gated with `'capability' => 'SUPERADMIN_ACCESS'` (module settings, statuses/roles, updates, OAuth/MCP) stay director-only by design. Staff pickers must use `UsersRepository::listEnabledStaff()` / `staffNamesIncluding()`; `listForCopy()` is only for copyFrom templates and intentionally hides `SUPERADMIN_ACCESS` roles. **Filter selectors on list pages** (`?user_id=`, `?manager_id=`, `?project_id=`, …) show only entities that actually appear in the visible dataset: collect DISTINCT ids with the same visibility and excluded rules as the list (ignore the other filters), then pass them to the owning helper — `UsersRepository::staffFilterOptions($ids, $selectedIdFromUrl)` for staff, `ProjectsRepository::filterOptions($ids, $selectedIdFromUrl)` for projects. Never feed `listEnabledStaff()` or `listProjects()` into a filter selector. Form selects (assignees, pickers in create/edit forms) keep the full list.
10. **One place for module versions (updates).** UpdateEngine reads only `modules/<id>/module.json` → `version` (platform = `modules/core/module.json`). Prefer `php bin/freesaas.php module bump <id>` (`--patch` default, or `--minor` / `--major` / `--set=x.y.z`). Do **not** edit root `VERSION` by hand (derived copy of core, synced by bump/release). Do not bump versions inside `modules-catalog.json` manually.
11. **Declare personal data in `module.json` → `data`.** Every product module lists columns of its tables that hold personal/health/biometric/financial/secret data (`data.tables`, `data.keys`, `data.ignore`) so the AI egress control and test-copy sanitizing know them; never hardcode country-specific patterns in code — text patterns go in the security module's JSON packs. After adding a column run `php bin/check-data-classes.php` (must report 0 unclassified).

## Request flow (mental model)

```
index.php → Config + Auth session → ModuleManager::discover + bootEnabled (hard requires first)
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
| Module CLI command | `Cli::register` in module `bootstrap.php` (`module`, `help`, `handler`). Platform verbs stay in `bin/freesaas.php`. Named command belongs to the module (`bots`, `news habits-reminders`). Surface A HTTP ops stay `AgentOps::registerModuleOp`; CLI twin for any registered op: `php bin/freesaas.php agent GET\|POST /agent/…`. Do not add product `case` branches to `bin/freesaas.php`. |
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
| Rail menu group order | Owning module: `ModuleManager::registerMenuGroup('myid.menu.group', 35)` in bootstrap (same key as `menu[].group`). Optional 3rd arg = section landing path (title click). Shared chrome groups (`core.menu.group.*`) only in `modules/core/bootstrap.php` (`core.menu.group.data_security` «Data & security» holds security, backups, `/db`, import, onec — set `menu[].group` to it, never re-register). A product module that owns the preferred landing sets it with `ModuleManager::registerMenuGroupHome` (payments → `/payments`, ledger → `/ledger/moves`, catalog → `/catalog`); if that module is off, the rail title falls back to the first visible item. Never append product keys to `app/ModuleManager.php`. Optional `menu[].when_config: "section.key"` hides the item unless that ini flag is truthy (opt-in features). Same translated group title merges into one rail section. Within a section, optional `menu[].kind`: `work` (default) → `crud` → `settings` (paths like `/module/settings` auto-`settings`), then `num`. The rail collapses every visible `kind=settings` item of a section into one «Settings» link; those screens appear as tabs (`ModuleManager::settingsTabsForPath`). Last group `core.menu.group.system` is «System», not «Settings». |
| Staff user edit fields | `EventBus::on('core.user_edit.sections'|'save'|'profile')` in owning module; do not add product checkboxes to `modules/core/views/user_edit.php`. |
| Role status flag groups | `StatusesRepository::registerFieldGroup([...])` in owning bootstrap (`when` = module id). Core keeps only `when=always` groups. |
| Module config / secrets | Live: `cfg/modules/<id>.ini` (gitignored). Example: `modules/<id>/config.example.ini`. Platform only in `cfg/config.ini` (`connect`/`app`/`salts`/`modules`). `Config::get/set` unchanged for callers. Credentials at rest: opt-in `[app] secrets_encrypt=1` (`app/Secrets.php`, key `cfg/secret.key`); a DB column holding a reversible credential is sealed only after its repository calls `Secrets::openDb/openRow` on read and `Secrets::protectDb` on write, then declare it in `module.json` → `data.sealed` ([`modules/security/docs/agent.md`](modules/security/docs/agent.md)). |

Layouts always live in `modules/core/views/` (`layout`, `layout_auth`, `error`).

## Module checklist (new module)

Create `modules/<id>/` with:

1. `module.json` — required keys: `id`, `name`, `version`, `type` (`product`), `requires` (at least `"core": ">=0.3.0"`), `permissions`, `menu` (if nav), `tables`, `hooks` (document emit/subscribe), `routes.pages` (list paths for humans; real routes are in bootstrap). Recommended: `description` (i18n key `{id}.module.description`), `catalog` (`categories[]` many-to-many / `maturity`=`alpha|beta|release` / `tags` / `screenshots` — allowlists in `app/ModuleCatalog.php`). Optional: `agent.ops` for product JSON ([`docs/agents/module-agent-api.md`](docs/agents/module-agent-api.md)). Optional `majorChanges[]` (`id`, `version`, `date` YYYY-MM-DD, `title`/`benefit` i18n keys `<id>.change.<key>.*`, `path?`, `area?`): add **one entry in the same commit** as every version bump that changes what a user sees or can do (new screen/setting/flow/report) — it feeds the advisor «Improvements» journal; fixes and mass patch bumps get none ([`modules/advisor/docs/agent.md`](modules/advisor/docs/agent.md)).
2. **i18n (required):** `lang/ru.php` + `lang/en.php` + `lang/zh.php` with all UI chrome strings. `module.json` `name`, `description`, `menu[].title|group`, and `permissions[].label` must be translation **keys** (e.g. `myid.menu.list`), not hardcoded language text. Also ship `{id}.module.summary` (when to enable / deps in words) for the modules catalog and agents. Views/pages/bootstrap/lib labels use `t()` / `te()` / `tj()` — never hardcode Russian, English, or Chinese UI copy.
3. `bootstrap.php` — `require_once` libs; `Assets::register` if CSS/JS; `ModuleManager::registerMenuGroup` if own rail group; `StatusesRepository::registerFieldGroup` if role flags; register routes; subscribe EventBus (incl. `core.user_edit.*` when adding staff fields).
4. Optional: `pages/`, `views/`, `lib/`, `migrations/`, `assets/{css,js}/`, `assets/catalog/` screenshots and `icon` files, `config.example.ini`.
5. Activate: UI `/modules/{id}/activate` or `module activate` (enable + grants + `setup.steps`; absent `[modules]` key = off). Copy module config example → `cfg/modules/<id>.ini` if the module needs ini settings. Declare `setup.steps` in `module.json` (may be `[]`).
6. New product module in the monorepo: put the runbook in `modules/<id>/docs/agent.md`, regenerate `docs/MODULES.md` (`php bin/build-modules-doc.php`) and the remote install index (`php bin/build-modules-catalog.php`, commit `modules-catalog.json` and `catalog/*.json`) so other instances can see it under **Modules → Available to install** (UpdateEngine).
7. **Customer offer (required for public modules):** add a `configurator` block to `module.json` — `role` (`feature`\|`option`\|`integration`\|`part`\|`base`\|`system`\|`hidden`) plus `area` / `of` / `group`, and for anything a customer can pick the keys `<id>.module.offer` (≤ 30 chars) and `<id>.module.pitch` (≤ 70 chars) in ru + en + zh: what the customer gets, not the module name. Dependencies are taken from `requires`. Private instance packs carry no block. Check: `php bin/check-configurator.php` ([`modules/configurator/docs/agent.md`](modules/configurator/docs/agent.md)).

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

`id` is unique within the module; `date` is `YYYY-MM-DD` and mandatory (the commit date; entries without it are not shown and `module validate` fails); `path` (same-site, optional) opens the feature; `area` (optional) overrides the section derived from `catalog.categories` (`sales|clients|finance|team|platform|analytics`). New modules need no entry — they appear from `base_modules.installed_at`. Backfill old history: `php bin/changelog-from-git.php --since=YYYY-MM-DD` gives candidates, the agent writes the wording ([`modules/advisor/docs/agent.md`](modules/advisor/docs/agent.md)).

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
- CSRF: `Router::dispatch()` calls `Csrf::enforce()` centrally for all non-exempt POST routes and injects the token into HTML forms automatically. Platform exemptions are only `/agent/*`, `/cron/tick`, `/cron/status`, and `/.well-known/*`. Product webhooks, workers, and OAuth machine endpoints set `'csrf' => false` on the route. Public mutating routes keep session CSRF unless they are machine endpoints. Do **not** call `Csrf::requireValid()` (no such method) in module pages; use `Csrf::verify()` only for custom non-router checks, and `UsersRepository::listEnabledStaff()` returns lowercase keys (`id`, `login`, `name`).
- Public allow-list: platform rows live in `bin/public-routes.php` (login, health, Surface A `/agent/*` for core/bootstrap/modules/db/update/secrets, `/cron/*`). Product public paths, including product `/agent/*`, go in `modules/<id>/public-routes.php`. `bin/check-routes.php` fails if the platform file lists a path whose first segment after `/agent/` is a module id.

## EventBus conventions

- `EventBus::emit($event, $payload)` returns mutated payload; listeners must `return $payload`.
- Prefer array payloads with clear keys; set `error` / `handled` / `html` / `redirect` as established by existing subscribers.
- Document events in `module.json` → `hooks.publish` / `hooks.subscribe`.
- Important existing events: `core.dashboard.catalog`, `core.dashboard.widgets`, `core.notices.collect`, `core.layout.gate` (layout chrome: `blocked`/`html`/`chrome`/`js_i18n` — no product keys in core), `core.news_item.*`, `comments.prepare_add`, `comments.form.*`, `comments.render_actions`, `comments.counts`, `core.auth.after_login`, `core.auth.before_logout`, `core.user_edit.*`, `core.bulk.check_item`, `core.settings.sections`, `core.settings.save`, `core.public_host.candidates`, `core.admin_host.candidates`, `disk.usage.roots`, `update.local.detect`, `update.local.import`, `update.local.export`. Product module settings live on `/<id>/settings` (superadmin `capability`); sibling modules may extend via `<id>.settings.sections` / `.save` (e.g. `audio.settings.*`).

## Migrations

- Filename sorted lexicographically; basename without `.php` = migration id.
- Idempotent where possible; stop module on first error (`SchemaMigrator`).
- Run: `php bin/freesaas.php migrate run` (or `--module=id`); legacy: `php bin/schema-migrate.php` / `php bin/data-migrate.php`.
- Enabling a module via UI runs that module’s schema migrations first.
- **Legacy (oper) schema.** The old admin no longer shares the database, so "shared with legacy oper — keep uppercase columns" in older migration headers is history, not a constraint. Columns/tables that only the old admin used may be retired by a migration, provided no code references them (grep first) and nothing is lost silently: drop a column only when it holds no data (see `modules/core/migrations/032_drop_unused_user_columns.php`), otherwise move the data first. New code must not depend on legacy columns. An `INSERT` into a table that may still carry unknown `NOT NULL` columns without `DEFAULT` appends `Database::requiredColumnDefaults($table, $columns)` instead of guessing column names.
- **Cross-module purge/policy hooks live in a class, not inline.** A module that answers a platform hook with more than a line or two (for example `import.pseudo.purge.targets`) puts the code in `modules/<id>/lib/<Id>…Hooks.php` and registers it with one line next to its other `EventBus::on(...)` calls, never between `require_once` lines.

## Existing modules (do not reinvent)

Do **not** invent a second module for a capability that already exists. Full inventory (one row per shipped module): [`docs/MODULES.md`](docs/MODULES.md). Table ownership and foreign `ALTER`/usage: [`docs/TABLE_MAP.md`](docs/TABLE_MAP.md). Machine list: `php bin/freesaas.php module list --format=json`. Prefer extending existing modules via hooks before forking page logic.

## Apache / paths

- `.htaccess` forces `/modules` into `index.php` (filesystem `modules/` would 403), **except** existing files under `modules/*/assets/` with extensions `css|js|png|jpe?g|gif|svg|webp|woff2?`. The same collision exists for `/catalog`: product UI goes to the front controller, existing `catalog/*.json` install shards stay static.
- `app|cfg|bin|docs` are forbidden from the web.

## Testing / verify locally

- After schema or module changes: `php bin/smoke.php` (system + locale + module validate + health + `check-safe-html` / `check-csrf` / `check-password` / `check-session` / `check-bots-webhook`).
- Prefer CLI: `php bin/freesaas.php module validate <id>`, `health`, `locale validate`.
- Before PR (also in `.github/workflows/ci.yml`): `php -l` on changed PHP, `declare(strict_types=1)` on every first-party tracked PHP file (CI skips `*/vendor/*` and bundled libs like `*/phpqrcode/*`), `bin/check-i18n.php`, `bin/check-routes.php` (platform allow-list in `bin/public-routes.php` plus `modules/<id>/public-routes.php`; enable all modules in `cfg/config.ini` first), `bin/check-agent-coverage.php` (every `routes.pages` path / POST `action` keeps an `agent.ops` entry; frozen gaps in `modules/<id>/agent-coverage-baseline.json` — new gap or removed op fails; after closing gaps run `--update-baseline`, optionally `--module=<id>`), `bin/check-docs-modules.php` (every on-disk module has `<id>.module.summary` and a generated [`docs/MODULES.md`](docs/MODULES.md) row; foreign `ALTER`/usage belongs in `uses_tables` and [`docs/TABLE_MAP.md`](docs/TABLE_MAP.md)), `bin/check-configurator.php` (every public module has a valid `configurator` block with short wording in three locales), plus the `bin/check-*.php` helpers above. CI runs docs/configurator with `--strict`; without it, private instance packs are skipped so smoke stays green. Checks that need a product module skip when that folder is absent.
- Smoke the affected route in browser if UI changed.
- Keep StageTiming marks only if already used on that page path.
- Lifecycle: `module disable` leaves the folder and tables; `module uninstall --confirm` dumps **exclusively owned** `tables[]` then DROP and removes `modules/<id>/` (refused if `uninstall.strategy=leave_tables`, and refused for `core` / `updates`). `tables[]` is ownership for DROP, not “tables used”; never list foreign tables you only ALTER. Disabled folders can be removed without DROP via `module prune-disabled --confirm`. See agent-native-audit.

## Out of scope unless asked

- Re-introducing compatibility with the old admin (oper): the cutoff is done, nothing but FreeSaaS reads these tables.
- Composer frameworks, React SPA, new build tooling.
- Force-push, amend, or commits without explicit user request.
