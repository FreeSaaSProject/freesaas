# Security module (`security`)

Unified fact journal (security, agent calls, staff actions), staff workday report, AI egress control and the personal-data classifier (field map + editable text patterns). Maturity: **alpha**.

All of it lives in `modules/security/`. `app/` and other modules only emit generic events (no-op without this module); they never reference security classes.

Human documents live in [`docs/security/`](../../../docs/security/): control matrix, responsibility matrix, hardening checklist, known limitations.

## Enable

```bash
php bin/freesaas.php module enable security --accept-risk --format=json
# Grant security.view to directors / security officers (not product staff).
```

Requires `core` only. Config: `cfg/modules/security.ini` `[security]` (all keys in `modules/security/config.example.ini`). Retention: `retention_days` (default 365), `agentlog_retention_days` (default 90), `raw_ttl_days` (default 90). Cron: `security.purge`, `security.activity_rollup`, `security.activity_prune`.

## Events

Subscribed by the module (publishers: `core`, `llm`, any module via `security.event`):

| Event | Emitted by |
|-------|-----------|
| `core.auth.after_login` / `before_logout` / `epoch_bumped` | `Auth` |
| `core.auth.login_failed` | `Auth::attemptStatus` |
| `core.agent.auth_failed` | `AgentAuth` token gate (`path`, throttled) |
| `core.config.changed` | `Config::set` |
| `core.module.toggled` | `Config::setModuleEnabled` |
| `core.module.validate` | `ModuleValidator` (the `data` section check) |
| `llm.request.guard` | `LlmClient::chat` / `chatStream` (egress decision before the HTTP call) |
| `llm.oauth.client_registered` / `llm.oauth.dcr_denied` | `/oauth/register` |
| `llm.oauth.client_denied` | `OAuthAgentPolicy::gate` (authorize, token, register, bearer) |
| `llm.oauth.refresh_reused` | `OAuthTokensRepository::refresh` (replay of an exchanged refresh token) |
| `llm.oauth.tool_denied` | `OAuthOpScope::onGuard` (tool call refused for an OAuth/MCP bearer) |
| `security.event` | any module reporting a fact |

## What is journaled

| Type | Severity |
|------|----------|
| `auth.login` / `auth.logout` | info |
| `auth.login_failed` | warn, alert on lockout (`login` only for real accounts, else `login_hash`) |
| `auth.sessions_revoked` | warn |
| `agent.auth_failed` / `agent.throttled` | warn / alert |
| `policy.changed` | warn (watched keys only: `SecurityListeners::WATCHED_CONFIG`) |
| `module.toggled` | info |
| `oauth.client_registered` / `oauth.dcr_denied` | info / warn |
| `oauth.refresh_reused` | info (retry within 10 s) / alert (late replay) |
| `oauth.tool_denied` | warn |
| `oauth.client_denied` | warn; alert when an already issued token of a now-forbidden agent is used (`stage=bearer`) |
| `ai.egress` | info (allowed/masked), warn (would_block), alert (blocked) |
| `import.data_mode_changed` | alert (switch to/from the pseudonymized data mode; `from`, `to` only) |
| `import.pseudo_write_blocked` | warn (a client write refused by the pseudonymized mode: `op` and the caller **module id** only) |
| `import.pseudo_key_rotated` | warn (`key_id`) |
| `export.db_dump` | warn (database dump download; `file`, `via` = ui\|agent\|signed, byte size, token or signature fingerprint — never the secret) |
| `db.dump_link` | warn (a signed dump URL was issued on click; the URL is not embedded in the `/db` page) |
| `db.dump` / `db.upload` / `db.delete_dump` / `db.fetch` / `db.repair` | info / alert / warn (database-hub operations; file name or table count only) |
| `db.restore.start` / `db.restore` / `db.restore.failed` | alert (restore intent, result, preserved journal tables) |
| `db.drop.start` / `db.drop` / `db.drop.denied` | alert (table drop; journal tables declared in `module.json` → `data.journal` are refused) |
| `export.xlsx` | info (BI/finance XLSX; `file`, `bytes`) |
| `export.audio` | info (voice record download; `bytes`) |
| `export.module_package` | info (module package; `module`) |
| `export.ai_employee` | warn for the connection pack (it carries a token), info for the bundle (`kind`, employee UID) |
| `onec.sync` / `onec.sync_failed` | info / warn (a non-idle 1C hub run: connection code, data mode, run kind, counts — never a record value; see [`onec.md`](../../onec/docs/agent.md)) |

Facts only: never message bodies, personal data, tokens or passwords; secret-looking keys are redacted. Agent tool calls (`agent.tool.executed`) and staff actions are other streams of the same journal (`/security?stream=agent` and `stream=activity`). Screens under `/security/*` are not recorded as staff actions.

Not journaled yet: per-record reads of personal data, edits of ini files by hand, CSV/other exports not listed above (a module that exports data emits `security.event` with `type` `export.<what>`).

Each security-stream row is also appended to `var/security/audit.log` (hash chain, key `var/security/audit.key`). After a restore, missing security rows inside the retention window are written back. Health check `security.audit_file` verifies the chain. A restore does not overwrite a journal table that already has rows (`data.journal`); an empty or missing table can still be filled from a dump (moving to a new instance). Someone with file access to the host can delete the audit file; the chain makes truncation visible only while the head file remains.

## Journal tables (`data.journal`)

```json
"data": { "journal": ["base_journal", "base_journal_detail", "base_activity_days", "base_activity_daily"] }
```

Owners declare append-only journals. `DbJournal` reads every module.json on disk.

## AI egress control

`[security] ai_egress_mode` = `off` (default) | `observe` | `enforce`. All LLM requests pass through `LlmClient`, so one check covers assistant, bots, audio, medcard and bank classification. Fail-closed in `enforce`, fail-open in `observe`. `[llm] profile_fallback=0` stops silent re-routing to another provider.

Three layers, strongest first:

1. **Destination rule** — `ai_egress_external=deny`: nothing leaves for a non-local, non-trusted destination, regardless of content. The only layer that cannot be evaded by rewording or another language.
2. **Field map** — `module.json` → `data` (see below). Values under declared keys are classified by key, also inside JSON strings (tool results).
3. **Text packs** — regex/term rules from JSON files; a safety net against accidental leaks, **not** against deliberate evasion.

`ai_egress_block_classes` (default `health,biometric,secret`) and `ai_egress_action` (`block`|`mask`) decide what happens when a class is found. Local destinations (loopback, LAN, `*.local`, `ai_egress_trusted_hosts`) are not restricted.

## Which agents may connect (OAuth/MCP)

The allowlist lives in module `llm` (it owns the OAuth server and `/llm/oauth`); security journals denials and shows the setting in the posture list. `[llm] oauth_agents_allowed` = `*` (default, every known agent) | `none` | comma list of profile ids (`chatgpt`, `claude`, `cursor`, `vscode`, …, `local_app` for loopback callbacks). The same gate runs on authorize, token/refresh, registration and every bearer request, so switching an agent off cuts its existing tokens at once; saving on `/llm/oauth` also revokes its grants. Manually created clients are governed by their own `enabled` flag. A new trusted vendor host/CIMD document in `OAuthServer` must get a profile in `OAuthAgentPolicy::profiles()` — `php bin/check-sec-agents.php` fails otherwise. Agent ops: `llm.oauth.clients` (`agents.profiles[]`), `llm.oauth.agents.save`.

## What a connected agent may do

An OAuth/MCP bearer inherits all rights of the staff user, including the `SUPERADMIN_ACCESS` bypass. Module `llm` narrows the tool catalog for bearer calls only (`OAuthOpScope`; tab «Access & protection» on `/llm/oauth`): `[llm] oauth_superadmin_ops=deny`, `oauth_deny_classes` (modules whose `module.json` → `data` declares the class; `core` is exempt), `oauth_deny_modules`, `oauth_deny_ops` (id or prefix ending in a dot). The filter hangs on two generic assistant hooks, `assistant.tools.catalog` (list) and `assistant.tool.guard` (call), so list and call cannot disagree. The same keys with the prefix `model_` (`model_deny_classes`, …; `scope=model`, second block of the tab) narrow the in-app assistant while its profile points to an external model (`LlmConfig::isExternal`, which asks `AiEgress::isLocalDestination`): hook `assistant.tools.model` filters what the model is offered. Refresh-token replay: `[llm] oauth_refresh_reuse=off|log|revoke` (default `log`; grace 10 s; `base_oauth_tokens.ROTATED_AT`). Agent op: `llm.oauth.access.save`; `llm.oauth.clients` returns `access`.

## Secrets at rest

`app/Secrets.php` (platform, works without the `security` module). Opt-in: `[app] secrets_encrypt=1` seals NEW credentials on save (`enc:v1:<key id>:<b64>`, XChaCha20-Poly1305, associated data `ini:section.key` / `db:table.column`). Reads always accept plaintext and envelopes; an envelope that cannot be opened reads as `''` and is listed in Health `platform.secrets` (never passed on as a token).

- Key: `cfg/secret.key` (0600, created on the first seal, excluded from `.gitignore`/docker/ftp-mirror/release/UpdateOverlay) or env `FREESAAS_SECRET_KEY` (base64, 32 bytes) / `FREESAAS_SECRET_KEY_FILE`.
- ini: `Config::get` returns plaintext transparently; `Config::set` keeps a sealed key sealed. Keys by name `token|secret|password|api_key|…` (`Secrets::looksSecretIniKey`); `connect`, `salts`, `modules` never.
- DB: a module declares `module.json` → `data.sealed` `{ "base_table": ["COLUMN"] }` only after its repository calls `Secrets::openDb/openRow` on read and `Secrets::protectDb` on write. Declared now: banks, gcal, mail (`IMAP_PASS`), liquid_assets (`TOKEN`).
- CLI: `php bin/freesaas.php secrets status` | `secrets seal|unseal [--apply]` (dry run by default; a row whose sealed form does not open back is never written; unreadable values are never overwritten).
- HTTP twin for hosting without a shell: `GET /agent/secrets` (status, counts only), `POST /agent/secrets/seal|unseal` (agent token; dry run unless `apply=1`). Same code as the CLI (`AgentOps::secrets`).
- Back the key up separately from the data. Restoring a backup brings its `secret.key`; `BackupRestore::mergeCfg` carries the local `agent_token`/`cron_token` over as plaintext.

## Update integrity

`app/Update/UpdateTrust.php` (platform, no dependency on the `security` module): ed25519-signed release manifest inside the update archive, checked before the overlay writes a file. `[updates] verify=off|warn|enforce` (default `warn`; `off` disables it on an instance). Trusted keys: `app/Update/trust/*.pub`, `trusted_keys`, `/updates/settings`, `POST /agent/update/trust`. Journal events `update.unverified`, `update.trust_changed` (only when `security` is on). Health `platform.update_trust`. Signing and recovery: [`update.md`](update.md#signatures-and-archive-limits-authenticity). Never add or invent a trusted key on the owner's behalf — the fingerprint must come from the author through a second channel.

## Pseudonymized data mode (analytics-only instance)

`[import] data_mode = pseudonymized` (module `import`, details in [`import.md`](../../import/docs/agent.md#data-mode-identified-default-or-pseudonymized-analytics-only)) makes the instance **analytics-only**: everything entering through `ImportApply` is minimised (allowlist + keyed HMAC pseudonyms) and lands in the **standard** tables (`base_clients`, `base_procedures`, ledger, staff). It is **not usable as a CRM**; whoever keeps clients in the client card must stay in `identified` mode.

- Client writes that are not pseudonyms are refused through the generic hook `clients.write.guard` (`clients` has no dependency on `import`).
- Returning to `identified` requires a **purge** (TRUNCATE where a table holds only such rows, chunked DELETE otherwise) and a re-import from the source system; the mode flips only after a clean-state check; unknown client-keyed tables block the exit.
- The key ring is `[import] pseudo_secret` (sealed under `[app] secrets_encrypt=1`; Advisor warns when it is plain). Key rotation breaks linkage between old and new data.
- This is **pseudonymization, not anonymization**; the key holder can test whether a known phone is present. Journal: `import.data_mode_changed`, `import.pseudo_write_blocked`, `import.pseudo_key_rotated` (facts only).
- Test: `php bin/check-sec-pseudo.php`.

## Declaring personal data in a module (`data`)

Every product module declares which of its columns hold personal data, so nobody forgets when changing a table:

```json
"data": {
  "tables": { "base_clients": { "phone": "personal", "email": "personal", "*": "personal" } },
  "keys":   { "diagnosis": "health" },
  "ignore": ["base_clients.created_at"]
}
```

Optional: `"classes": ["financial"]` marks the module as a whole (used to close its tools to external models), `"owner_only": true` says every row belongs to and is visible to its author only.

Classes: `personal`, `health`, `biometric`, `financial`, `secret`. Generic key names (`id`, `name`, `title`, …) are never classified by key alone. `php bin/freesaas.php module validate <id>` warns about suspicious columns of owned tables that are neither classified nor ignored; `php bin/check-data-classes.php` checks all modules (must report 0 unclassified). The map is shown on `/security/data`.

## Text pattern packs

Shipped: `modules/security/patterns/{generic,ru,en,zh}.json`. Instance packs: `var/security/patterns/*.json` (same pack id overrides the shipped one; `custom.json` is edited on `/security/patterns`, which also has a "test on a sample" form). Switch packs off with `[security] packs_disabled`.

Rule shape: regex without delimiters (the `u` flag is always on; flags `i`, `m`, `s`), or a term list (whole-word); `class`; optional `mask` token (personal/financial/secret only), `validator: "luhn"`, `weight: strong|weak` (weak markers need ≥2 distinct to report the class). Invalid, empty-matching or catastrophic regexes are skipped and listed in `errors()`.

Extension hooks: `ai.egress.check` (veto / add classes), `core.data.classify` (field-level classes).

## Audit, deployment profiles, assessment report

`/advisor?tab=audit` (`security.view`), CLI `php bin/freesaas.php security audit|report|profile …`. Reads settings, file modes, counts and platform health — never the content of any data — and returns `checks[] {id, area, status ok|warn|fail|info, message, fix, required}`, a summary and a verdict (`ok` | `attention` | `fail`).

- **Profiles** (`modules/security/profiles/*.json`, resolved by `SecurityProfiles`): `standard` (no policy, the default), `personal_data`, `healthcare` (extends `personal_data`), `isolated` (extends `healthcare`). A profile is a list of expected settings (`section`, `key`, `value`, `default`; `list:true` compares a comma list as a set; `op:ne` = "must not equal", an owner decision that is never auto-applied) plus `required_checks` (warnings about these become failures). A setting of a disabled module is skipped. Without `[security] profile` nothing changes.
- **Apply** is a dry run unless confirmed: CLI `security profile apply --profile=<id> [--apply]`, UI button / `POST /security/profile` (`SUPERADMIN_ACCESS`, `assistant:false`, `dry_run=1` previews). It writes only differing settings through `Config::set` (each is journaled as `policy.changed`), records `[security] profile` and journals `policy.profile_applied`. Re-applying is a no-op.
- **Report**: `security report [--profile=…] [--out=file.md]` or `/advisor?tab=audit&format=md` — Markdown for the IT department, with the limits of the audit spelled out. It is a configuration baseline, **not** a compliance statement for any law (healthcare included).
- Add a check by extending `SecurityAudit` (message/fix through `t()` keys `security.audit.*`); add a profile by dropping a JSON file; keep names in `profiles/*.json` `title`/`description` as i18n keys.
- **Advisor**: `SecurityAdvisor` reports a cheap live item when the applied profile has differing settings (`security.profile_drift`) and a deep step `security.audit` (runs on the advisor's recalculation) that summarises failures/warnings in one item. Both are director-only (`capability SUPERADMIN_ACCESS`).
- Test: `php bin/check-sec-audit.php`.

## Access and exports

`/advisor?tab=access` (`security.view`) answers "who and what can get in, and what left". Own section: agent token state (set / not set / short — never the value), number of director-bypass accounts, idle timeout. Other modules add sections through EventBus `security.access.collect` (payload `sections[]`; each `{id, owner, title, columns[], rows[][], note?}`, already translated; **metadata only — names, scopes, dates, never a token, hash or record**; keep it to ≤100 rows). Existing providers: `llm` (`LlmSecurityAccess`: OAuth/MCP clients and the allow-list), `ai_employees` (`AiEmpSecurityAccess`: runtime token prefixes, scopes, last use) and `onec` (`OnecHooks::onAccessCollect`: 1C connections — plugin, mode, data mode, whether a password is stored, never its value). Below the sections: counts of `export.*` journal events for the last `days` (default 30), each linking to `/security?type=export.…`. Agent op `security.access`.

## Tables

`base_journal` — `id`, `created_at`, `stream` (`security`\|`agent`\|`activity`), `actor` (`human`\|`agent`\|`agent_token`\|`system`), `user_id`, `type`, `severity`, `ok`, `uid`.
`base_journal_detail` — one row per journal id: security IP/subject/JSON; agent label, op, method, path, read/write, duration, error code, argument **names**; staff-action target, op, entity id, count, channel. Never card content or argument values.
`base_activity_targets`, `base_activity_days`, `base_activity_daily` — staff-action dictionary and eternal rollups. View `base_journal_activity` keeps the old `activity_log` columns for BI dataset `activity_log`.
Pack files live in `var/security/patterns/` (not DB).

Workday UI: `/security/workday`, `/security/workday/day`. Settings (director): `/security/settings`. Protection measures: `/advisor?tab=measures`.

## Agent ops

- `security.events` — `GET /security?date_from&date_to&stream&actor&severity&type&user_id` (`security.view`) → `items[]`, `total`, `summary_7d[]` (security-stream counts in the same date window; a bare visit defaults to the last 7 days), `retention_days`. Event type labels use `security.event.<type>`. The module that emits a type keeps that key in its own lang files; security keeps the types it records itself. Staff actions are reported by the owning module through EventBus `activity.record` (`module`, `entity`, `op`, `entity_id`). Delete and bulk lists are mapped by the owner on `activity.list_target`; card routes whose entity name is not the plural of the path are mapped on `activity.infer_target`. Entity captions `activity.entity.<entity>` live in the owner module catalog.
- `security.workday.summary` — `GET /security/workday` (`security.view`).
- `security.workday.day` — `GET /security/workday/day` (`security.view`).
- `security.settings.get` / `security.settings.save` — `/security/settings` (`SUPERADMIN_ACCESS`).
- `security.data.map` — `GET /security/data` (`security.view`): declared field map per module.
- `security.audit` — `GET /advisor?tab=audit&profile&format=md` (`security.view`) → `audit{checks[],summary,verdict}`, `profiles[]`, `profile_preview{changes[],manual[]}`.
- `security.access` — `GET /advisor?tab=access&days` (`security.view`) → `sections[]`, `exports[]`, `days`.
- `security.profile.apply` — `POST /security/profile` `profile`, `dry_run=1` (`SUPERADMIN_ACCESS`, not offered to the assistant).
- `security.patterns.list` / `.test` / `.save` — `/security/patterns` (`SUPERADMIN_ACCESS`); `test` is read-only (returns found classes and a masked preview, never stores the sample).

## Tests

`php bin/check-sec-egress.php` (egress), `php bin/check-sec-events.php` (journal, listeners), `php bin/check-sec-patterns.php` (packs, validators, safety of regexes), `php bin/check-sec-agents.php` (agent allowlist), `php bin/check-sec-opscope.php` (tool scope for bearers), `php bin/check-sec-secrets.php` (sealing: ini, DB, CLI sweep, health), `php bin/check-data-classes.php` (manifest coverage), `php bin/check-sec-analytics.php` (privacy-aware BI), `php bin/check-sec-pseudo.php` (pseudonymized data mode), `php bin/check-sec-audit.php` (profiles, audit, report). All run in `php bin/smoke.php`.
