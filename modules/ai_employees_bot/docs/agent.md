# Digital employees bot (`ai_employees_bot`)

Managers watch and direct digital employees ([`ai-employees.md`](ai-employees.md)) from a **private chat** with a Max (or Telegram) bot. The module is thin: it stores nothing of its own (`tables: []`) and calls the same `ai_employees` code as the web card, so every rule (secret guard, one decision per approval, lease handling) applies in the chat too.

Hard requires: `ai_employees` ≥ 0.3.0 and `bots` ≥ 1.0.16. Maturity: alpha.

## Which bot talks

The module does not hold a token. It declares the purpose `ai_employees` (EventBus `bots.purposes.collect`); the bots registry decides ([`bots.md`](bots.md) → «Bot registry»):

- no dedicated bot pinned → the plugin runs inside the generic **staff** bot (a «Digital employees» button appears in the cabinet of managers);
- a dedicated bot with `purposes=ai_employees` → only that bot serves the plugin; pushes go out through it.

```bash
php bin/freesaas.php bots add --code=ai-employees --platform=max --audience=staff \
  --title="Digital employees" --purposes=ai_employees      # token goes via the UI or prompt, never into git
php bin/freesaas.php bots subscribe --code=ai-employees --platform=max --format=json
```

Webhook: `POST /bots/webhook/max/ai-employees`. Tokens belong in `cfg/modules/bots.ini` (gitignored) or `/bots/settings` (bots ≥ 1.0.17: «Replace token» on the bot row, «Test connection» shows Max's own response, «Send test message to me» sends one real message to your linked chat).

## Who can use it

A staff user whose messenger is **linked** (link code from the staff bot, see `bots.md`) **and** who has `ai_employees.manage`. Every update is re-authorized through `Auth::runAs` (permission can be revoked at any time); a user without the permission gets a «no access» message and nothing else. `SUPERADMIN_ACCESS` is not needed (least privilege).

Pushes go to the employee's **manager** (`MANAGER_USER_ID` on the card, field «Manager»). Without a manager, or if the manager is not linked, they go to all linked staff with `ai_employees.manage`.

## Screens (callbacks `aie:<action>[:<n>[:<x>]]`)

Every UI and push message ends with a **Menu** button (`callback_data=cabinet`, same as the staff bot) so the manager can always leave a deep screen.

| Screen | What it shows / does |
|---|---|
| Home | totals (employees, online, done in 24 h), inbox counters; exclusive-bot hint; «Resume log» when debug is paused |
| Employees | list with `⚠️N` when something waits for the manager |
| Employee card | status, presence, **what it is doing now**, questions, uncertain ops, queue, journal; pause/resume, emergency stop, tasks, journal, inbox, write |
| Tasks | open tasks of one or all employees; detail with progress; **cancel** (two-step) |
| Journal | last entries, reports opened in full |
| Inbox | pending **approvals** (approve / reject), **questions** (answer by text), **uncertain operations** (retry / close) |
| Chat («💬 Write» on the card) | dialog mode when several employees exist; see below |
| Emergency stop | confirm screen, then pause + revoke all runtime tokens |

There is **no** «Give a task» button. Assign with text: `Прими задачу …` / `Take task …` (see below). Old inline `aie:g|gs|gc` buttons open home with a short notice.

- Free text is accepted inside a wizard step (answer), in chat mode, or as a message on a dedicated bot; the step lives in `BotChatState` (30 min TTL). Any button press or `/cancel` abandons it.
- Answers are limited to 500 characters; text that looks like a secret is refused (`secret_detected`).
- Every write adds a journal note **«Via Max bot: …»** with the manager's user id.

## Chat and tasks on a dedicated bot

Requires `ai_employees` ≥ 0.3.0 (migration `004_task_chat_source`).

**Exclusive** = dedicated bot and exactly one chat target for this manager (own employees → unassigned → all active/paused). Then every plain message goes to that employee immediately — no «Write» button required:

- prefix `Прими задачу …` / `Take task …` (case-insensitive) → `AiEmpTasks::create` (`source=manager_bot`, title = first line, body = rest);
- anything else → `chat_send` (`source=manager_chat`, priority 90).

Several targets: free text opens «Who should get this?» (`cw`); a task-prefix message is stored as a pending assign until the manager picks.

- The runtime answers chat with **`tasks.complete(result_md=…)`** → `ai_employees.chat.reply` → bot delivers `result_md` to the asker. Delivery calls `BotDrain::run(5)` right after enqueue (no wait for the 5‑minute cron).
- No runtime / no push host = the message waits in the queue like any other task.

## Pushes and digest

Listeners on `ai_employees.approval.requested`, `help_requested`, `report.added`, `status.changed`, `chat.reply`. Delivery: `BotSend::enqueue` + immediate `BotDrain::run(5)`. Buttons open the same screens; every push also carries **Menu**.

Daily digest: cron `ai_employees_bot.digest` (`daily_at` = `digest_at`).

Settings (`cfg/modules/ai_employees_bot.ini`, `/ai-employees-bot`): `push_approval`, `push_help`, `push_report`, `push_status`, `digest_enabled`, `digest_at`, **`debug_chat`**.

## Debug log to chat

When `debug_chat=1`, a debounced trail of FreeSaaS events (`task.pushed`, `chat.reply`, help/approvals/reports/status/wake/answered) is posted to the manager's messenger:

- **leading + trailing 20 s**: first line after a quiet period goes out at once; a burst is glued into one message;
- durable messages with **Stop log** (`aie:dlog:0`) and Menu on every batch;
- pause is per manager until **Resume log** on home (`aie:dlog:1`);
- cron `ai_employees_bot.debug_flush` every 1 min drains trailing buffers (webhooks also flush on activity).

Hermes stdout from the Mac is not mirrored here (needs a separate Mac→FreeSaaS channel).

## Agent / UI

| Op | Call |
|---|---|
| `ai_employees_bot.status` | `GET /ai-employees-bot` |
| `ai_employees_bot.settings.save` | `POST /ai-employees-bot` (patch; includes `debug_chat`) |

Director-only (`SUPERADMIN_ACCESS` + `ai_employees.manage`).

## Verify

```bash
php bin/freesaas.php module validate ai_employees_bot
php bin/check-ai-employees-bot.php
php bin/check-bots-registry.php
php bin/smoke.php
```

Live: link a manager, message the dedicated bot, get a reply without waiting for cron; `Прими задачу …`; toggle `debug_chat` and Stop/Resume.

## Not in this release

Group chats (DM only), Hermes process stdout in Max, token issue/revoke from the chat, editing persona/instructions/memory from the chat.
