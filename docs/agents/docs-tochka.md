# docs_tochka — Docs → Tochka Invoice bridge

Alpha product bridge: push FreeSaaS `docs` invoice instances to **Tochka Bank Invoice API** (`ManageInvoiceData`). Does **not** extend the thin `banks_tochka` bank plugin (OAuth + statements only).

## Why a separate module

| Layer | Role |
|-------|------|
| `banks_tochka` | Open Banking: consent, accounts, statement sync into ledger |
| `docs` | Org requisites `{org.*}`, invoice templates, neutral EventBus `docs.instance.actions` / `sections` |
| `docs_tochka` | Invoice REST client, journal `base_docs_tochka_invoices`, CTA on invoice card |

Soft “everything in banks_tochka” would violate the [bank-plugin](bank-plugin.md) contract. Putting Tochka inside `docs` would hardcode a vendor into the hub.

## MCP vs API vs EDO

- **Tochka MCP** (`https://api.tochka.com/mcp`): 6 tools (companies, accounts, balance, statement, payment-for-sign). **No invoices.** Not a product driver here.
- **Invoice REST**: Create/Get/Delete invoice, PDF, email, payment status, closing docs. Edit = delete + recreate.
- **EDO / Diadoc roaming**: bank UI «Документооборот» only — **no** “send to Diadoc” API method. FreeSaaS does not promise end-to-end EDO.

## Enable

```bash
php bin/freesaas.php module enable banks_tochka --accept-risk --format=json   # if not already
php bin/freesaas.php module enable docs_tochka --accept-risk --format=json
php bin/freesaas.php migrate run --module=docs_tochka --format=json
cp modules/docs_tochka/config.example.ini cfg/modules/docs_tochka.ini
```

Configure `/docs-tochka/settings` (superadmin): `customer_code`, `account_id`, optional `invoice_jwt` (ManageInvoiceData), optional banks `connection_id`.

Org VAT default: `/documents/settings` → **VAT (Russia)** `vat_nds_kind` (maps 1:1 to Tochka `ndsKind`; historical `nds_20` → `nds_22` on push).

## Staff flow

1. Create/fill a docs instance with `kind=invoice`, line items, CRM company with INN.
2. Button **Push to Tochka** (EventBus action) → `documentId` in journal + section on the card.
3. **Refresh payment status** when needed.
4. Sign / EDO in the bank UI if required.

## Agent ops

See `modules/docs_tochka/module.json` → `agent.ops`: `docs_tochka.status`, `settings.get|save`, `push`, `refresh`.

## Multi-ЮЛ

One `{org.*}` per FreeSaaS instance today. Branches are locations, not legal entities. Multi-issuer is a later track; keep reading org only via `DocsConfig::org()`.
