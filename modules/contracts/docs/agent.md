# Contracts

Product module `contracts`: internal team settlements — assign tasks with a price and deadline, accept the work, and pay the executor. Hard-requires comments and news. Soft-used by payments (pay CTA) and staff_reports/audio_llm. Catalog maturity: `release`.

## Enable

```bash
php bin/freesaas.php module enable contracts --accept-risk --format=json
```

Or `[modules] contracts=1` in `cfg/config.ini`.

Permissions: `contracts.list`, `contracts.manage` (list UI). Ticket actions (`/contracts/action`) need a logged-in session only; ACL is `IS_ACCEPTOR` / ticket acceptor / `CONTROL_ACCESS` inside `availableActions` (not `contracts.manage`).

## Dependencies

- Requires: `core` >=0.3.0, `comments` >=0.1.0
- Soft: `payments` (payroll settings: `deadline_penalty`, `auto_pay_on_work_accept`, `auto_pay_on_audio_contract`)

## Human UI

- `/contracts` — offers/contracts list and actions.
- Deadline penalty and related payroll knobs: `/payments/settings` (superadmin). Legacy `/contracts/settings` redirects there when payments is on.

| Path | Permission |
|------|------------|
| `/contracts` | `contracts.list` |
| `/contracts/settings` | redirect → `/payments/settings` (`SUPERADMIN_ACCESS`) |

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops` (2 ops). Settings: `payments.settings.get` / `payments.settings.update` (`deadline_penalty` when contracts is enabled).

| Op | Method | Path |
|----|--------|------|
| `contracts.list` | GET | `/contracts` |
| `contracts.action` | POST | `/contracts/action` |

```bash
curl -sS -b jar.txt 'https://example/contracts?format=json'
curl -sS -b jar.txt 'https://example/payments/settings?format=json'
```

## Notes

- Depends on `core` + `comments`.
- Payments module can show pay CTA when enabled.
- `cfg/modules/contracts.ini` → `[contracts] deadline_penalty` is written from `/payments/settings`.
- Overdue new offers: acceptor (or `CONTROL_ACCESS`) can POST `action=extend_deadline` to set `DT_DEADLINE` to end of today; offer author cannot. Does **not** require `contracts.manage` — user flag "Can accept tasks (contracts)" (`IS_ACCEPTOR`) is enough.
- Payroll `/payments/settings`: `auto_pay_on_work_accept` (settlement after accept work) and `auto_pay_on_audio_contract` (staff_reports / cyclic LLM → work accept + sync settlement: create / update sum / delete if cleared). Both default off in `payments.ini`.
