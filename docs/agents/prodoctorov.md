# ProDoctorov / MedFlex (`prodoctorov`)

Alpha integration module connecting FreeSaaS with **ProDoctorov** via **MedFlex**:

- **Doctor & clinic binding:** staff edit hook (`core.user_edit.sections` / `save`) stores MedFlex doctor ID, ProDoctorov profile URL, specialty, primary consultation service, patient age bounds, and cached rating in `base_prodoctorov_doctors`.
- **Storefront widgets (`sites`):** `ProdoctorovWidget::clinicHtml()` renders the official ProDoctorov clinic widget (or profile link) and `ProdoctorovWidget::doctorBadge($userId)` renders the specialist rating + reviews link.
- **Online booking sync:**
  - Outbound (`ProdoctorovScheduleExporter`): builds free slots via `BookingAvailability::forDay()` over `horizon_days` and pushes schedule/services via `MedflexClient`.
  - Inbound (`POST /prodoctorov/webhook`): validates `webhook_secret`, creates orders via `BookingBook::createOrder(['source' => 'prodoctorov'])` and cancels via `OrdersRepository::cancelForClient()`, idempotent by `EXTERNAL_APPOINTMENT_ID`.

## Stub vs Live mode

- Default mode is `stub` (`cfg/modules/prodoctorov.ini` → `mode = "stub"`): no external HTTP calls are made, so schedule export and UI can be verified locally before MedFlex credentials are issued.
- To switch to `live`:
  1. Request MedFlex MIS API access from ProDoctorov/MedRocket support and obtain `mis_token` (and optional `clinic_token` for `GET /models/doctor/?detailed=true`).
  2. Set `mode = "live"`, `api_base_url`, `mis_token`, `webhook_secret`, and `clinic_external_id` on `/prodoctorov/settings`.
  3. Configure the MedFlex inbound webhook URL to `POST https://<host>/prodoctorov/webhook` with header `X-Prodoctorov-Secret: <webhook_secret>`.
  4. Enable online booking for at least **3 doctors and ≥ 30% of active staff** (checked on `/prodoctorov`).
  5. Enable `cron_enabled = 1` so `prodoctorov.push_schedule` runs every 15 minutes.
