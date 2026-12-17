# Security review guide

How to review a security fix in this repo: what to check, in which order, and which
failure shapes keep coming back. Read together with [`../../AGENTS.md`](../../AGENTS.md)
(hard rules) and [`agent-surfaces.md`](agent-surfaces.md) (who can reach what).

This guide exists because a set of privileged paths in this codebase can be reached
through routes whose own gate is weaker than the code behind it, and because no `bin/check-*`
script catches that class of bug. Human review is the only guard.

## Review order

1. **Read the audit finding, then the fix, then the call graph — not the diff alone.**
   A correct-looking guard can sit on a method that another page reaches directly.
2. **Trace every entry point to the changed method.** Grep for the method name across
   `app/`, `modules/<id>/pages/`, `modules/<id>/lib/*AgentOps.php`, `modules/<id>/bootstrap.php`.
   Ask for each: *what gate does the route have, and what is the first check inside?*
3. **Confirm fail-closed behaviour.** For every secret, token or config value the code
   reads, ask what happens when it is empty, missing, or malformed.
4. **Check the error path.** Denials must not leak whether a record exists, and must not
   echo exception messages to unauthenticated callers.
5. **Run the checks** (§ Verifying a fix) and require that failures are attributable.

## Recurring failure classes

These four account for most of the findings found in this codebase. Review for them explicitly.

### 1. Fail-open when a secret is empty

The classic shape:

```php
$password = (string)($cfg['password'] ?? '');
if ($password !== '') {              // ❌ empty secret ⇒ no verification at all
    // verify signature
}
return ['ok' => true];               // webhook accepted unauthenticated
```

The fix is to deny when the credential is absent and to report a distinct error
(`webhook_not_configured`, `1c_url` unset, …), so an operator sees misconfiguration as a
failure rather than as silent success.

**Review question:** *If the admin never configured this integration, does this endpoint
still accept writes from the internet?*

### 2. Gate declared in `module.json` but never registered

A route is only gated when `modules/<id>/bootstrap.php` registers it:

```php
ModuleManager::registerRoute('/path', ['permission' => '…', 'capability' => '…']);
```

`registerRoute()` is a plain `self::$routes[$path] = $def;` with **no default gate**. A route
that is registered without `permission`/`capability`/`public` is **login-only** — any
authenticated staff user, whatever their role. And every route listed in `module.json`
`routes.pages` as a bare string inherits exactly nothing.

The `module.json` `permission` field is **documentation and agent metadata**, not
enforcement. A `"permission": "SUPERADMIN_ACCESS"` in `module.json` that has no twin in
`bootstrap.php` is a bug, and it reads as safe during review.

**Review question:** *Can I point at the exact line in `bootstrap.php` that gates this path?*

### 3. Privileged library reachable from a weaker page

A library method may be gated, but its sibling in the same class may not be. When one page
calls `ModulesAdmin` (gated) and another calls `AgentOps::moduleSetEnabled()` (which reaches
`ModuleManager` directly), the second page is the actual entry point.

**Review question:** *Is the guard on the page, on the route, or on the library — and can I
reach this library from a page whose gate is weaker?*

### 4. Instance-wide token mistaken for per-user authorisation

`app.agent_token` authenticates an **instance**, not a person. Any `/agent/*` handler that
mutates state must additionally check the session role, or it becomes a write endpoint for
anyone holding the install token.

**Review question:** *Does this token prove who is acting, or only which instance is calling?*

## Where gates belong

| Layer | Mechanism | Use for |
|-------|-----------|---------|
| Route | `registerRoute($path, ['permission' => …, 'capability' => …, 'public' => true])` | The default. Every new route needs one of the three keys, chosen deliberately. |
| Page | First statements of `pages/*.php` | Secondary check when a page reuses a lib method, or when GET and POST need different strength. |
| Library | `Auth::capability('SUPERADMIN_ACCESS')`, `Auth::can($perm)` | Methods reachable from more than one entry point. This is the durable place. |
| CLI | `PHP_SAPI !== 'cli'` exemption | Only for operator tooling; never let the exemption leak into HTTP paths. |

`SUPERADMIN_ACCESS` is a **bypass** (`Auth::capability()` returns true for director-level and
the first admin). Do not invent new bypasses; prefer a named permission.

When you gate an action that has a UI button, **also update the affordance** — otherwise the
button stays visible and fails on click. `ModuleManager::status()` zeroes
`can_toggle`/`can_enable`/`can_disable` for this reason; `core/settings.php` passes
`canManageInstance` to the view. Hiding an input must not hide the surrounding form, or
unrelated fields (e.g. assistant-injected `extraHtml`) become unsavable.

## Outbound requests

Anything the instance fetches on a user's behalf is an SSRF and secret-leak surface.

- Validate with `SafeHttp::validateOutboundUrl($url, true)` before use. It performs **live
  DNS**, so call it only on a user-triggered save path — never in a getter, a default, or a
  test.
- **On-premise targets are opt-in, per field.** `validateOutboundUrl($url, true, true)` (and
  `SafeHttp::get(..., allowPrivate: true)`) lifts the public-IP rule so an operator can point
  `terminals.1c_url` / `llm` `api_base` at an RFC1918 or loopback host. It never lifts scheme
  (`https` only), userinfo, or the link-local / metadata denylist — `169.254.169.254`,
  `metadata.google.internal` and `*.internal` stay rejected. Pass the flag **only** where a
  human types the address on a settings form; anything influenced by untrusted input (bank
  URLs, update manifests, webhook callbacks) keeps the strict two-argument form.
- Follow redirects manually and re-validate **every hop**; drop `Authorization` as soon as
  the host changes.
- Keep TLS verification on: `CURLOPT_SSL_VERIFYPEER` true and `CURLOPT_SSL_VERIFYHOST => 2`.
  A self-signed LAN endpoint (`terminals.1c_ssl_verify`) is the one deliberate opt-out, and it
  must stay a config flag with a secure default — never a hardcoded `false`.
- For `provider=http` update sources, `sha256` is **mandatory**. GitHub/monorepo packages
  pin a commit `ref`, so `sha256` stays optional there.
- Archive extraction must reject `..` and absolute entries and assert containment before
  writing each file.

## Output and error handling

- Never render user/config text into an HTML sink without escaping; URL-valued settings that
  end up in `src`/`href` must be restricted to `http(s)`.
- Uncaught exceptions must not print file paths, SQL, or driver messages to a non-loopback
  client. Log with `error_log('[tag] …')` and show a generic i18n message
  (`core.error.generic_message`).
- Security headers live in `security_headers_send()`; HSTS is emitted only over HTTPS
  (`security_headers_is_https()`). There is no env-var switch — do not add one.

## Enumeration and throttling

Public flows (login, forgot-password) must respond identically for existing and unknown
accounts, and must be throttled by client IP. A diagnostic that resolves a phone or login to
a client record is an enumeration oracle: gate it at director level.

## Verifying a fix

```sh
php -l <each changed file>

cp cfg/config.example.ini cfg/config.ini      # most checks need it; it is gitignored
php bin/check-i18n.php --strict
php bin/check-routes.php --strict
php bin/check-safe-html.php --strict
php bin/check-safe-http.php --strict
php bin/check-csrf.php --strict
php bin/check-session.php --strict
php bin/check-password.php --strict
php bin/check-php-deprecated.php --strict
php bin/check-docs-modules.php --strict
php bin/check-agent-coverage.php --strict
php bin/check-service-access-parity.php --strict
php bin/module-validate.php <module>
rm cfg/config.ini
```

**Compare failures against a clean baseline** before blaming your change:

```sh
git archive HEAD | tar -x -C /tmp/baseline && cp cfg/config.ini /tmp/baseline/cfg/
```

Two failures are environmental and pre-existing, not regressions:

- `check-password` needs `PASSWORD_ARGON2ID`; on a PHP build without argon2 it dies in
  `Auth::dummyPasswordHash()` with "Bcrypt password must not contain null character".
- `check-http-perms` reports `/booking/new without session gated (got HTTP 404)` when the
  `booking` module is disabled on the generating instance.

`check-demo-mutations` **regenerates** `docs/demo-audit.md` as a side effect. Do not commit
that regenerated file unless the audit itself is the point of the change — `git checkout --
docs/demo-audit.md` after running it.

## i18n

Every user-visible string is `t()`-translated. `modules/<id>/lang/` requires `ru.php` and
`en.php`; `zh.php` only where the module already ships it. Adding a key to some locales and
not others fails `check-i18n.php --strict`. Reuse an existing key when one fits.

## Diff hygiene for security fixes

- Keep the fix and the refactor separate. A security PR that also reformats is unreviewable.
- Note deliberate behaviour changes in the PR description, especially:
  - operations that are now director-only (and the CLI exemption),
  - endpoints that now return `4xx` where they previously returned `200`,
  - migrations required before deploy.
- Additive migrations only; new columns go in `modules/<id>/migrations/`, guarded with
  `Database::tableExists()` so they are safe to re-run and safe on fresh installs.
- Never force-push, never amend a reviewed commit, never commit without an explicit request.
