# Notifications and confirmations (`notify`)

Alpha module: event catalog + JSON recipes + template library + delivery journal + confirmation tasks + cascade. Soft-depends on `bots`, `mail`, `sms`, `calendar`.

## Concepts

- Domain modules register events on `notify.catalog` and emit `notify.event` (or answer `notify.scan` for timed stages).
- Rules in `base_notify_rules` are stored recipes: recipients, channels (`bot|telegram|max|email|sms|inapp`), role (`remind|confirm|prep|aftercare`), match, cascade, confirm stages.
- `bot` fans out to every linked messenger. `telegram` and `max` are one-messenger cascade steps. Target `platform` filters a group chat or the `bot` channel. Save and the rule form drop a Bot+Telegram/MAX mix. Calendar publishes visit facts only while `notify` is enabled.
- Delivery is a property of each recipient (`targets[].strategy`): `all`, `first_available` or `cascade` (channels one by one, in list order). Cascade waits, both on `/notify/settings`: `cascade_wait_min` (default 15) for delivery; a delivered **question** moves on after `answer_wait_min` (default 60) without an answer. An answer stops it. Steps run on `notify.tick` (every 5 minutes). The final step's outcome closes the run.
- `inapp` only writes a journal row: nobody sees a message. The form calls it «send to nobody, journal only»; do not use it to alert staff.
- Outcome buttons: staff see the result (`notify.outcome.*`, «Confirmed»), a client answers in the first person (`notify.outcome.client.*`, «I will come»).
- Event definition keys for the form: `timing` (`before|after|now` — which direction the time field offers), `role`, field `options_from` (`notify.options` list for a picker).
- Agent cycle: `GET /agent/notify/legend` → `POST .../recipes/validate` → `POST .../recipes/test` (dry-run) → `POST .../recipes/save` after confirm. Scan facts come from owning modules (`notify.scan`), never from BI SQL.
- One visit + one remind/confirm slot = one client message. A service match beats a type match; type beats the visit-wide rule. Prep/aftercare merge and do not compete with remind.
- Deliveries are journaled in `base_notify_deliveries` with `CLIENT_ID` (about) and `RCPT_KIND`/`RCPT_ID` (to whom).
- Confirm tasks live in `base_notify_tasks`; group buttons use callback `nt:<taskId>:<outcome>` via `bots.inbound`.

## Staff UI

| Path | Permission |
|------|------------|
| `/notify/rules` `/notify/templates` | `notify.manage` + SUPERADMIN |
| `/notify/journal` | `notify.journal` |
| `/notify/tasks` | `notify.tasks.view` / resolve |
| `/notify/settings` | `notify.manage` + SUPERADMIN |
| `/notify/send` | `notify.send` |

Time limits: a rule may be at most 90 days from its event (`NotifyEngine::MAX_OFFSET`); the scan window follows the farthest stage of each event.

The rule form shows only the fields the current choices need; the server re-renders it (`form=1` + `refresh=<step>`, nothing saved) and prints the result in words (`NotifyText::describe`). JSON is on `?view=json` (`recipe_json` on save). `/notify/send` finds the client, employee or group by name and lists only channels that can reach them, with the reason for the others.

## Agent token (`app.agent_token`)

| Method | Path |
|--------|------|
| GET | `/agent/notify/status` |
| GET | `/agent/notify/catalog` |
| GET | `/agent/notify/rules` |
| GET | `/agent/notify/rules/get?id=` |
| POST | `/agent/notify/rules/save` |
| POST | `/agent/notify/rules/delete` |
| POST | `/agent/notify/rules/test` |
| GET/POST | `/agent/notify/settings` |
| GET | `/agent/notify/chats` |
| GET | `/agent/notify/journal` |
| GET | `/agent/notify/tasks` |
| POST | `/agent/notify/tasks/resolve` |
| POST | `/agent/notify/send` |
| GET | `/agent/notify/presets` |
| POST | `/agent/notify/presets/apply` |
| GET | `/agent/notify/legend` |
| GET | `/agent/notify/recipes` `/agent/notify/recipes/get` |
| POST | `/agent/notify/recipes/validate` `/save` `/delete` `/test` `/shipped` |
| GET | `/agent/notify/templates` `/agent/notify/templates/get` |
| POST | `/agent/notify/templates/validate` `/preview` `/save` |

Session `agent.ops` mirror the staff UI paths in `module.json`. Token twins are listed as `notify.token.*`.

## Ready-made scenarios

`/notify/rules` → «Ready-made scenarios» shows one card per scenario: shipped visit recipes (`modules/calendar/recipes/notify/*.json`, `POST /agent/notify/recipes/shipped` with `recipe`) and the packs below (`POST /agent/notify/presets/apply`):

| pack | needs | events |
|------|-------|--------|
| `orders_group` | chat | created + client cancel |
| `orders_confirm` | chat | confirm stages |
| `procedures_operator` | — | created/updated → operator |
| `vacations_group` | chat | remind |
| `backups_ops` | chat and/or staff | failed/succeeded/stale |
| `edge_ops` | chat and/or staff | down/up |
| `payments_issuers` | — | day payroll → issuer |
| `video_alerts` | chat | alert |

`pack=all_satisfied` applies every pack whose recipients are present. Re-runs are idempotent by `RECIPE_ID` (`<pack>.<event>`), so renaming a rule does not create a copy. Prefer packs after (or instead of) `data-migrate … legacy_settings` on a greenfield instance.

## Enable

```bash
php bin/freesaas.php module enable notify --accept-risk
php bin/freesaas.php migrate run --module=notify
php bin/freesaas.php data-migrate run --module=notify --id=legacy_settings
```

## Cron

`notify.tick` every 5 minutes (host `*/5` → `/cron/tick`): scan timed confirm stages, retries, escalations, sync delivery status from bot/mail queues.

## Producers (when notify is enabled)

| Module | Events | Legacy fallback |
|--------|--------|-----------------|
| `calendar` | created/updated/cancelled/remind/prep/confirm/noshow/aftercare | — |
| `orders` | created/updated/cancelled/completed/confirm | `OrdersMaxNotify` |
| `procedures` | created/updated/cancelled | `ProcedureBotNotify` |
| `vacations` | `vacations.remind` | `VacationsGroupNotify` BotSend |
| `backups` | failed/succeeded/stale/test | `BackupNotify` bots |
| `core` | `core.edge_*` | `EdgeHostsNotify` bots |
| `video` | `video.alert` | `bots.send` channel |
| `payments` | day payroll request/cancel | `DayPayroll` BotSend to issuers |

Habit reminders (`MyTasksHabits`) stay on BotSend (interactive reply keyboards).

## Client history

Client card (`clients.view.profile`): two tabs — deliveries **to** the client (`RCPT_KIND=client`) and **about** the client (`CLIENT_ID`).
