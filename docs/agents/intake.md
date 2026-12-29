# Webhook intake (`intake`)

Alpha module: public webhooks turn web-form / ad leads into a **client + lead deal** in CRM with source and UTM. Requires `core`, `clients`, `crm` (≥ 0.8).

## Flow

1. Admin opens `/intake/sources` (`intake.admin`), creates a source (code → URL part) and copies the **webhook URL** and **secret**.
2. The landing page / form backend / ad platform POSTs to the webhook.
3. The request is journaled (`base_intake_requests`), the client is found or created, a deal is created in the first enabled `lead` pipeline, or in the first enabled pipeline of any kind when no lead pipeline is enabled (stage `NEW`, else first stage), `intake.request.accepted` is emitted.
4. Staff review requests on `/intake` (`intake.view`); deals open in `/crm/deals/{id}`.

## `POST /intake/hook/{code}`

Public route (no session, **no CSRF**; allow-listed in `bin/check-routes.php`) with a per-source secret:

- header `X-Intake-Secret: <secret>` **or** `?secret=<secret>` (prefer the header — query strings leak into logs).
- Unknown/disabled source → `404 unknown_source`; wrong/missing secret → `403 invalid_secret`; body > 256 KB → `413`; bad JSON → `400 invalid_json`.

Body: JSON object (or `[{…}]`, first object wins) or `application/x-www-form-urlencoded`. Recognised fields (first non-empty alias wins):

| Field | Aliases |
|-------|---------|
| `name` | `full_name`, `fio`, `client_name`, `contact_name`, `first_name`+`last_name` |
| `phone` | `tel`, `telephone`, `mobile`, `phone_number` |
| `email` | `mail`, `e-mail` |
| `title` | `subject`, `form_name`, `deal_title` (default `Lead: <name|phone|email>`) |
| `comment` | `message`, `text`, `notes`, `description`, `question` → deal notes |
| `amount` | `price`, `sum`, `total` |
| `company` | `company_name`, `organization` (found by name or created, contact linked) |
| `source` | overrides deal `source` (default `intake:<code>`) |
| `page` | `url`, `referer` → appended to notes |
| `utm_source`, `utm_medium`, `utm_campaign` (+ `utm_term`, `utm_content` into notes) | nested `utm{}`, or the URL query |

At least a phone (10+ digits) **or** an email is required, otherwise `422` and the journal row is `error`. Existing clients are matched by phone digits, then email; new ones are created `trust_tier=unverified`. UTM columns on `base_crm_deals` are filled when present (`utm_source|utm_medium|utm_campaign`; added by crm migration 010).

Response: `{"ok":true,"request_id":N,"deal_id":N,"client_id":N}` (`200`) or `{"ok":false,"request_id":N,"error":"…"}` (`422` / `500 internal_error`).

```bash
curl -X POST 'https://HOST/intake/hook/landing-main' \
  -H 'X-Intake-Secret: SECRET' -H 'Content-Type: application/json' \
  -d '{"name":"Ivan","phone":"+79990000000","utm_source":"ads","utm_campaign":"spring"}'
```

## EventBus

`intake.request.accepted` — `{request_id, source_id, source_code, deal_id, client_id, company_id, utm{…}, payload}`; listeners return the payload (bots/notify can alert managers).

## UI / permissions

- `/intake` journal — `intake.view` (filters: source, status). Rail: CRM group.
- `/intake/sources` — `intake.admin` (create, rename, enable/disable, rotate secret, delete; URL/secret/curl copy buttons).

## Agent ops

`intake.journal.list`, `intake.sources.list|create|update|rotate_secret|delete` (JSON never lists secrets; create/rotate return the secret **once**), `intake.hook` (public).

## Tables / config

`base_intake_sources`, `base_intake_requests` ([`../TABLE_MAP.md`](../TABLE_MAP.md)); optional `cfg/modules/intake.ini` `[intake] public_url=` (from `modules/intake/config.example.ini`) for webhook links behind a proxy. Rules (`base_intake_rules`) are intentionally out of the MVP.
