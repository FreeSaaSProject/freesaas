# Polls

Product module `polls`: Enable to define reusable polls. Soft procedures/catalog. Required by poll_invites. Universal — not spa-specific; pair with poll_invites for staff fill. Catalog maturity: `beta`.

## Enable

```bash
php bin/freesaas.php module enable polls --accept-risk --format=json
```

Or `[modules] polls=1` in `cfg/config.ini`.

Permissions: `polls.view`, `polls.edit`.

## Dependencies

- Requires: `core` >=0.3.0
- Soft: `procedures` >=0.1.0, `catalog` >=0.1.0, `poll_invites` >=0.2.0, `crm` >=0.6.0 (invite button and `polls.create_brief` invite modes)

## Tables

| Table | Role |
|-------|------|
| `base_polls` | Owned by `polls` |

Exclusive ownership in `module.json` → `tables` (uninstall DROP).

## Human UI

- `/polls` — poll definition tree. A root poll card has **Create invite** (`/poll-invites/new?id_poll={id}`) when `poll_invites` is enabled, the poll is enabled and the user has `poll_invites.edit`.
- Root templates can bind to CRM **company** and/or **project** via `base_poll_scopes` (edit UI / `polls.scope_attach` / `polls.scope_detach`). Unscoped = general (every deal). Deal poll picker shows general + company match + projects linked to the deal.

| Path | Permission |
|------|------------|
| `/polls` | `—` |

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops` (2 ops).

| Op | Method | Path |
|----|--------|------|
| `polls.list` | GET | `/polls` |
| `polls.get` | GET | `/polls/{id}/edit` (node + children) |
| `polls.create` | POST | `/polls/new` (`el_type` 0 root / 1 question / 2 option, `pid`, `name`, `descr_site`, `num`, `multy_opts`, `req_text_len`, `next_qid`, `ans_end_poll`) |
| `polls.create_brief` | POST | `/polls/create-brief` (root + questions + options in one transaction; optional invite: `send_to_deal_id` or `create_invite=1`; returns `poll_id`, `question_ids`, `answer_ids`, `invite_id`, `code`, `url`) |
| `polls.update` | POST | `/polls/{id}/edit` — JSON = PATCH (only changed keys) |
| `polls.delete` | POST | `/polls/{id}/edit` `action=delete` |

**One-call brief (preferred):** `polls.create_brief` with `name`, `descr_site`, `questions[]` (each: `name`, optional `descr_site`, `multy_opts`, `free_text`, `options[]`). Add `send_to_deal_id` (CRM deal, needs `crm.edit`) or `create_invite=1` (standalone link, optional `client_id`) to get the public link in the same response. If the invite step fails, the poll is already saved and the error carries `poll_id`.

**Build a questionnaire step by step:** create root (`el_type=0`, `descr_site` = intro for respondents) → questions (`el_type=1`, `pid=root`, `num` order) → options (`el_type=2`, `pid=question`). Question types: **open text** = question with no options; **single** / **multiple** choice (`multy_opts`); **choice + comment** = `free_text=1` (stored as `req_text_len ≥ 1`; UI checkbox "Field for own answer"). Options named "Other" / "Own option" / "Other" get a text box automatically (`PollsRepository::isOtherOption`). Mix open questions in — choice-only questionnaires lose the respondent's own words. Send it to a CRM contact with `crm.deals.send_poll` (public link `/q/{code}`).

```bash
curl -sS -b jar.txt 'https://example/polls?format=json'
```

## Notes

- Universal; delivery channels via EventBus / poll_invites.
