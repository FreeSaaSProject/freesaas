# Security hardening pass — review checklist

Companion to [`security-review-guide.md`](security-review-guide.md) (the general review method).
This file is the per-finding checklist for the security hardening branch
(`security/fix-audit-findings`). Each item names the finding, the fix, and what a reviewer
must confirm — not just that the diff looks plausible.

Findings are labelled `C` (critical), `H` (high), `M` (medium), `L` (low).

## How to use this list

For each row: open the file, read the guard, then **trace one way to reach it without the
intended privilege**. If you cannot, and the check command passes, the item is done.

Behaviour changes a reviewer should expect (not regressions):

- Module enable / disable / migrate / activate is now **director-only** (`SUPERADMIN_ACCESS`)
  over HTTP; the CLI is exempt.
- Instance settings (`/settings`) are now **director-only** to save; fields are disabled for
  everyone else.
- `/agent/*` **write** ops now require a staff session in addition to the agent token.
- Unconfigured webhooks (`acquiring`, `likespa`) now **reject** instead of accepting.
- `provider=http` update sources now **require** `sha256`.
- Client-portal password reset is throttled and enforces the 8-character floor.

---

## Critical

### C1 — Payment webhooks accepted unauthenticated notifications

**Problem.** `TBankProvider` and `YooKassaProvider` verified signatures only when a secret
was configured; with an empty secret both fell through to `ok`, so any caller could mark a
payment `succeeded`. The amount in the notification was never compared to the stored amount.

**Fix.**

| File | Change |
|------|--------|
| `modules/acquiring/lib/Providers/TBankProvider.php` | Empty password ⇒ `webhook_not_configured`; token check unconditional, `hash_equals`. |
| `modules/acquiring/lib/Providers/YooKassaProvider.php` | Empty `secret_key`/`shop_id` ⇒ `webhook_not_configured`; HTTP Basic check unconditional. |
| `modules/acquiring/lib/Acquiring.php` | `succeeded` with a mismatched amount ⇒ `amount_mismatch`, no settle. |
| `modules/acquiring/pages/webhook.php` | Non-OK result ⇒ HTTP 400 (was 200). |

**Reviewer must confirm.**

- Both providers deny before any state change when a credential is blank.
- `amountMatches()` treats an **absent** amount or a non-positive stored amount as a match —
  deliberate, because some providers omit the amount on their notifications. Confirm this is
  an acceptable residual risk and that it is documented.
- The `hash_equals` arguments are the *expected* value first.
- HTTP 400 on failure does not break a provider that retries (it should not: a rejected
  notification legitimately needs a retry).

```sh
php bin/module-validate.php acquiring
grep -n "webhook_not_configured" -r modules/acquiring
```

### C2 — Likespa legacy API open when the key is empty

**Problem.** With `legacy_api_enabled` on and `legacy_api_key` unset, `assertKey()` returned
success, exposing the legacy `/api*.php` endpoints to anyone.

**Fix.** When the private LikeSpa pack is installed, `modules/likespa/lib/LikespaLegacyApi.php` `assertKey()` denies a blank key with a
401 and logs `[likespa]`; comparison uses `hash_equals` across header, `api_key` and `key`.
The empty-key state is surfaced in settings (`likespa.settings.legacy_api_key_empty`,
ru/en) and documented in that pack’s `docs/agent.md`.

**Reviewer must confirm.**

- All three key sources (`HTTP_X_LIKESPA_API_KEY`, `$_GET['api_key']`, `$_GET['key']`) go
  through `hash_equals` — no loose comparison survives.
- `assertAllowedIp()` still runs first.
- An instance that legitimately relied on an open legacy API now gets a clear error, and the
  settings page explains why.

---

## High

### H1 — Agent ops bypassed the session role

**Problem.** `AgentOps::dispatchModuleOp()` trusted `app.agent_token` alone. The token
identifies an *instance*, not a person, so any token holder could run write ops.

**Fix.** `app/AgentOps.php` — before dispatching, a non-`GET` op without `Auth::check()`
returns `401 staff session required`. Guarded by `class_exists('Auth', false)` so CLI and
bootstrap paths keep working.

**Reviewer must confirm.**

- Read-only (`GET`) ops still work token-only, which is what remote tooling depends on.
- The guard runs **before** `$row['handler']()`, not inside individual handlers.
- Modules whose ops are invoked from CLI do not now fail — check for
  `dispatchModuleOp` callers that run without a session.

### H2 — Module enable/disable reachable by any staff user

**Problem.** `ModulesAdmin::enable|disable|migrate` and the agent twins
(`moduleSetEnabled`, `moduleActivateSnapshot`, `moduleActivateApply`) had no capability
check, so a non-director could switch modules on and off.

**Fix.** `SUPERADMIN_ACCESS` required in `ModulesAdmin` (3 actions) and `AgentOps` (3
methods, `PHP_SAPI !== 'cli'` exemption); `modules/core/pages/modules_activate.php` returns
403; `ModuleManager::status()` reports `can_toggle`/`can_enable`/`can_disable` as false so the
UI does not offer a button that would fail.

**Reviewer must confirm.**

- The UI affordance and the guard agree — a non-director sees no toggle *and* the POST is
  rejected.
- `can_uninstall` was deliberately left on its own conditions.
- CLI still works: `php bin/freesaas.php module enable <id>`.

### H3 — A route listed in `module.json` was never gated in `bootstrap.php`

**Problem.** `module.json` `permission` is descriptive; only
`ModuleManager::registerRoute()` in `bootstrap.php` enforces. `/db/schema/longjob` in
`modules/core/bootstrap.php` carried no capability.

**Fix.** `'capability' => 'SUPERADMIN_ACCESS'` added at the registration site.

**Reviewer must confirm.** Every path in this branch's touched modules that *claims*
`SUPERADMIN_ACCESS` in `module.json` has a matching registration in `bootstrap.php` — grep
both and compare. Note that `check-routes.php` validates the public allow-list, not this.

### H4 — Instance settings writable by any staff user

**Problem.** `modules/core/pages/settings.php` saved `timezone`, `currency`, `base_url`,
`robot_id`, `company`, logo, `agent_allow_delete` and the agent token for any logged-in
user.

**Fix.** Three-way POST dispatch: `agent_token_generate` always director-only;
non-director ⇒ `RuntimeException(t('core.settings.err.superadmin'))`; writes gated. The view
receives `canManageInstance` and disables the fields, but keeps the Save button whenever
`extraHtml` is non-empty so assistant-injected fields remain submittable.

**Reviewer must confirm.**

- The `extraHtml` Save-button condition still renders the form correctly for other modules.
- `core.settings.save` subscribers (`assistant`) still work under their own gate.
- New i18n keys exist in ru/en/zh.

### H5 — AI employees could be created with a director role

**Problem.** Nothing stopped an AI employee from being bound to a `SUPERADMIN_ACCESS`
account, which would grant it the bypass.

**Fix.** `AiEmpEmployees::find()` selects the user's status ids; `hasSuperadminStatus()`
rejects such users in `create()` (`superadmin_role_forbidden`, 403) and filters
`eligibleUsers()`; `AiEmpBearer::onValidate()` denies a token whose user gained the role
after issuance.

**Reviewer must confirm.**

- Both the creation path **and** the token-validation path check, so a role granted later is
  caught.
- `find()` genuinely selects `u.ID_STATUS`/`ID_STATUS2` — the check is useless without it.

### H6 — Update engine followed redirects to internal hosts and leaked the token

**Problem.** `UpdateGithub` followed redirects blindly (SSRF to `169.254.169.254`, internal
services), sent `Authorization: Bearer` across hosts, and accepted an HTTP manifest without a
checksum. `UpdateOverlay::extractZip()` allowed zip-slip.

**Fix.**

- `app/Update/UpdateGithub.php`: one `requestWithRedirects()` for both GET and download —
  max 6 hops, `SafeHttp::validateOutboundUrl()` on **every** hop, Bearer only while the host
  is unchanged, `CURLOPT_RESOLVE` pinned to the validated IP.
- `resolveHttpMeta()` requires a 64-hex `sha256`.
- `app/Update/UpdateApply.php`: `hash_equals` for the optional-sha compare; `provider=http`
  without a sha throws. `UpdateConfig::saveExternalSource()` validates the manifest URL at
  save time so the operator learns immediately.
- `app/Update/UpdateOverlay.php`: `assertInside()` rejects `..`, absolute and `C:\` entries
  before each write.

**Reviewer must confirm.**

- `copyOne()` is intentionally **not** contained — it is shared with
  `UpdateConflicts::restore()`, `UpdateRollback::restore()` and parked restore, where the
  root differs from `base_path()`. Do not "fix" it.
- A redirect to a different host drops the token.
- `provider=http` requires `sha256` in **both** save and apply (defence in depth).
- The `sha256` requirement does not break GitHub/monorepo packages, which pin a commit `ref`.

```sh
php bin/check-safe-http.php --strict
php bin/module-validate.php updates
```

### H7 — Client portal: plaintext passwords, unbounded reset, enumeration

**Problem.** `base_clients.password` stored a plaintext portal password; password reset had
no throttle and no length floor; `diagnose()` resolved a phone to a client record for any
caller.

**Fix.**

- `ClientPortalAuth`: argon2id/bcrypt `hashPassword()`/`verifyPassword()` with a legacy
  plaintext fallback, plus IP throttling (`THROTTLE_MAX = 20` / 15 min).
- `ClientsRepository::hashClientPassword()` — no plaintext portal password is persisted.
- `clients/migrations/008_widen_password.php` — `VARCHAR(64)` → `VARCHAR(255)`.
- `ClientPortalPasswordReset`: reset token claimed atomically before the password is written;
  token length ≥ 16; new password ≥ `Auth::PASSWORD_MIN`; `start()` throttled; `diagnose()`
  phone lookup director-only.

**Reviewer must confirm.**

- **Migration 008 runs before** any argon2id hash is written. On a fresh install
  `008` sees a missing table and exits cleanly; on an old install it widens the column.
  Verify the `information_schema` probe path and that re-running is safe.
- `verifyPassword()` still accepts pre-existing plaintext rows, and a successful login
  upgrades the hash.
- The token-claim `UPDATE … WHERE DT_USED = 0` is followed by a `rowCount() !== 1` check, so a
  raced second request cannot consume the same token.
- `start()` returns the identical response for known and unknown phones.
- The throttle is shared with login, so neither path resets the other's counter unfairly.

```sh
php bin/module-validate.php clients
php bin/module-validate.php client_portal
php bin/check-password.php --strict
```

---

## Medium

| # | Finding | Fix | Reviewer must confirm |
|---|---------|-----|-----------------------|
| M1 | Bank/provider URLs configurable to internal hosts | `BanksConfig::saveFromPost()` validates `*_auth_base`, `*_api_base`, `*_token_url`, `*_base_url` via `SafeHttp` | The suffix regex neither misses a real URL key nor catches a non-URL one; `banks.settings.err_url` exists in ru/en/zh |
| M2 | 1C URL unvalidated, TLS verification off | `TerminalsConfig::saveFromPost()` validates `1c_url` with the LAN escape hatch (`validateOutboundUrl($url, true, true)`) so an on-premise 1C works; `OnecClient` sets `SSL_VERIFYPEER => $verifySsl`, `SSL_VERIFYHOST => $verifySsl ? 2 : 0`, where `$verifySsl` comes from `1c_ssl_verify` and defaults to **on** | Metadata/link-local are still rejected even with the hatch; the `1c_ssl_verify` checkbox is opt-out only, and the ini example documents it; `terminals.settings.err_1c_url` exists in ru/en/zh |
| M3 | LLM `api_base` could target an internal endpoint | `LlmConfig::saveProfile()` validates before `normalizeProfile()`, with the LAN hatch so a local Ollama/vLLM server is usable | Validation is on the **save** path only (live DNS), not in getters/defaults; the hatch does not admit `169.254.169.254` or `*.internal` |
| M4 | Audio playback base and worker token exposed to any staff user | `modules/audio/pages/settings.php` — token shown only with `SUPERADMIN_ACCESS`; playback base must match `#^https?://#i` | The error is a translated `InvalidArgumentException`; `audio.settings.err_playback_url` exists in ru/en/zh |
| M5 | Bank setup wizard (agent ops) reachable with a weaker gate | `BanksAgentOps::setupGet()`/`setupAction()` return 403 without `SUPERADMIN_ACCESS`; `module.json` metadata updated to match | `banks.jobs.sync` stays `"permission": "public"` — it is a legitimate worker webhook; do not change it |
| M6 | Exception messages and paths rendered to visitors | `index.php` / `site.php`: `display_errors=0`, `log_errors=1`, details only for `127.0.0.1`/`::1`, generic `core.error.generic_message` otherwise | The loopback check reads `REMOTE_ADDR`, which a proxy can fake only if the app is behind one that rewrites it — confirm the deployment assumption |
| M7 | Missing hardening headers | `app/helpers.php` `security_headers_send()`: `X-Frame-Options`, `Permissions-Policy`, HSTS-over-HTTPS via `security_headers_is_https()` | CSP stays **Report-Only**; no env-var switch was added; HSTS is not sent over plain HTTP |
| M8 | Password-policy floor not applied to portal passwords | `Auth::PASSWORD_MIN` enforced in reset `consume()` | Error key `client_portal.reset.err_password_short` exists in ru/en/zh and states the number |
| M9 | Client enumeration through password-reset diagnostics | `diagnose()` phone lookup gated to `SUPERADMIN_ACCESS` | Unknown-phone behaviour unchanged for the ordinary caller |

## Low

C1/C2-adjacent hardening folded into the items above rather than filed separately: legacy
`sha1(md5(...))` verification retained (never rotate `salts.site`), `hash_equals` used for all
token comparisons, and the `likespa` legacy key documented in its example ini.

---

## Verification before requesting review

```sh
git diff --name-only | grep '\.php$' | xargs -n1 php -l

cp cfg/config.example.ini cfg/config.ini
for c in i18n routes safe-html safe-http csrf session php-deprecated docs-modules agent-coverage service-access-parity; do
  php bin/check-$c.php --strict || echo "FAILED: $c"
done
rm cfg/config.ini
```

Two failures are pre-existing and environmental, not caused by this branch:

- `check-password` — needs `PASSWORD_ARGON2ID`; a build without argon2 dies inside
  `Auth::dummyPasswordHash()`. Reproduces on a pristine `HEAD` checkout.
- `check-http-perms` — `/booking/new without session gated (got HTTP 404)` when the `booking`
  module is disabled on the generating instance. Identical on `HEAD`.

`check-demo-mutations` rewrites `docs/demo-audit.md` as a side effect; revert that file unless
the audit is the point of the change.

## Reviewer's summary question

For every changed file ask: **"what is the first line that stops an unauthorised caller, and
what is the shortest path from an HTTP request to this code?"** If those two answers do not
meet, the finding is not closed.

For the M1–M3 outbound-URL fixes, ask one more: **"does this call site let someone who is *not*
the operator choose the host?"** If yes, it must use the strict two-argument
`validateOutboundUrl()` — the LAN hatch is only for addresses an administrator types into a
settings form.
