# Digital employees bot (`ai_employees_bot`)

Managers watch and direct digital employees ([`ai-employees.md`](ai-employees.md)) from a **private chat** with a Max (or Telegram) bot. The module is thin: it stores nothing of its own (`tables: []`) and calls the same `ai_employees` code as the web card, so every rule (secret guard, one decision per approval, lease handling) applies in the chat too.

Hard requires: `ai_employees` ≥ 0.2.0 and `bots` ≥ 1.0.16. Maturity: alpha.

## Which bot talks

The module does not hold a token. It declares the purpose `ai_employees` (EventBus `bots.purposes.collect`); the bots registry decides ([`bots.md`](bots.md) → «Bot registry»):

- no dedicated bot pinned → the plugin runs inside the generic **staff** bot (a «Digital employees» button appears in the cabinet of managers);
- a dedicated bot with `purposes=ai_employees` → only that bot serves the plugin; pushes go out through it.

```bash
php bin/freesaas.php bot add --code=ai-employees --platform=max --audience=staff \
  --title="Digital employees" --purposes=ai_employees      # token goes via the UI or prompt, never into git
php bin/freesaas.php bot subscribe --code=ai-employees --platform=max --format=json
```

Webhook: `POST /bots/webhook/max/ai-employees`. Tokens belong in `cfg/modules/bots.ini` (gitignored) or `/bots/settings` (bots ≥ 1.0.17: «Replace token» on the bot row, «Test connection» shows Max's own response, «Send test message to me» sends one real message to your linked chat).

## Who can use it

A staff user whose messenger is **linked** (link code from the staff bot, see `bots.md`) **and** who has `ai_employees.manage`. Every update is re-authorized through `Auth::runAs` (permission can be revoked at any time); a user without the permission gets a «no access» message and nothing else. `SUPERADMIN_ACCESS` is not needed (least privilege).

Pushes go to the employee's **manager** (`MANAGER_USER_ID` on the card, field «Manager»). Without a manager, or if the manager is not linked, they go to all linked staff with `ai_employees.manage`.

## Screens (callbacks `aie:<action>[:<n>[:<x>]]`)

| Screen | What it shows / does |
|---|---|
| Home | totals (employees, online, done in 24 h), inbox counters |
| Employees | list with `⚠️N` when something waits for the manager |
| Employee card | status, presence, **what it is doing now** (running task + progress tail), questions, uncertain operations, queue, last 3 journal entries; pause/resume, emergency stop, tasks, journal, inbox, give a task |
| Tasks | open tasks of one or all employees; detail with progress; **cancel** (two-step) |
| Journal | last entries, reports opened in full |
| Inbox | pending **approvals** (approve / reject, one tap), **questions** (answer by text), **uncertain operations** (retry if it did not happen / close if it did) |
| Give a task | wizard: employee → title → description (or skip) → confirm (normal / urgent) |
| Emergency stop | confirm screen, then pause + revoke all runtime tokens (same as the card button) |

- Free text is only accepted inside a wizard step (answer, task title/description); the step lives in `BotChatState` (module `ai_employees_bot`, bound to the bot code, 30 min TTL). Any button press or `/cancel` abandons it.
- Answers are limited to 500 characters; text that looks like a secret is refused (`secret_detected`) and the step stays open.
- Two-step confirms: task cancel, emergency stop. Pause/resume and approvals are single taps.
- Every write adds a journal note **«Via Max bot: …»** with the manager's user id, besides the journal entry the domain call itself writes.
- Telegram uses the same screens; queued pushes are sent as plain text there (the drain does not set a parse mode).

## Pushes and digest

Listeners on `ai_employees.approval.requested`, `help_requested` (employee question / uncertain operation), `report.added`, `status.changed` (not to the actor who made the change). Delivery: `BotSend::enqueue` in direct mode (`chat_id` + `platform` from `base_bot_links`, `bot` = the bot serving the purpose), Max first, one platform per user. Buttons on the push open the same screens (`Approve / Reject`, `Answer`, `Retry / Close`).

Daily digest: cron `ai_employees_bot.digest` (`daily_at` = `digest_at`, read at boot). One message per manager with their employees (plus those without a manager). Deduplicated per user and day while pending.

Settings (`cfg/modules/ai_employees_bot.ini`, edited on `/ai-employees-bot`): `push_approval=1`, `push_help=1`, `push_report=0`, `push_status=1`, `digest_enabled=1`, `digest_at=09:00`.

## Agent / UI

| Op | Call |
|---|---|
| `ai_employees_bot.status` | `GET /ai-employees-bot` (JSON: serving bot per platform + webhook path, linked managers, settings) |
| `ai_employees_bot.settings.save` | `POST /ai-employees-bot` (patch: omitted keys stay) |

Director-only (`SUPERADMIN_ACCESS` + `ai_employees.manage`), like other module settings.

## Verify

```bash
php bin/freesaas.php module validate ai_employees_bot
php bin/check-ai-employees-bot.php      # grammar, text safety, digest, i18n coverage
php bin/check-bots-registry.php
php bin/smoke.php
```

Live check: link a manager (`bot link-code`), message the bot, press «Digital employees», give a task, let the runtime ask a question (`tasks.ask`) and answer it in the chat; approvals via `approvals.request`.

## Not in this release

Group chats (DM only by design), free-form commands in this bot (the staff assistant can drive the same operations through the JSON manager pages), token issue/revoke from the chat (secrets never go through a messenger), editing persona/instructions/memory from the chat.
