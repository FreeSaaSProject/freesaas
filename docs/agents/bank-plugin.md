# Bank plugin (type=`bank`)

How to add a bank or statement format without changing the `banks` hub. One **provider id** = one module. Do **not** glue UL and FL into a single module.

## Scaffold

```text
modules/banks_mybank/
  module.json          # type: bank, requires banks+ledger, catalog.categories: ["banks"]
  bootstrap.php        # BankProviders::register + optional BankStatementFormats::register
  lang/{ru,en}.php     # module.name / description / summary
  lib/MyBankClient.php # OAuth/API client (oauth kind)
  # or lib/MyFormatParser.php with sniff()+parse() (file kind)
```

`tables: []` — hub owns `base_bank_*`. `uninstall.strategy: leave_tables`.

```json
{
  "id": "banks_mybank",
  "name": "banks_mybank.module.name",
  "version": "0.1.0",
  "type": "bank",
  "requires": { "core": ">=1.0.0", "ledger": ">=1.0.0", "banks": ">=0.1.38" },
  "catalog": { "categories": ["banks", "integrations"], "maturity": "alpha", "tags": ["banks", "integration"] },
  "tables": [],
  "hooks": { "subscribe": ["banks.providers"] }
}
```

## Register (bootstrap)

**OAuth / API:**

```php
BankProviders::register('mybank_ul', [
    'module' => 'banks_mybank',
    'label_key' => 'banks_mybank.module.name',
    'kind' => 'oauth',
    'unverified' => true, // until production-proven
    'client_class' => 'MyBankClient',
]);
```

Implement the same surface as existing clients (`authorizeUrl` / `exchangeCode` / `refresh` / `listAccounts` / `fetchStatements` — mirror `TochkaClient`). Hub OAuth routes stay `/banks/oauth/{provider}/…`.

**File statement:**

```php
BankProviders::register('my_csv', [
    'module' => 'banks_mybank',
    'label_key' => 'banks_mybank.module.name',
    'kind' => 'file',
]);
BankStatementFormats::register('my_csv', [
    'label_key' => 'banks_mybank.module.name',
    'extensions' => ['csv'],
    'sniff' => [MyCsvParser::class, 'sniff'],
    'parse' => [MyCsvParser::class, 'parse'],
    'day_slack' => 3,
    'skip_purpose' => false,
]);
```

`parse()` returns `{account_number, opening_balance?, closing_balance?, period_from, period_to, txs[]}` with each tx `{external_id, dt, amount, direction, purpose, counterparty_*}`.

Ini keys stay namespaced (`mybank_ul_*`) and may live in `cfg/modules/banks.ini` or `cfg/modules/banks_mybank.ini` (hub reads plugin section first, then `banks.ini`).

**Setup wizard / hub cards:** subscribe to `banks.setup.steps` (return step rows via `BanksSetupWizard::step` / `stepsOauthSimple`), optional `banks.setup.auto_complete`, and `banks.hub.panels` for extra cards on `/banks` (e.g. sandbox/prod integrations). Do not hardcode brand steps into the hub.

## Enable / smoke

```bash
php bin/freesaas.php module enable banks_mybank --accept-risk --format=json
php bin/freesaas.php module validate banks_mybank
# OAuth: /banks → Connect; File: /banks?tab=import → bind → upload
```

Private instance packs need not PR the monorepo; regenerate `modules-catalog.json` only for shared catalog visibility.

## Existing plugins

| Module | Provider id | Kind |
|--------|-------------|------|
| `banks_tochka` | `tochka` | oauth |
| `banks_alfa_ul` | `alfa_ul` | oauth |
| `banks_alfa_fl` | `alfa_fl` | oauth (alpha) |
| `banks_tbank_ul` / `_fl` | `tbank_ul` / `tbank_fl` | oauth |
| `banks_sber_ul` / `_fl` | `sber_ul` / `sber_fl` | oauth |
| `banks_1c_file` | `1c_client_bank` | file (+ `mail.inbound.route`) |
| `banks_card_csv` | `card_csv` | file (was `psb_card`) |
| `banks_csv` | `bank_csv` | file (was `tochka_csv`) |

See also [`banks.md`](banks.md).
