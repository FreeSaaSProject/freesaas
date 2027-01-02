# NaPopravku RTA API (`napopravku`)

Alpha integration module connecting FreeSaaS with **NaPopravku** via the **RTA API**:

- **Doctor & service binding:** staff edit hook (`core.user_edit.sections` / `save`) stores `mis_doctor_id`, profile URL, specialty, primary consultation service, and booking flag in `base_napopravku_doctors`.
- **Outbound catalog & slots (`NapopravkuExporter`):**
  - `pushCatalog()` exports clinics, doctors, and mapped services (`POST /v1/clinics`, `/v1/doctors`, `/v1/services`; daily cron at `04:00`).
  - `pushSchedule()` builds free slots via `BookingAvailability::forDay()` over `horizon_days` (default 30) and pushes them (`POST /v1/slots`; cron every 10 minutes).
- **Inbound appointments (`NapopravkuAppointmentPoller`):**
  - Polls `GET /v1/appointments?is_received=0` (cron every 5 minutes), creates orders via `BookingBook::createOrder(['source' => 'napopravku'])` or cancels via `OrdersRepository::cancelForClient()`, and acknowledges each appointment with `POST /v1/appointments/{id}/receive`.

## Stub vs Live mode

- Default mode is `stub` (`cfg/modules/napopravku.ini` → `mode = "stub"`): no outbound HTTP calls are made.
- To switch to `live`:
  1. Obtain an RTA API Bearer token from the NaPopravku integrations team.
  2. Set `mode = "live"`, `api_base_url`, `api_token`, `clinic_external_id`, and `clinic_name` on `/napopravku/settings`.
  3. Enable `cron_enabled = 1` so catalog, slots, and appointment polling run automatically.
