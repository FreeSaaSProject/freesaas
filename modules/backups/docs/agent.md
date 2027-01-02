# Backups (`backups`)

Alpha module: scheduled DB + file sets packed into **one** `.tar` / `.tar.enc`, uploaded to FTP/FTPS with retention, optional OpenSSL encryption, empty-DB deploy, **CDC-lite hourly increments**, and warm-standby helpers ([standby.md](standby.md)).

**Settings:** `/backups/settings` (SUPERADMIN). Live config: `cfg/modules/backups.ini` (see `modules/backups/config.example.ini`).

**Runs:** `/backups`. Cron `backups.tick`: **light** is pumped continuously up to ~4 min per invocation (like `/db` dump), other kinds ~40s crumbs. Tar pack soft cap ~512 MiB/tick. A run older than **12h** is failed so the next schedule can start. On warm-standby hosts, `backups.standby_sync` every 15 min pulls FTP packs (`StandbyMode` allowlist); preferred PC UX is workers plugin `freesaas` — [standby.md](standby.md), [workers.md](workers.md).

**Host check (permanent):** button on settings → `/backups/check`. Verifies PHP extensions/limits, disk, MySQL grants + **live CREATE TRIGGER probe**, PK coverage, CDC trigger coverage (warn until CDC installed), FTP write probe, encryption, last success age, cron freshness. Safe to re-run; probe table is dropped.

```bash
php bin/freesaas.php backups check --format=json
# HTTP twin (agent_token):
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://host/agent/backups/check"
# Session JSON:
curl -sS -b jar.txt 'https://host/backups/check?format=json'
```

**Agent ops (module session):** `GET /backups/check`, `GET /backups`, `POST /backups/run`, `POST /backups/incr/resume`, `GET /backups/remote`, `POST /backups/notify/test`, `GET|POST /backups/settings`, `POST /backups/restore`.

**Platform:** `GET /agent/backups/check` (agent_token). Empty-DB deploy: `POST /agent/bootstrap-from-backup` (agent_token or `var/setup.key`) and CLI `php bin/freesaas.php bootstrap-from-backup …`.

## Remote layout (single pack)

Hard full: `{ftp_base_path}/{instance}/{YYYY-MM-DD_HH-MM-SS}.tar` (or `.tar.enc`)  
Light: `{ftp_base_path}/{instance}/{YYYY-MM-DD_HH-MM-SS}.light.tar` (or `.tar.enc`)  
CDC differential (default): `{stamp}.diff.sNNN.tar` (or `.tar.enc`) — `s001`, `s002`, … since last light/full  
CDC chain (optional): `{stamp}.incr.sNNN.tar` — same numbering; **every** `s001…sNNN` required

### Schedule (defaults)

| Kind | When | Contents |
|------|------|----------|
| **light** | Every night after `daily_at` (`light_nightly=1`, default on) | `db.sql.gz` + `cfg.tar` only |
| **full** (hard) | Only if `hard_enabled=1`, every `full_every_days` (default 7) | db + cfg + checked file sources (video/audio off by default) |
| **CDC** | Every `incr_every_hours` when CDC on | Changed rows (`incr.sql.gz`) |

Hard is **off by default**. If hard runs the same night, light is skipped.

Hard full pack contents:

- `db.sql.gz`
- `cfg.tar`
- `files-<source>.tar` (optional sources)
- `manifest.json` (`format: 1`, `kind: full`)

Light pack: same without `files-*` (`format: 3`, `kind: light`).

CDC pack contents:

- `incr.sql.gz` (REPLACE/DELETE for changed PKs)
- `manifest.json` (`format: 2`, `kind: incr`, `incr_mode`, `incr_seq`, `base_full`, `cursor_from`/`cursor_to`)

### CDC modes (`incr_mode`)

| Mode | File tag | What each pack holds | Restore / standby |
|------|----------|----------------------|-------------------|
| **differential** (default) | `.diff.sNNN` | All journal changes **since last light/full** | Baseline + **latest** `.diff.sNNN` |
| **chain** | `.incr.sNNN` | Only the slice since previous pack | Baseline + **unbroken** `s001…sNNN` (gap = fail) |

Seq resets to `s001` after each successful light/full. Listing FTP shows missing numbers immediately (no time guessing).

**Retention (`keep_incr` / `keep_light` / `keep_remote`):** prune keeps the **newest pack names** (stamp in the filename). Never sort CDC by `sNNN` alone — after a light, seq resets while older days still hold `s020+`, and a seq-desc prune would delete today's packs while the run journal still shows `done`.

## CDC hourly packs

1. Run host check (`/backups/check`) — need `mysql.trigger_probe` ok.
2. Migrate → Settings → **Install CDC triggers** (`cdc_enabled=1`, `incr_every_hours=1`, `incr_mode=differential`).
3. At least one light or hard pack once (baseline).
4. Cron starts a CDC pack when journal has rows past `incr_cursor`.
5. After light/full, CDC baseline = journal watermark taken **at dump start** (not after upload). Capture uses `LOCK TABLES base_backup_changes WRITE` so in-flight journal inserts commit before `MAX(ID)` is frozen (avoids AUTO_INCREMENT holes skipping a late commit). If the lock fails, baseline stays at 0 (no prune; next differential re-exports the whole journal). Mid-dump/mid-upload changes stay in the journal for the next CDC pack. CDC **incr** packs use the same locked watermark for `cursor_to` (start refuses the run if the lock fails — no orphaned `running` row).

### Fail storm guard (disk / FTP full)

`isIncrDue()` used to look only at the last **successful** incr. On a persistent fault (local ENOSPC, FTP quota, gzip write), every `backups.tick` (1 min) started a new run, notified again (dedupe was per run id), and left `var/backups/run-*` + remote `*.part` — filling the disk further.

Now:

- After any incr fail (including `start()` before a run row): exponential **cooldown** (`min(24h, max(15min, incr_every_hours×3600)×2^(n-1))`).
- Capacity errors (`disk full`, `No space left`, FTP `552`/`553`/quota) or **5+** consecutive fails → **`incr_paused`**. Local disk pause may auto-clear when `disk_free_space(var/backups) ≥ 200 MiB` and ≥1h since fail; remote/repeated need **Resume** (`POST /backups/incr/resume`).
- Failed / stale / cancelled runs call **`cleanupFailedRun`**: delete local `run-{id}`, prune to `keep_local`, best-effort delete FTP `.part`.
- Fail push alerts are deduped **per kind for 6h**; pause gets a separate one-shot `backups.paused_capacity`.

Standby/replica full redeploy refuses DROP unless `preflightDumpBeforeDrop` passes: (1) `.sql.gz` → native `gzip -t` (CRC; truncated member fails) — **not** a PHP quote-scan of hundreds of MiB (that hung HTTP workers on local replica wipe); plain `.sql` → quote-aware scan with a size cap; (2) exactly one `CREATE TABLE base_*` (never TAB-chunk multi-statements like `CREATE…; SET …`); (3) only that rewritten DDL on a throwaway `__fs_pf_*` table, then DROP. Live `base_*` untouched until preflight ok.

```bash
php bin/freesaas.php backups cdc-install --format=json
php bin/freesaas.php backups cdc-status --format=json
curl -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" https://host/agent/backups/cdc/install
```

Exclude list: built-in (`base_fullstats`, caches, cron, backup_*…) + `cdc_exclude` in ini.

Recommended FTP base: `…/freesaas-backups` (button **Copy FTP from audio** sets host/user/pass from audio storage and creates this folder + instance on the server).

## Encryption

Whole pack encrypted with `openssl enc -aes-256-cbc -pbkdf2 -iter 100000` (`Salted__`). Keep the passphrase off-server.

```bash
openssl enc -d -aes-256-cbc -pbkdf2 -iter 100000 \
  -in 2026-01-01_03-30-00.tar.enc -out 2026-01-01_03-30-00.tar
tar xf 2026-01-01_03-30-00.tar
```

## Empty-DB deploy (recommended for new host)

Gate: **every table has zero rows** (or no tables). If any data exists → `409` / UI locked. Creating backups on a live DB is unaffected.

1. Deploy FreeSaaS code matching `manifest.json` versions; write `cfg/config.ini` `[connect]` to an **empty** database + `agent_token` or `var/setup.key`.
2. Feed the pack:

```bash
php bin/freesaas.php bootstrap-from-backup \
  --url=https://example.com/path/stamp.tar.enc \
  --passphrase='…' \
  --format=json

# or local file / FTP path configured in backups.ini:
# --file=/var/backups/incoming/stamp.tar.enc
# --remote-path=instance/stamp.tar.enc
```

HTTP twin:

```bash
curl -sS -X POST "https://new-host/agent/bootstrap-from-backup" \
  -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://…/stamp.tar.enc","passphrase":"…"}'
```

UI (module enabled, director): `/backups/restore` — same gate.

Steps: download → decrypt if needed → unpack → `DbJobs` restore → files + cfg merge (keeps local `[connect]`, `base_url`, `session_*`, tokens) → `migrate run`.

Then: `php bin/smoke.php`; log in with a user from the dump (no new admin from virgin bootstrap).

## Test-copy replica (manual pull)

A non-primary install (tests, demos) can follow the primary on demand. It reads the primary's FTP folder and never writes there. Unlike warm standby ([standby.md](standby.md)), no `app.standby` mode is used; cron and integrations behave as configured locally.

Settings → **Replica** (`cfg/modules/backups.ini`, separate from this host's own backup target):

| Key | Meaning |
|-----|---------|
| `replica_enabled` | Role flag: allow «Pull and apply». Never enable on the primary. |
| `replica_ftp_*`, `replica_instance` | Source FTP + the primary's instance folder («Copy from backup FTP» prefills — then change `replica_instance` to the primary). A read-only FTP user is recommended. |
| `replica_passphrase` | The primary's pack passphrase (for `.tar.enc`). |
| `replica_applied_*` | State: last applied baseline, diff, timestamp. |

**Safety (role guard):** pull and enabling `replica_enabled` are refused when this host's own backup warehouse (`ftp_*` + `instance`) equals the replica source (`replica_ftp_*` + `replica_instance`) — same host/port/base_path/instance. Also refused on `app.standby`. Test copies must keep a different local backup instance (or empty local FTP) while reading the primary's folder.

Page `/backups/replica` (director):

- **Check** lists the latest light/full and the CDC packs after it (differential: newest `.diff.sNNN`; chain: unbroken `s001…sNNN`). The passphrase is verified by decrypting the smallest pack.
- **Pull and apply** (confirm checkbox): downloads and validates every pack first, refuses if non-`base_*` tables hold data, then drops `base_*`, restores **the database only**, applies CDC packs, runs `migrate`, removes CDC triggers (unless this host has `cdc_enabled=1`), cancels any `running` backup row captured in the dump, and ends the session. Log in with a primary account afterwards.

The primary's `cfg.tar` and file trees are **not** applied. `config.ini`, `[modules]` and every `cfg/modules/*.ini` on the copy stay local, so the primary's bot/bank/1C keys and FTP target never land on the test host. Data inside the DB still references the outside world (bot send queue, bot links, bank tokens stored in tables). Keep `bots`, `banks` and `terminals` disabled on test copies or point them at test credentials.

```bash
php bin/freesaas.php backups replica-check --format=json
php bin/freesaas.php backups replica-pull --format=json   # same tick job as UI; loops until done
```

## Manual restore without FreeSaaS UI

Same as before: decrypt → `tar xf` → `gunzip -c db.sql.gz | mysql …` → copy files → edit `cfg` (`salts.site` never rotate) → migrate + smoke.

## Notifications

Settings: UI chips + optional `bots.send` for fail / success / stale.

## Limits

- Shared hosting: large packs span many 5-minute ticks; prefer CLI cron on VPS for multi-GB media.
- After light/full **verify**, FTP retention + CDC journal prune are housekeeping: a MySQL kill on a huge `DELETE` (SQLSTATE 1317) must **not** mark the pack as failed — the `.tar.enc` is already on FTP. Journal prune is chunked (`LIMIT`); leftovers drain on later `backups.tick`.
- Pack URL fetch requires public HTTPS (SafeHttp); use `--file` or FTP for private hosts.
- Plain FTP is unencrypted; use FTPS and/or pack encryption.
