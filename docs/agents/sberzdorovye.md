# SberZdorovye Partner API (`sberzdorovye`)

Alpha integration module connecting FreeSaaS with **SberZdorovye** (ex-DocDoc) via a token-authenticated pull JSON API:

- **Doctor & service binding:** staff edit hook (`core.user_edit.sections` / `save`) stores doctor external ID, profile URL, specialty, primary consultation service, and booking flag in `base_sberzdorovye_doctors`.
- **Pull JSON API (`GET|POST /sberzdorovye/api/{action}`):**
  - Authenticated via `X-Sberzdorovye-Token`, `Authorization: Bearer <token>`, or `?token=` (checked with `hash_equals`).
  - Supported `{action}` values:
    - `clinics` — clinic list
    - `doctors` — bound doctors with online booking enabled
    - `services` — mapped catalog services with price and duration
    - `slots` — free slots built via `BookingAvailability::forDay()` over `horizon_days` (default 14)
    - `appointment_create` — creates an order via `BookingBook::createOrder(['source' => 'sberzdorovye'])` (idempotent by `appointment_id`)
    - `appointment_cancel` — cancels an order via `OrdersRepository::cancelForClient()`
    - `appointment_status` — returns current ticket status

## Stub vs Live mode

- Default mode is `stub` (`cfg/modules/sberzdorovye.ini` → `mode = "stub"`). Use **Preview feed** on `/sberzdorovye` to verify doctors, services, and generated slots locally.
- To switch to `live`, set `mode = "live"`, `api_token`, `clinic_external_id`, and `clinic_name` on `/sberzdorovye/settings`, and provide `https://<host>/sberzdorovye/api/{action}` + token to SberZdorovye support.
