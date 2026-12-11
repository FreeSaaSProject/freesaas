# Yandex Maps / Yandex Business (`yandex_maps`)

Alpha integration module connecting FreeSaaS with **Yandex Maps / Yandex Business**:

- **Price-list export (works immediately, no partner contract):**
  - Public YML feed `GET /yandex-maps/feed.xml` (optional `?branch_id=&token=`) for automatic price-list updates in Yandex Business.
  - Manual CSV export `GET /yandex-maps/export.csv` (`yandex_maps.view`) for uploading into Yandex Business cabinet.
  - Per-service overrides (`EXPORT_ENABLED`, `CUSTOM_TITLE`, `CUSTOM_DESC`) in `base_yandex_maps_services`.
- **Online booking via storefront (`sites` + `booking`):**
  - Ready-to-paste booking URLs on `/yandex-maps` and inside YML `<url>` tags: `/cart?utm_source=yandex_maps&utm_medium=maps&branch_id=...&product_id=...`.
  - Storefront `/cart` automatically selects the branch, adds the service to cart, and stores UTM attribution.
- **Partner Booking API scaffold (`stub` / `live`):**
  - Outbound (`YandexScheduleExporter`): collects free slots via `BookingAvailability::forDay()` over `horizon_days` and pushes via `YandexPartnerClient` (`yandex_maps.push_schedule` cron).
  - Inbound (`POST /yandex-maps/webhook`): validates `X-Yandex-Maps-Secret` (or `X-Webhook-Secret`), creates orders via `BookingBook::createOrder(['source' => 'yandex_maps'])` and cancels via `OrdersRepository::cancelForClient()`, idempotent by `EXTERNAL_APPOINTMENT_ID`.
- **Storefront widget:** `YandexMapsWidget::reviewsHtml($branchId)`.
