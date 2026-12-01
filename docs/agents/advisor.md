# Advisor (`advisor`)

Platform module: recommendations and health on one page (`/advisor`). On by default (`advisor=1` in `[modules]` of `cfg/config.example.ini`); disable on `/modules` if unwanted.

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

## Recalculation

No cron. Cheap provider checks run live on every `/advisor` open. The **Recalculate** button runs the LongJob `advisor.recalc` with steps:

1. `Health::run()` (items `health:<check>`; `platform.cron_stale` / `platform.agent_token` are skipped — core reports them);
2. `AgentCoverage` over **enabled modules only** (`coverage:gaps`, `coverage:no_ops`, `coverage:summary`);
3. module deep steps added through `advisor.deep_steps`:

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
| `advisor.list` | `GET /advisor` (JSON) | `advisor.view` |
| `advisor.recalc` | `POST /advisor/longjob` (`job_start` / `job_tick` / `job_cancel`) | `advisor.view` |
| `advisor.snooze` | `POST /advisor/state` `action=snooze|unsnooze` | `advisor.view` |
| `advisor.hide` / `advisor.unhide` | `POST /advisor/state` `action=hide|unhide` (`confirm=1`) | `advisor.manage` |
| `advisor.token.list` | `GET /agent/advisor` (`agent_token`; no per-user filtering) | token |

## Related

- [`long-jobs.md`](long-jobs.md) — LongJob protocol used by recalc.
- [`agent-surfaces.md`](agent-surfaces.md) — Surface A (`/agent/*`) vs B (session).
