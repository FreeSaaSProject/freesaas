# 1C configuration plugins

A plugin teaches the [1C hub](onec.md) one configuration family: which OData objects to read, which fields of them,
how each field is classified for privacy, and how a record becomes an import row. The hub owns everything else
(connection, transport, cursors, journal, pseudonymization, sink, outbox). A plugin that can write back implements
`OnecWritable` (`usesHttpApi()` and `push()`); accounting does not. `usesHttpApi()` is true when write-back
goes through a separate HTTP publication (dentistry `/hs/api/v1/`) and the connection then needs clinic id,
HTTP base and API key.

Shipped (**draft**: names are plausible 1C naming, not yet checked against a real base):

| module | covers | notes |
|--------|--------|-------|
| `onec_bit_umc` | BIT.UMC: patients from sales and the Clients catalog, staff from `Catalog_Сотрудники`, services from `Catalog_Номенклатура`, visits/payments/refunds from `Document_ОказаниеУслуг`, appointments from `Document_Заявка` | names checked against BIT.UMC KORP 2.1.25 `$metadata`; push writes the Clients catalog and appointments over OData when the connection enables it |
| `onec_buh` | 1C:Accounting: cash and bank documents → ledger | expense cash orders on by default; bank documents and income **off** (double counting with the medical system / the `banks` module); payment purposes (free text) never requested; pull only |
| `onec_stoma` | 1C:Medicine. Dentistry: patients, staff, services, visits | OData pull (draft names); push uses the official HTTP booking API `/hs/api/v1/` |

## Module shape

`modules/<id>/` with `type: "onec"`, `requires: {"core": …, "onec": ">=0.2.0"}` for a writable plugin
(`>=0.1.0` is enough for pull-only), `tables: []`,
`uninstall.strategy: leave_tables`, catalog maturity `alpha`/`beta`, `lang/{ru,en,zh}.php` with
`<id>.module.name|description|summary`, and:

```php
// bootstrap.php
require_once base_path('modules/onec/lib/OnecConfigurations.php');
require_once __DIR__ . '/lib/MyConfiguration.php';
OnecConfigurations::register(new MyConfiguration(), '<id>');
```

(Alternative: answer EventBus `onec.configurations`, payload `configurations`.) The class implements
`OnecConfiguration` (`modules/onec/lib/OnecConfiguration.php`):

| method | purpose |
|--------|---------|
| `id()` | stable id, `^[a-z0-9_]{2,32}$`, equals the module id |
| `labelKey()` | i18n key of the name |
| `draft()` | true until checked against a real database; the hub shows a warning |
| `sniff(array $entitySets)` | does `$metadata` look like this configuration |
| `entities()` | entity definitions (below) |
| `map(string $entity, array $fields)` | projected record → row for `ImportApply`, or `null` to skip |
| `fixtures()` | synthetic records per entity set: **fake data only** — they feed tests, the simulator and acceptance |
| `usesHttpApi()` / `push()` (optional, `OnecWritable`) | `usesHttpApi()` asks the connection for HTTP credentials; `push()` writes one outbox row back to 1C and returns `{ok, ext_id, error}` with an error **code** |

## Entity definition

```php
'visit' => [
    'sink'    => 'procedure',   // client | staff | service | procedure | cash_move | refund
    'set'     => 'Document_Прием',
    'key'     => 'Ref_Key',     // source field with the external id
    'cursor'  => ['type' => 'datetime', 'field' => 'Date'],   // or ['type' => 'full', 'refresh_hours' => 24]
    'default' => true,          // loaded unless the connection narrows the list (false: opt-in)
    'ledger'  => null,          // cash_move: 'in' | 'out'; refund: 'refund'; null otherwise
    'fields'  => [
        'phone' => ['src' => 'Телефон', 'class' => 'personal', 'pseudo' => 'input'],
    ],
],
```

Field keys (canonical names) are `^[a-z_]{2,40}$`; `src` names allow letters (incl. Cyrillic), digits, `_`, `.`.

Per field:

- `class`: `public` · `internal` · `personal` · `health` · `financial` — what the value is.
- `pseudo` — what the pseudonymized data mode may do with it:
  - `keep` — passes as is (catalogue names and prices, dates, amounts, opaque references);
  - `input` — requested **only** so the import hub can tokenise or generalise it (phone, birth date); never stored raw;
  - `drop` — not requested at all in that mode (names, addresses, free text).
- optional `'default' => false` — never requested (use it to document a field that is deliberately left out);
  `'optin' => 'keep_staff_names'` — requested in the pseudonymized mode only when the director chose to keep doctor names.

**Contract rules** (`OnecConfigurations::validate`, enforced by the hub and by `bin/check-onec-plugins.php`):
a `personal` or `health` field cannot be `keep`; a `health` field must be `drop`; a canonical key from
`ImportMinimizer::DENY` (name, phone, address, passport, …) cannot be `keep` (the one exception is a `public`
`name` of a `service`); cash sinks need `ledger`, other sinks must not have it; every fixture set must belong to an
entity; an invalid plugin is never synced.

A field that is not listed is **never requested and never read**, even if a careless server returns it.

## `map()`

Receives `external_id` plus the canonical keys that were actually requested (in pseudonymized mode `name` is absent —
handle that). Return the row the sink expects:

| sink | required | useful |
|------|----------|--------|
| `client` | `external_id` | `name`, `phone`, `birthday` (`YYYY-MM-DD`), `gender` (1 male, 0 female), `enabled` |
| `staff` | `external_id` | `name`, `enabled` |
| `service` | `external_id`, `name` | `price`, `time_sec`, `enabled` |
| `procedure` | `external_id`, `dtstart` | `dtend`, `summ`, `client_external_id`, `staff_external_id`, `service_external_id` |
| `cash_move`, `refund` | `external_id`, `summ`, `dt` | amount positive; the hub adds account, type and direction from the connection and the entity's `ledger` |

Skip (return `null`) unposted and deleted documents. Helpers in `OnecValue`: `ts`, `date`, `bool`, `gender`,
`amount`. Never put an identifying value into a key that is not part of the contract; `map()` must not throw on junk
(the check feeds it empty, malformed and oversized input).

## Overrides

The real names of a configuration's objects are only known from its `$metadata`. A director or an agent may write
`var/onec/overrides/<plugin id>.json`:

```json
{"entities": {"patient": {"set": "Catalog_Patients", "key": "Ref_Key", "cursor_field": "Date",
                          "fields": {"phone": "MobilePhone"}}}}
```

Overrides can rename the entity set, the key, the datetime cursor field and the source name of a field the plugin
**already lists**. They cannot add a field, change `class`/`pseudo`/`default`/`optin`, or switch the allowlist off.
Names are validated (letters, digits, `_`, `.`).

## Acceptance of a draft plugin

1. Connect a **test** copy of the base; **Test** → missing sets show up immediately.
2. Fix names through overrides (or send the correction upstream).
3. **Dry run**; compare counts and a few records with 1C's own reports. Money first: totals per day against the
   cash book.
4. Switch `draft()` to `false` only in the plugin source, after steps 1–3 on a real base.

## Checks

```bash
php bin/check-onec-plugins.php   # every plugin found by module.json type=onec
php bin/check-onec-hub.php       # the hub pipeline (uses the BIT.UMC fixtures)
```
