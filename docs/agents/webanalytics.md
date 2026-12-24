# Web analytics (`webanalytics`)

Alpha module: cookieless pageview and goal counters for storefront and external sites. Hard-requires `core`, `sites` ≥ 1.1, `bi`. Daily aggregates only — no raw hits, no visitor profiles.

## Hosts

Sites live in `base_site_hosts`. `kind=storefront` is served by this instance. `kind=external` registers a remote domain (snippet + CORS origins) and does **not** open the CMS when that Host hits the instance.

Tracking flags (`site_key`, timezone, tracking, optional uniques) are on `base_webanalytics_hosts`. Enable them on `/sites/hosts/{id}/edit`.

## Collect

Public `POST /webanalytics/collect` (CORS `*`, no CSRF). Body: `{ "k": "<site_key>", "e": [ { "t": "page", "p": "/path", "r": "https://ref", "us": "…" }, { "t": "event", "n": "github_click" } ] }`.

- Origin or Referer host must match the site host or `origins`. For a `storefront` host, Origin may also equal this instance `HTTP_HOST` (CMS served from the admin hostname, e.g. `/site.php`).
- IP is used in memory for GeoIP, rate-limit hash under `var/webanalytics/throttle/`, and optional unique sketch. It is not stored in analytics tables.
- User-Agent is mapped to device / browser / OS categories and discarded.
- Unknown goal names are dropped.

Tracker: `/webanalytics/t.js` (`data-key`, `data-endpoint`). Storefront hosts with tracking on get the script via `sites.page.inject`. SPA: `history.pushState` / `popstate`. Custom event: `webanalytics.event('name')`.

## GeoIP

Upload a country MMDB on `/webanalytics/settings` (or POST `action=install_geoip_path` with a local path, SUPERADMIN). File: `var/webanalytics/geoip/country.mmdb`. The instance never downloads the database. Missing file → country `ZZ`. Download current file: `GET /webanalytics/settings?download_geoip=1`.

CLI:

```bash
php bin/webanalytics-geoip.php /path/to/country.mmdb
```

## Unique visitors (opt-in, off by default)

Per host, with confirmation. Daily salt + HMAC(IP, coarse UA, host) → HyperLogLog. No cookies. Dashboard period unique KPI is the **sum of daily estimates (visitor-days)**, not distinct people across days. Turning the option on is a new processing fact; it is not a legal-compliance claim.

## Dashboard

`/webanalytics` (`webanalytics.view`): host + year/month/grain. Widgets via `BiPanel` family `webanalytics_overview`. Goal conversion on aggregated data = goal hits / pageviews.

ACL: `base_webanalytics_host_acl`. Empty ACL for a user → all tracked hosts.

## Privacy facts (not a compliance opinion)

Default transit: IP, UA, URL, referrer, UTM, Origin. Default storage: daily counters and categories. Not stored: cookies, localStorage ids, fingerprints, session replay, raw hits, full IP/UA.

Remaining operator questions: web-server access logs, personal data that may appear in paths before normalisation, whether transient IP processing is personal data in your jurisdiction, consent banners, cross-border hosting, DPA for external sites.

## Bench

```bash
php bin/webanalytics-bench.php --events=100000
```

See recorded notes at the bottom of this file after a local run.

## Agent ops

Same routes as the UI. Collect and `t.js` are public. Settings require SUPERADMIN.

## Load notes

Local in-process ingest (`php bin/webanalytics-bench.php`, batches of 20, ~200 paths, uniques off), PHP 8.2, MySQL on the same machine:

| Events | Seconds | Events/s | CPU s | Peak RAM |
|--------|---------|----------|-------|----------|
| 100 000 | 11.7 | 8 542 | 2.2 | 54.5 MB |
| 1 000 000 | 113.6 | 8 805 | 22.5 | 54.5 MB |
| 10 000 000 | 1 449 | 6 901 | 350 | 54.5 MB |

After the 10M run the twelve `base_webanalytics_*` tables stayed at **360 KB** (`information_schema`): cardinality caps keep distinct paths/UTM/referrers bounded, so growth follows distinct dimensions, not hit count. In-process collect p95 ≈ **6 ms**. HTTPS collect on this Apache host p95 ≈ **413 ms** (TLS + FastCGI), p50 ≈ **371 ms**. 10M events/month is about 4 events/s average; the bottleneck is dimension cardinality, not QPS.
