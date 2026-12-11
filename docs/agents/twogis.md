# 2GIS / 2GIS Pro (`twogis`)

Alpha integration module connecting FreeSaaS with **2GIS / 2GIS Pro**:

- **Price-list export (works immediately, no partner contract):**
  - Public YML feed `GET /twogis/feed.xml` (optional `?branch_id=&token=`) for automatic price-list updates in 2GIS Pro.
  - Manual CSV export `GET /twogis/export.csv` (`twogis.view`) for uploading into 2GIS cabinet.
  - Per-service overrides (`EXPORT_ENABLED`, `CUSTOM_TITLE`, `CUSTOM_DESC`) in `base_twogis_services`.
- **Online booking via storefront (`sites` + `booking`):**
  - Ready-to-paste booking URLs on `/twogis` and inside YML `<url>` tags: `/cart?utm_source=2gis&utm_medium=maps&branch_id=...&product_id=...`.
  - Storefront `/cart` automatically selects the branch, adds the service to cart, and stores UTM attribution.
- **Partner Booking API scaffold (`stub` / `live`):**
  - Outbound (`TwogisScheduleExporter`): collects free slots via `BookingAvailability::forDay()` over `horizon_days` and pushes via `TwogisPartnerClient` (`twogis.push_schedule` cron).
  - Inbound (`POST /twogis/webhook`): validates `X-Twogis-Secret` (or `X-Webhook-Secret`), creates orders via `BookingBook::createOrder(['source' => 'twogis'])` and cancels via `OrdersRepository::cancelForClient()`, idempotent by `EXTERNAL_APPOINTMENT_ID`.
- **Storefront widget:** `TwogisWidget::reviewsHtml($branchId)`.
