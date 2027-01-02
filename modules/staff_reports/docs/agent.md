# Staff reports

Product module `staff_reports`: Enable for daily staff quality scoring. Requires audio, audio_dicts, comments, procedures. Soft audio_reports/pipeline/contracts/audio_llm. Generate via /staff-reports/generate or Re-® flows. Catalog maturity: `beta`.

## Enable

```bash
php bin/freesaas.php module enable staff_reports --accept-risk --format=json
```

Or `[modules] staff_reports=1` in `cfg/config.ini`.

Permissions: `staff_reports.view`, `staff_reports.edit`.

## Dependencies

- Requires: `core` >=0.3.0, `audio` >=0.1.0, `audio_dicts` >=0.1.0, `comments` >=0.1.0, `procedures` >=0.1.0
- Soft: `audio_reports` >=0.2.0, `audio_pipeline` >=0.1.0, `contracts` >=0.1.0, `audio_llm` >=0.1.0, `bots`, `workweeks`

## Tables

| Table | Role |
|-------|------|
| `base_staff_report_profiles` | Owned by `staff_reports` |

Exclusive ownership in `module.json` → `tables` (uninstall DROP).

## Human UI

- `/staff-reports/generate` — generate day quality reports (traffic lights).
- `/staff-reports/day` — read published day reports.
- `/staff-reports/profiles` — profiles by position (superadmin save).
- Rewards markers also on `/audio/calendar` when audio_reports on.

| Path | Permission |
|------|------------|
| `/staff-reports/generate` | `—` |

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops` (6 ops).

| Op | Method | Path |
|----|--------|------|
| `staff_reports.generate` | GET | `/staff-reports/generate` |
| `staff_reports.day` | GET | `/staff-reports/day` |
| `staff_reports.profiles.list` | GET | `/staff-reports/profiles` |
| `staff_reports.profiles.get` | GET | `/staff-reports/profiles` |
| `staff_reports.profiles.save` | POST | `/staff-reports/profiles` |
| `staff_reports.rewards` | GET | `/staff-reports/rewards` |

```bash
curl -sS -b jar.txt 'https://example/staff-reports/generate?format=json'
curl -sS -b jar.txt 'https://example/staff-reports/day?format=json'
```

## Staff bot

Soft `bots` (+ `workweeks` for shift list). Cabinet plugin id `audio_reports`:

- On-demand: pick a recent shift → compact `/audio/calendar/day-report` text (header + quality), not the standing ticket.
- Push: after publish when `parseStatus.is_ready`, if `bot_push_enabled` (publisher on `/audio/settings`). Dedupe `staff_report:{emp}:{date}:sum{offerSum}` — re-sends when reward sum changes (e.g. dictionary enrichment reparse).

## Notes

- Requires audio + audio_dicts + comments + procedures.
- Re-publish of a day (late records, Cron day drain, Re-®) updates the existing day comment in place.
- **Reward sum unchanged:** report text may update; ticket read marks stay; PRICE_OFFER child is left alone.
- **Reward sum changed:** clear ticket read marks. No settlement → update PRICE_OFFER in place (work accept kept). Settlement exists with a different sum → delete that `base_payments` row (and move links), disable the old offer, create a **new** PRICE_OFFER (needs accept work again). Revoke (sum→0) disables the offer and deletes a linked settlement.
- On news view, contracts batch-checks linked settlements (`comments.visible` → one payments query); red warning when payment sum ≠ offer.
- Day-bonus amounts and traffic lights come from scripts (`DAY_BONUS` / part `GATE_*` / root `DAY_GATES` for hours/starts). Unique bracelet scans are a script part (`COND_TYPE=term_scan_unique`); gone when term_scans off. Not the removed calendar BONUS TIME path.
