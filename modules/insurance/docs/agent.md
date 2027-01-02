# Insurance

Product module `insurance`: policy kinds, agreements, policies and a visit journal for DMS / company-paid sales. Maturity: `beta`.

Patient cash stays in the ledger. This journal stores only visits that have a counterparty or a “not paid by policy” line.

## Enable

```bash
php bin/freesaas.php module enable insurance --accept-risk --format=json
```

Permissions: `insurance.view`, `insurance.edit`.

## Tables

| Table | Role |
|-------|------|
| `base_insurance_kinds` | Policy kinds |
| `base_insurance_agreements` | Insurance agreements |
| `base_insurance_policies` | Policies (series, number, patient) |
| `base_insurance_visits` | Insurance-related visits |

## 1C

When `onec` and `onec_bit_umc` are on, optional entities `ins_kind`, `ins_agree`, `ins_policy`, `ins_visit` load from BIT.UMC. Policies load only in the identified data mode. Counterparty names need `Catalog_Контрагенты`; until then the visit keeps the 1C key.

## Human UI

- `/insurance` — policies
- `/insurance/visits` — visit journal
- `/insurance/kinds` — kinds
- `/insurance/agreements` — agreements
