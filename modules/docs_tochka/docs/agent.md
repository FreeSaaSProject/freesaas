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

Setup wizard: **Documents → Tochka invoices** (`/docs-tochka/status`, actions are superadmin-only):

1. Tochka connection from `/banks/setup/tochka`.
2. `ManageInvoiceData`: `docs_tochka` adds it to new consents via `banks_tochka.consent.permissions`. An older connection is re-confirmed in place (`BankOAuth::reauthorize`), keeping its account links. Granted permissions are read with the user access token, with a read-only Invoice API probe as fallback. Fallback: a JWT key from the online bank (stored as `invoice_jwt_token`, legacy `invoice_jwt` still read).
3. Company and settlement account picked from Tochka; `customer_code` and `account_id` are saved together.
4. An enabled docs template of kind `invoice`.

`/docs-tochka/settings` offers the same pickers plus manual values under Advanced.

Org VAT default: `/documents/settings` → **VAT (Russia)** `vat_nds_kind` (maps 1:1 to Tochka `ndsKind`; historical `nds_20` → `nds_22` on push).

## Staff flow

1. Create/fill a docs instance with `kind=invoice`, line items and a buyer: a CRM company with INN chosen in the document form.
2. Button **Push to Tochka** (EventBus action; saves pending form edits first via `DocsInstanceForm::savePending`) → `documentId` in journal + section on the card.
3. **Refresh payment status** when needed.
4. **Act / UPD**: from the issued invoice card (linked to that invoice) or from a docs instance with `kind=act` (`act_no`, `act_date`, `basis`, `items`). UPD function is `dop` without VAT, otherwise `schfdop`. Stored in `base_docs_tochka_closing`.
5. **Download PDF** for the invoice, act or UPD.
6. Sign / EDO in the bank UI if required. Contracts and other free-form documents have no Tochka API.

## Agent ops

See `modules/docs_tochka/module.json` → `agent.ops`: `docs_tochka.status` (steps, accounts, journal), `setup` (wizard actions), `settings.get|save`, `push`, `refresh`, `closing` (`kind=act|upd`), `pdf` (`kind=invoice|act|upd`, returns `content_base64`).

## Multi-ЮЛ

One `{org.*}` per FreeSaaS instance today. Branches are locations, not legal entities. Multi-issuer is a later track; keep reading org only via `DocsConfig::org()`.
