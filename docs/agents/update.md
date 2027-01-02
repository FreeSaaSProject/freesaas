# Self-update (core + modules)

Product module `updates`: instances pull code over HTTPS (optional token) without git CLI. Facade: [`app/UpdateEngine.php`](../../app/UpdateEngine.php). Implementation: [`app/Update/`](../../app/Update/) (`UpdateApply`, `UpdateRollback`, `UpdateOverlay`, …).

## Human UI

- `/updates` — local/remote package versions, last check, available count
- `/updates/settings` — repo / channel / token (`cfg/updates.ini`), SUPERADMIN
- `/updates/check` — refresh remote versions (Contents API)
- `/updates/apply` — download overlay + migrate (SUPERADMIN)

Permissions: `updates.view`, `updates.apply`. Apply/settings save also need `SUPERADMIN_ACCESS`. Platform twin: `/agent/update*` + `agent_token` ([agent-surfaces.md](agent-surfaces.md)).

**Assistant / MCP:** same `agent.ops` (`updates.check`, `updates.apply`, …) appear for staff who pass those gates — no separate update channel.

## Enable

```bash
php bin/freesaas.php module enable updates --format=json
```

Or `[modules] updates=1` in `cfg/config.ini`.


### Apply safety

1. **Snapshot** files that overlay will touch → `var/updates/rollback/<id>/`.
2. **Overlay** into the live tree (deny-list still skipped).
3. Optional **DB dump** if `db_backup_before_migrate=1` in `[updates]` / `--db-backup` / settings checkbox (default **off** — full dumps are slow on large tables like `base_records`).
4. **Migrate** (unless `--no-migrate`).
5. **Health** — required for `ok` (UI job and sync apply).
6. On failure: restore files from snapshot; restore DB dump only if migrate failed **and** a dump was taken. Health failure after a successful migrate does not auto-restore DB (`needs_manual_db_review`). Sync multi-package stops on the first failure.

### Local edits on the instance

Overlay compares hashes before writing, so files a client changed are not silently overwritten.

- **Baseline:** `var/updates/installed-manifest.json` stores the sha1 of each file as the updater last wrote it. Apply pins branch refs to a commit (`commit` in `cfg/updates.state.json`), so the very first run after this feature can also use the GitHub tree of an installed tag/commit as baseline. No baseline at all → file is written and counted in `unverified_count`.
- **Per file:** local missing → write; local = new → nothing; local = baseline → write; local edited but upstream unchanged → keep local silently (`kept_local`); local edited **and** upstream changed → **conflict**: local kept, upstream parked in `var/updates/conflicts/<path>`, listed in `var/updates/conflicts.json`.
- Conflicts do not fail apply (`ok` still = migrate + health). Result fields: `conflicts[]`, `kept_local`, `unverified_count`, `skipped_frozen[]`, `skipped_new_modules[]`.
- **Resolve:** `/updates` → «Local changes» (take new / keep mine, one or all); CLI `update conflicts`, `update resolve --take=ours|mine --path=… | --all`; agent `GET /agent/update/conflicts`, `POST /agent/update/resolve`.
- **Freeze:** `[updates] frozen_modules = a,b` (or checkboxes in `/updates/settings`) — overlay never writes those modules; Check shows them as «frozen» and excludes them from apply-all; an explicit `--target=<frozen>` is refused. Prefer this over abusing `[module.x]`.
- Rollback restores the manifest and conflict index together with files.

## How it works

### Check (many small GETs — OK)

For each package, UpdateEngine reads the live file from the configured git ref via GitHub Contents API:

| Package | Remote / local version from (sole source) |
|---------|-------------------------------------------|
| `core` | `modules/core/module.json` → `version` |
| module in monorepo | `modules/<id>/module.json` → `version` |
| external `[module.x]` | that repo’s `module.json` (or path under `path_prefix`) |
| theme `[theme.x]` → package `theme:x` | that repo’s `theme.json` (or under `path_prefix`); files go to `themes/x/` |

Root `VERSION` is a **derived** copy of core (written by `module bump core` / release build). Agents must not edit it for update detection.

~1 request per module (~40–45 with a token is fine).

On a full check, UpdateEngine also refreshes **`modules-catalog.json`** from the same ref (fallback: list `modules/` + each `module.json`). Modules present remotely but **not on disk** become **available to install** (see below). Cached in `cfg/updates.state.json`.

`/updates` shows **local + remote** versions for every package, plus **last check** time (`cfg/updates.state.json`). A banner links to `/modules` when new modules exist.

### New modules (install, not update)

Updates are for versions of code already on the instance. A package that is not on disk yet is an **install**:

1. Repo ships `modules-catalog.json` (build: `php bin/build-modules-catalog.php`; also attached as `freesaas-catalog.json` on releases).
2. **`/modules`** section **Available to install** — cards with **Install** and **Hide**. Hidden modules move to a collapsed **Hidden** list (restorable) and stop counting in the `/updates` banner. State: `dismissed_available` in `cfg/updates.state.json`.
3. Install → `UpdateEngine::installModule` writes `[modules] <id>=0` first (absent keys are *disabled*), then downloads the monorepo **codeload** zip and overlays only `modules/<id>/`. For public GitHub monorepo installs, version/URL come from the cached `modules-catalog.json` row (**no** Contents API / PAT required for that step; private `[module.x]` still needs a token). Module stays **disabled**; continue via `/modules/{id}/activate` or `module activate` (enable + grants + setup.steps).
4. A full apply (`core` / `all`) **never creates** `modules/<id>/` for modules absent on this instance; they are reported in `skipped_new_modules[]`.
5. `/updates` only shows a banner («N new modules → modules»).

CLI / agent: `php bin/freesaas.php module install|dismiss|undismiss <id>` · `POST /agent/modules/{id}/install`.

### Apply (one archive for the monorepo)

- Channel `main` / branch / tag → GitHub **zipball** of that ref (full tree).
- Channel `stable` / `latest` → latest Release: prefer one **full** asset (`freesaas-<ver>.zip` or `asset=`), else zipball of the release tag.
- Overlay skips deny-list (`cfg/`, `var/`, …) and any module that has its own `[module.<id>]` (private/external).
- External modules: download that repo’s archive and overlay only `modules/<id>/`.
- Private themes (`[theme.<id>]`): download that repo’s archive and overlay only `themes/<id>/` (payload = zip root with `theme.json`, `themes/<id>/`, or `path_prefix`). No migrations; health must pass. Full core zips skip `themes/<id>/` when such a section exists. One private repo may feed both a module and a theme (two sections, different `path_prefix`). Target in CLI/API: `--target=theme:<id>`.
- Success = migrate (if enabled) **and** health not `fail`.

Product modules are **not** shipped as separate zips from this monorepo. If a module later lives in another repo, add `[module.id]` and build with `bin/build-release-artifacts.sh --module=id`.

### Private sources (modules and themes from own repos)

All sources live in one place: **`/updates/settings`** → «Private sources» lists every `[module.<id>]` / `[theme.<id>]` with repo, channel, path, and token state (masked). Add / edit / delete there; each save runs a check of that package and shows the remote version or the error.

Agents (never invent tokens — ask the user for a GitHub PAT with Contents: read-only on that repo):

| Surface | Read | Write |
|---------|------|-------|
| Session / assistant / MCP | `updates.settings` (`sources[]`) | `updates.sources.save` (`action=source_save`, `kind`, `id`, `repo`, `path_prefix`, `channel`, `token?`), `updates.sources.delete` |
| Platform (`agent_token`) | `GET /agent/update/sources` | `POST /agent/update/sources` JSON `{action: save\|delete, kind, id, repo, path_prefix, channel, token?, clear_token?}` |
| CLI | `update sources` | `update source-save --kind=… --id=… --repo=… [--path-prefix=…] [--token=…]`, `update source-delete --kind=… --id=…` |

Empty `token` keeps the saved one; `clear_token=1` removes it. Responses carry `token_set` only, never the token. Then `updates.check` / `update.check` with `target=<module_id>` or `target=theme:<id>`, and apply the same way.

## Setup

1. Enable `updates` (`[modules] updates=1`).
2. Configure source in UI **Updates → Update settings** (`/updates/settings`) or copy [`cfg/updates.example.ini`](../../cfg/updates.example.ini) → `cfg/updates.ini`.
3. Point `[core]` at the FreeSaaS repo (`repo`, `channel`, optional `token` / `asset`).
4. Optional: private `[module.x]` / `[theme.x]` sources — on `/updates/settings` or via the agent ops above.
5. Writable `var/updates/`; PHP needs `curl` + `ZipArchive`.

Disabled modules are omitted from check/UI (they still receive files when a full core zip is applied, unless frozen). Modules not present on disk receive nothing — install them from `/modules`.

Optional public hint in `module.json` (candidates table only — not enough for apply):

```json
"update": {
  "repository": "https://github.com/org/likespa-private",
  "channel": "stable"
}
```

## Release artifacts (stable)

CI / [`bin/build-release-artifacts.sh`](../../bin/build-release-artifacts.sh) builds:

- `freesaas-<VERSION>.zip` — whole tree minus `PRIVATE_MODULES` (default `likespa`) and `PRIVATE_THEMES` (default `likespa,balance`; `themes/default` always kept)
- `freesaas-manifest.json` — `{kind:"full", version, sha256, artifact}`
- `freesaas-catalog.json` — installable modules catalog (same shape as repo-root `modules-catalog.json`)

The LikeSpa instance pack is private: `modules/likespa` and `themes/likespa` live in [`freesaas-theme-likespa`](https://github.com/ilcommm/freesaas-theme-likespa) (`path_prefix` `modules/likespa` and `themes/likespa`). The `balance` skin stays in [`freesaas-theme-balance`](https://github.com/ilcommm/freesaas-theme-balance). Both packs are gitignored and stripped from the release zip.

Attach them to the GitHub Release (see `.github/workflows/release-artifacts.yml`). When adding a product module, regenerate and commit `modules-catalog.json` so channel=`main` instances see it via Contents API.

## Signatures and archive limits (authenticity)

Every release archive can carry `release-manifest.json` (sha256 of every shipped file) and `release-manifest.sig` (ed25519). Before the overlay writes a file, the engine checks the signature with a trusted public key and the hash of every file it would write or park as a conflict. A file the manifest does not list counts as `tampered`. Both files are never copied into the install. It works the same for GitHub zipballs, release zips and http artifacts, and for the sync (`apply`) and the progressive (`jobTick`) paths.

**Modes** — `[updates] verify` in `cfg/updates.ini`:

| Mode | Behaviour |
|------|-----------|
| `off` | Nothing is checked (legacy behaviour). Fully disables the feature on an instance. |
| `warn` (default) | The result is stored next to the installed version (`signed`) and journaled (`update.unverified` when the `security` module is on), the update still applies. |
| `enforce` | Anything except a valid signature from a trusted key refuses the update **before a file is touched**. Refused without PHP `sodium`; Health `platform.update_trust` fails if enforce has no key or no sodium. |

Statuses: `ok`, `unsigned`, `no_sodium`, `bad_signature`, `revoked_key`, `untrusted_key`, `bad_manifest`, `tampered`.

**Trusted keys** (public keys only; an instance never holds a private key):

1. built in: `app/Update/trust/*.pub` (first non-comment line = base64 ed25519 public key; shipped by the author: `primary` + `backup`);
2. `[updates] trusted_keys = <base64>,<base64>` or `/updates/settings` → «Update signatures»;
3. introduced by an already verified manifest (`introduce`, kept in `var/updates/trust.json`);
minus `[updates] revoked_keys = <id>,…` and keys revoked by a verified manifest (`revoke`). A key id is the first 16 hex characters of sha256 of the raw public key. A manifest cannot revoke the key that signed it.

**Without a shell (shared hosting)**: the settings screen, `GET|POST /agent/update/trust` (agent token; body `verify`, `add_key`, `remove_key`) or editing `cfg/updates.ini` by FTP. CLI `php bin/freesaas.php update trust [--verify=…] [--add-key=…] [--remove-key=…]` is only a convenience. Verification itself needs no CLI and no private key. Always compare the key id with the fingerprint the author published through a second channel before adding a key.

**Author side** — [`bin/sign-release.php`](../../bin/sign-release.php) (private keys never reach an instance or an agent):

```bash
php bin/sign-release.php keygen --install        # primary + backup, each encrypted with its own passphrase; copies the .pub files into app/Update/trust/
php bin/sign-release.php sign --key=~/.freesaas-signing/primary.key        # repo root, files = git ls-files; commit the two files it writes
FREESAAS_SIGN_KEY=~/.freesaas-signing/primary.key bin/build-release-artifacts.sh   # signs full, platform and module zips
php bin/sign-release.php verify --dir=<folder> --pub=<base64>
```

**Lost or compromised key.** Keep the backup key and its passphrase offline, apart from the primary. Release a normal update signed with the **backup** key and `--introduce=<new public key> --revoke=<lost key id>`; every instance that trusts the backup key (it ships built in) accepts it and switches. If both keys are lost, owners add a new key by hand (UI, `/agent/update/trust`, or `trusted_keys`) after checking its fingerprint out of band; nothing else breaks because `warn`/`off` never block. Publish both key ids (README, site) so owners can verify them.

**Archive limits**: `[updates] max_files` (default 60000), `max_unpacked_mb` (1536), `max_file_mb` (256); the unpacker also counts the bytes it actually writes, not only the declared sizes. The state records `archive_sha256` of every applied archive.

**Published release keys** (also shipped in `app/Update/trust/`; compare the id before trusting a key copied from anywhere else):

| Role | Key id | Public key (base64 ed25519) |
|------|--------|-----------------------------|
| primary | `4c456214ba010ea5` | `5PtHZiXLrR+fEUvMMdlxXC83htnvC54VstpV2LB5C/s=` |
| backup (offline, used only for rotation/recovery) | `8358b45930aac7c4` | `32yaX3FV9tSpd70MXzLzMp6aNYB41ovIj85DnK70WzM=` |

Not covered: local `package import` (operator-chosen file), the modules catalog (advisory only), the GitHub token in `cfg/updates.ini`.

## Deny-list

Never overwritten: `cfg/` (incl. `updates.ini` / `updates.state.json`), `var/`, `log/`, `.git/`, `assets/uploads/`, `cfg/modules/*.ini`.

Monorepo apply skips `modules/<id>/` when `[module.<id>]` is configured.

## CLI

```bash
php bin/freesaas.php update status --format=json
php bin/freesaas.php update check --format=json
php bin/freesaas.php update check --target=banks --format=json
php bin/freesaas.php update apply --target=core --format=json
php bin/freesaas.php update apply --target=all --format=json
php bin/freesaas.php update apply --target=core --no-migrate --format=json
php bin/freesaas.php update apply --target=core --db-backup --format=json
php bin/freesaas.php update conflicts --format=json
php bin/freesaas.php update resolve --take=ours --path=modules/orders/views/edit.php --format=json
php bin/freesaas.php update resolve --take=mine --all --format=json
php bin/freesaas.php update trust --format=json                       # signature policy + trusted key ids
php bin/freesaas.php update trust --verify=enforce --add-key=<base64 public key>
```

## HTTP platform (`app.agent_token`)

```bash
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/update"
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/update/check"
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" -d '{"target":"all"}' \
  "https://example.com/agent/update/apply"
# signature policy (no shell needed): GET status, POST {"verify":"enforce","add_key":"<base64>","remove_key":"<id>"}
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/update/trust"
```

## Session / product JSON

| Op | Call |
|----|------|
| `updates.status` | `GET /updates?format=json` |
| `updates.check` | POST `/updates` `action=update_check` or dedicated check route |
| `updates.apply` | job start/tick UI, or sync `update_apply` |

Apply requires `updates.apply` + `SUPERADMIN_ACCESS`.

## Publish flow

1. Bump the package that changed: `php bin/freesaas.php module bump <id>` (or `module bump core` for platform/`app/` changes). Commit & **push** (unpushed bumps are invisible to Check).
2. Tag / publish a GitHub Release → CI attaches `freesaas-*.zip` + manifest (for `channel=stable`).
3. Instances on `channel=stable` pull the release; `channel=main` can use zipball without a Release.
4. Private module in another repo → `[module.id]` + optional `--module=id` zip.

## Local package import/export (no GitHub / FTP)

Direct zip transfer on the instance via `UpdateLocalPackage` (`app/Update/UpdateLocalPackage.php`). Reuses overlay for modules/themes. Extra kinds (appearance packs) claim the archive through `update.local.detect` / `.import` / `.export` when the owning module is enabled.

| Archive root | Kind | Destination |
|--------------|------|-------------|
| `module.json` | `module` | `modules/<id>/` (new → `[modules] id=0`, then activate) |
| `theme.json` | `theme` | `themes/<id>/` |
| `pack.json` | `appearance_pack` (appearance module) | `var/appearance/packs/<id>/` |

**UI:** `/modules` → «Upload package (.zip)» / per-module «Download .zip»; `/appearance` for pack upload/export.

**CLI:**

```bash
php bin/freesaas.php package import --file=./my-module.zip --format=json
php bin/freesaas.php package export --kind=module --id=appearance --out=./appearance.zip --format=json
```

**Agent (token):** `POST /agent/packages/import` (multipart `file=` or `path=` under `var/`), `GET /agent/packages/export?kind=module&id=…`.

Does **not** replace the GitHub self-update channel for fleet rollouts.
