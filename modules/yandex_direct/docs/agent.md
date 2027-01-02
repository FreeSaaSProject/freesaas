# Yandex Direct (`yandex_direct`)

Alpha module: monthly Yandex Direct advertising spend, clicks and impressions inside FreeSaaS (finance / marketing analysis). Requires `core` only.

## What works

- `/yandex-direct` (`yandex_direct.view`): connected accounts, last sync, monthly table (spend, clicks, impressions, CPC, source).
- **Connect (MVP):** client login + API token pasted by an admin (`yandex_direct.admin`). The token is stored encrypted (AES-256-GCM, key derived from `salts.site`) in `base_yandex_direct_account.TOKEN_ENCRYPTED` and is never returned by UI or JSON (`token_set` flag only). OAuth flow is future work.
- **Sync now / daily cron** `yandex_direct.sync` (04:30, toggle `cron_enabled` in `cfg/modules/yandex_direct.ini`): `YandexDirectClient` calls Direct API v5 `reports` (`ACCOUNT_PERFORMANCE_REPORT`, TSV), aggregates daily rows into months (`sync_months`, default 3) and upserts `base_yandex_direct_month` (`SOURCE=api`). Accounts without a token (and without the ini fallback `access_token`) are skipped; `LAST_SYNC_AT` moves only on success. HTTP 201/202 means Yandex queued the report — it is retried on the next run.
- **Manual fallback:** form for one month, or CSV import (`YYYY-MM;spend;clicks;impressions`, delimiter `;` or tab, optional header) — the reliable path while the live pull is unverified.

> TODO(alpha): the Reports API call has not been validated against a production account; if it fails, the failure text is in `LAST_SYNC_MSG` and manual/CSV entry keeps working. Diagnose, fix locally, then propose upstream (see AGENTS.md «Module maturity»).

## Config

`cfg/modules/yandex_direct.ini` (copy `modules/yandex_direct/config.example.ini`): `access_token` (optional fallback), `oauth_client_id/secret` (reserved), `sandbox`, `sync_months`, `cron_enabled`.

## Tables

`base_yandex_direct_account`, `base_yandex_direct_month` (`UNIQUE ACCOUNT_ID+PERIOD`; `PERIOD` = `YYYY-MM`, `YEAR_MONTH` is a reserved MySQL word). See [`../TABLE_MAP.md`](../TABLE_MAP.md).

## Agent ops (session + permission, `Accept: application/json`)

| op | request |
|----|---------|
| `yandex_direct.list` | `GET /yandex-direct` |
| `yandex_direct.sync` | `POST /yandex-direct` `action=sync` [`account_id`] |
| `yandex_direct.save_account` | `action=save_account` `id?` `login` `name` `currency` `token` `enabled` |
| `yandex_direct.delete_account` | `action=delete_account` `account_id` |
| `yandex_direct.save_month` | `action=save_month` `account_id` `year_month` `spend` `clicks` `impressions` |
| `yandex_direct.import_csv` | `action=import_csv` `account_id` `csv` |
| `yandex_direct.delete_month` | `action=delete_month` `account_id` `year_month` |

## Rail menu

Group key `ads.menu.group` (weight 430) is registered by both `yandex_direct` and `google_ads` so they share one «Advertising» section.
