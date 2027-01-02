# Advisor (`advisor`)

Platform module: recommendations and health on one page (`/advisor`) with three tabs: «Needs attention» (danger + warn, all platform checks), «Tips» (`tab=tips`, info items) and «Improvements» (`tab=changes`). On by default (`advisor=1` in `[modules]` of `cfg/config.example.ini`); disable on `/modules` if unwanted.

The advisor is a thin aggregator. It does **not** know the internals of other modules: every module (including `core`) reports its own items through the EventBus event `advisor.collect`.

Maturity: **beta**.

## Item contract (`advisor.collect`)

```php
EventBus::on('advisor.collect', static function ($payload) {
    $payload['items'][] = [
        'id'       => 'mymod.thing_missing',      // stable, [A-Za-z0-9_.:-], <=120
        'owner'    => 'mymod',                    // module id (groups the list, disabled owner = dropped)
        'severity' => 'warn',                     // danger | warn | info | ok
        'title'    => t('mymod.advisor.thing.title'),
        'detail'   => t('mymod.advisor.thing.detail'),
        'why'      => t('mymod.advisor.thing.why'),   // REQUIRED unless severity=ok
        'risk'     => t('mymod.advisor.thing.risk'),  // REQUIRED unless severity=ok
        'href'     => '/mymod/settings',          // same-site absolute path
        'action'   => [                           // optional owner-side fix (always POST)
            'path' => '/mymod/settings', 'label' => t('mymod.advisor.fix'),
            'confirm' => t('mymod.advisor.fix_confirm'), 'fields' => ['action' => 'fix'],
        ],
        'capability' => 'SUPERADMIN_ACCESS',      // optional role flag required to see the item
        'hideable'   => true,                     // default true for info/warn; forced false for danger/ok
    ];
    return $payload;                              // listeners MUST return the payload
});
```

Items without `why`/`risk` (except `ok`) are dropped and logged (`error_log('[advisor] ...')`).

Severity policy:

- `danger` (red) — only for broken things or data loss (last backup failed, missing encryption passphrase, theme missing).
- `warn` (yellow) — missing protection or basic setup.
- `info` — tips and optional modules.
- Agent / MCP items are at most `warn`.

## Snooze vs hide

- **Snooze** — 30 days, per user, no confirmation.
- **Hide** — instance-wide, needs `advisor.manage`, the «I am sure» checkbox (risk text is shown) and an optional note. `danger` items cannot be hidden; a hidden item that turns `danger` resurfaces. Hidden items live in the «Hidden (N)» block with restore.

State is stored in `base_advisor_state`.

## Platform health

`Health::run()` runs **live** on every `/advisor` open (`AdvisorHealth`), so the advisor and the health checks never disagree. Failing checks become items `health:<check>` (`fail` → danger, `degraded` → warn); `platform.cron_stale` / `platform.agent_token` are skipped because core reports them. Human wording comes from `advisor.health.check.<id>.title|why|risk` (generic fallback when absent) — add keys for checks that users will see. The full list of checks (all statuses, with search) is the collapsed «All checks» block on the «Needs attention» tab (`health_checks` in the JSON).

## Improvements journal («Improvements» tab, `/advisor?tab=changes`)

What changed in the system, by period (`period=7|30|month|all|custom` + `from`/`to`) and area (`area=sales|clients|finance|team|platform|analytics`). No tables, no cron, no snapshots. Sources:

1. `module.json` → `majorChanges[]` of **enabled** modules: `{id, version, date, title, benefit, path?, area?}`. `date` is `YYYY-MM-DD` and **mandatory** (entries without it are not shown; `module validate` errors). `title`/`benefit` are i18n keys (`<module>.change.<id>.title|benefit`, ru + en + zh), written for the user, not copied from a commit.
2. «New module» entries from `base_modules.installed_at` (the first request after the module code appeared on this instance; the initial install batch is skipped).

The section is derived from the module's catalog category (`catalog.categories`) unless the entry sets `area`.

**Rule:** a version bump that changes what a user sees or can do (new screen, setting, flow, report) adds one `majorChanges` entry in the same commit. Fixes, refactors and mass patch bumps do not. Entries are never deleted when the module moves on.

Backfill from git (candidates only, wording is human/agent-written):

```bash
php bin/changelog-from-git.php --since=2026-11-20 [--module=id] [--format=text] [--patch|--all]
```

writes `var/changelog/candidates.json`: per module and commit — version from→to, date, files touched, Russian UI strings added in `lang/ru.php`, signals (`new_module`, `named_in_subject`, `new_ru_strings`). Big multi-module commits are split per module; housekeeping commits and lang/css-only changes are skipped (`--all` shows them).

## Recalculation

No cron. Cheap provider checks and platform health run live on every `/advisor` open. The **Recalculate** button runs the LongJob `advisor.recalc` with steps:

1. `AgentCoverage` over **enabled modules only** (`coverage:gaps`, `coverage:no_ops`, `coverage:summary`);
2. module deep steps added through `advisor.deep_steps`:

```php
EventBus::on('advisor.deep_steps', static function ($payload) {
    $payload['steps'][] = ['id' => 'mymod.remote', 'label' => t('mymod.advisor.step'), 'run' => static fn(): array => [/* items */]];
    return $payload;
});
```

The result is written to `var/advisor/result.json`; a deep item whose owner module is now disabled is dropped.

## Providers shipped

| Module | Items |
|--------|-------|
| `core` | `agent_token`, `cron_stale`, unfinished `setup.steps`, alpha/beta enabled, `base_url`/HTTPS/timezone, >1 SUPERADMIN, `agent_allow_delete`, `demo_readonly`, PHP/disk, recommended modules that are off, new modules in the catalog (deep) |
| `updates` | repo empty (+ one-click `fill_default`), repo ok, stale check, available versions, conflicts, frozen modules, `db_backup_before_migrate`, private source without token; deep step: remote check of `core` |
| `backups` | disabled, no FTP, failed/never/stale backup, missing passphrase, no encryption, no standby, no CDC, no failure notices; deep step: `BackupDoctor` |
| `llm` | no profile, no OAuth/MCP agent connections |
| `assistant` | LLM profile not ready, staff bot not linked (per user) |
| `client_mcp` | no storefront host serves `/mcp` |
| `mail` / `bots` / `notify` | SMTP not configured, bot token missing, failed queues, no delivery channel, no rules |
| `sites` | `SitesDiagnose` issues, host without name |

## Recommended modules (`module.json`)

- `"recommended": true` — always recommended.
- `"recommend_when": ["bots|mail", "ledger"]` — recommended while all entries hold (`a|b` = any of).
- `"recommend_reason": "<id>.module.recommend_reason"` — i18n key with a one-line reason.

`/modules` shows a «Recommended» badge and highlights disabled recommended cards (link to `/modules/{id}/activate`); `core` also emits a `core.recommend:<id>` item. `module validate` checks the keys.

## Agent ops

| Op | Route | Permission |
|----|-------|------------|
| `advisor.list` | `GET /advisor` (JSON; `?tab=changes&period=&area=&from=&to=` adds `changes`, always `health_checks`) | `advisor.view` |
| `advisor.recalc` | `POST /advisor/longjob` (`job_start` / `job_tick` / `job_cancel`) | `advisor.view` |
| `advisor.snooze` | `POST /advisor/state` `action=snooze|unsnooze` | `advisor.view` |
| `advisor.hide` / `advisor.unhide` | `POST /advisor/state` `action=hide|unhide` (`confirm=1`) | `advisor.manage` |
| `advisor.token.list` | `GET /agent/advisor` (`agent_token`; no per-user filtering) | token |

## Related

- [`long-jobs.md`](long-jobs.md) — LongJob protocol used by recalc.
- [`agent-surfaces.md`](agent-surfaces.md) — Surface A (`/agent/*`) vs B (session).
