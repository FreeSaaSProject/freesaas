# Google Ads (`google_ads`)

Alpha module: monthly Google Ads spend, clicks and impressions via the **Ads Script push** model — no OAuth, no developer token. Requires `core` only.

## Flow

1. Admin adds the account on `/google-ads` (Customer ID, currency default `USD`).
2. Superadmin opens `/google-ads/settings`, generates an **ingest secret** (stored in `cfg/modules/google_ads.ini`, `[google_ads] ingest_secret`) and copies the **Ads Script template** (it already contains the endpoint URL and the secret — treat it as confidential).
3. Paste the script into Google Ads → Tools → Scripts, authorize, schedule daily. It pushes this and last month's totals.

## `POST /google-ads/ingest`

Public route (no session, no CSRF) with its own auth — one of:

- header `X-Google-Ads-Secret: <ingest_secret>`;
- the platform agent token (`X-FreeSaaS-Agent-Token` or `Authorization: Bearer`, see [`agent-surfaces.md`](agent-surfaces.md)).

Without a configured secret or a valid token → `403 {"ok":false,"error":"invalid_secret"}`.

Body (one object or a list of up to 100):

```json
{"account_id": "123-456-7890", "year_month": "2026-11", "spend": 1234.56, "clicks": 820, "impressions": 51000}
```

`account_id` = Google customer ID (dashes optional); if no customer matches and the value has fewer than 10 digits it is treated as the internal `base_google_ads_account.ID`. Rows upsert `base_google_ads_month` (`SOURCE=script`, unique `ACCOUNT_ID+PERIOD`). Response `{"ok":bool,"saved":n,"errors":[{"row":i,"error":"account_not_found|account_disabled|bad_period|bad_spend|bad_counts"}]}` with `200` / `207` (partial) / `404` / `422`.

```bash
curl -X POST https://HOST/google-ads/ingest \
  -H 'X-Google-Ads-Secret: SECRET' -H 'Content-Type: application/json' \
  -d '{"account_id":"123-456-7890","year_month":"2026-11","spend":1234.56,"clicks":820,"impressions":51000}'
```

## UI / permissions

- `/google-ads` — `google_ads.view` (read), `google_ads.admin` (accounts, manual months).
- `/google-ads/settings` — `google_ads.admin` + `SUPERADMIN_ACCESS` (secret, public URL, default currency, snippet).

## Agent ops

`google_ads.list` (`GET /google-ads`), `google_ads.save_account`, `google_ads.delete_account`, `google_ads.save_month`, `google_ads.delete_month` (`POST /google-ads` with `action=`), `google_ads.settings.get|save` (secret masked in JSON), `google_ads.ingest`.

## Tables / config

`base_google_ads_account`, `base_google_ads_month` ([`../TABLE_MAP.md`](../TABLE_MAP.md)); `cfg/modules/google_ads.ini` (`ingest_secret`, `default_currency`, `public_url`) from `modules/google_ads/config.example.ini`. Menu group `ads.menu.group` (430) is shared with `yandex_direct`.
