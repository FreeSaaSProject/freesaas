# Messenger bots (Telegram / Max)

Product module `bots`: transport, outbound queue, staff/client webhooks, `BotPlugins` registry. Domain features live in owning modules (core, procedures, clients, …).

**Runtime:** `both` (admin + storefront). Needed so storefront features (e.g. `client_portal` password reset) can read client-bot deep links and enqueue sends. Older installs that still have `runtime: admin` are upgraded when `client_portal` migration `003_ensure_bots_storefront_runtime` runs.

## Enable

```bash
cp modules/bots/config.example.ini cfg/modules/bots.ini
# edit tokens / webhook secrets in cfg/modules/bots.ini
php bin/freesaas.php module enable bots --format=json
php bin/freesaas.php migrate run --module=bots --format=json
php bin/freesaas.php module validate bots
php bin/freesaas.php locale validate
php bin/freesaas.php health --module=bots --format=json
php bin/smoke.php
```

Webhook paths (**POST only** + secret header):

| Channel | Path |
|---------|------|
| Staff Telegram | `POST /bots/webhook/telegram/staff` |
| Staff Max | `POST /bots/webhook/max/staff` |
| Client Telegram | `POST /bots/webhook/telegram/client` |
| Client Max | `POST /bots/webhook/max/client` |

- Telegram secret header: `X-Telegram-Bot-Api-Secret-Token` (must match `*_webhook_secret`; pass the same value as `secret_token` to Telegram `setWebhook`)
- Max secret header: `X-Max-Bot-Api-Secret`
- Empty webhook secret is **rejected** (fail-closed). Dev-only escape: `allow_unsigned_webhooks=1` in `cfg/modules/bots.ini`. Saving `/bots/settings` with a token and empty secret auto-generates a 64-hex secret.
- Health `bots.webhook_secrets` is **degraded** when a token is set without a secret.

### Platform agent repair (Surface A — `agent_token`)

Same auth as `/agent/health` (not staff session). Secrets stay masked in JSON.

```bash
# Diagnose / save (empty secret → autogen when token set)
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/bots/settings"
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" -d '{}' \
  "https://example.com/agent/bots/settings"

# Register Max/Telegram webhook with secret from ini (needs app.admin_host or url=)
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"audience":"staff","platform":"max"}' \
  "https://example.com/agent/bots/webhook/subscribe"

php bin/freesaas.php bots subscribe --audience=staff --platform=max --format=json
```

UI **Settings** (`/bots/settings`): per-channel **Re-subscribe webhook** + live Telegram status (`getWebhookInfo`: subscribed / delivery error / pending count). Telegram subscribe sets `drop_pending_updates` and, when DNS has an A record, `ip_address` (IPv4) so Telegram does not stick on a broken AAAA path.

Also: `POST /agent/bots/link-code`, `POST /agent/bots/unlink` (HTTP twins of CLI below).

### Linking a chat (anti account-takeover)

Phone text alone is **not** accepted. Telegram: share **your own** contact (`contact.user_id` must equal `from.id`). Max (bots ≥ 1.1.0): the auth prompt carries a **«Share my phone number»** button (`request_contact`); Max signs that card with `hash = HMAC-SHA256(bot token, vcf_info)`, and the chat is linked only when the hash verifies **and** `max_info.user_id` is the sender (unsigned cards — forwarded / picked from the address book — are refused). Switch: `/bots/settings` → «Links & options» → `max_contact_link` (default on).

**Clients** link only by verified phone contact — the client bot never offers an admin link code. **Staff** bots may still use a one-time code:

```bash
php bin/freesaas.php bots link-code admin --format=json          # staff login (staff bots only)
# Clients link by verified phone contact in the client bot — no link-code UX.
php bin/freesaas.php bots unlink admin --platform=telegram --format=json
```

Staff UI: **Bot link code** on `/users/{id}` (superadmin). Codes are 10 chars from a 32-symbol alphabet (≈50 bits), TTL 10 minutes; 3 wrong guesses burn the code; 5 wrong guesses from a chat lock that chat for 15 minutes. Consume is transactional (`FOR UPDATE` + `rowCount`).

Writes chat ids into **`base_bot_links`** (`BOT_SOURCE` 2=staff, 1=client). Existing different chat is not overwritten (unlink first). Disabled users/clients are not linkable.

**Debug link attempts:** capped journal `base_bot_auth_log` (≤200 rows / 14 days). UI: `/bots/settings` → «Links & options» → Link journal. CLI: `php bin/freesaas.php bots auth-log [--limit=50] [--format=json]`. Agent: `GET /bots/settings?format=json` → `auth_log[]` (`outcome`, normalized `phone`, `detail` soft-match hint when `staff_not_found` / `client_not_found`).

## Bot types (menu)

Rail group **Bots** lists types present by enabled modules:

| Menu | When | Path |
|------|------|------|
| Staff | `bots` on | `/bots/types/staff` |
| Clients | `bots` + `clients` on | `/bots/types/client` (menu entry owned by `clients`) |
| Sends / Settings | `bots` on | `/bots/sends`, `/bots/settings` |

Type page (`/bots/types/{audience}`):

- **Cabinet menu catalog** — staff/client cabinet features mapped to FreeSaaS modules with status `active` / `pending` / `module_off` / `missing` (`BotMenuCatalog`).
- **Live preview** — labels from `BotPlugins::collectCabinet` right now.
- Channels + queue pending count.

JSON: `GET /bots/types/staff?format=json` → `menu`, `counts`, `preview_buttons`.

## Agent ops (session Auth)

See [`module-agent-api.md`](module-agent-api.md). Same routes as UI; `?format=json` or `Accept: application/json`.

| Op | Call |
|----|------|
| `bots.settings.get` | `GET /bots/settings?format=json` |
| `bots.settings.save` | `POST /bots/settings` (form fields `staff_telegram_token`, …) |
| `bots.queue.list` | `GET /bots/sends?format=json&status=&audience=&q=` |
| `bots.queue.get` | `GET /bots/sends/{id}?format=json` |
| `bots.queue.drain` | `POST /bots/sends/work` body `limit`, optional `audience` |
| `bots.send.test` | `POST /bots/sends/test` body `user_id` or `client_id`, `text`, `audience`, optional `drain=1` (superadmin; hidden from assistant) |
| `bots.recipients.list` | `GET /bots/recipients?format=json&q=` — linked staff + linked clients + known Max groups (`bots.message`) |
| `bots.message.send` | `POST /bots/message` — queue text to `user_id` / `client_id` / allowlisted `chat_id`+`platform` (`bots.message`; Confirm in assistant) |
| `bots.plugins.list` | `GET /bots/plugins?format=json` |

Tokens are always masked in JSON.

### Personal assistant: message staff / clients / groups

Permission **`bots.message`** (not SUPERADMIN). Data already in FreeSaaS:

- Staff / clients → `base_bot_links` (`BOT_SOURCE` 2 / 1); client must have started the **client** bot and linked by verified phone contact (link codes are staff-only)
- Client bot token → `cfg/modules/bots.ini` `client_max_token` / `client_telegram_token` (+ webhook subscribed)
- Known groups → `assistant_groups` allowlist/discovered + orders `max_notify_chat_id`

```bash
curl -sS -b jar.txt 'https://example/bots/recipients?format=json&q=7900'
curl -sS -b jar.txt -X POST 'https://example/bots/message?format=json' \
  -d 'user_id=58&text=Hello&dry_run=1'
curl -sS -b jar.txt -X POST 'https://example/bots/message?format=json' \
  -d 'client_id=42&text=We expect you tomorrow at 12:00'
curl -sS -b jar.txt -X POST 'https://example/bots/message?format=json' \
  -d 'chat_id=-8024…&platform=max&text=Reminder'
```

Delivery: cron `bots.sends_drain`. Unknown `chat_id` / unlinked client is refused. Without a client-bot token, client rows enqueue but drain fails.

## Enqueue from domain code

```php
EventBus::emit('bots.send', [
    'audience' => 'staff', // or client
    'user_id' => 123,      // staff; for client use client_id
    'text' => 'Hello',
    'name' => 'optional_key',
    'dedupe_key' => 'optional_unique',
    'deadline' => time() + 3600,
    'buttons' => ['inline_keyboard' => [[['text' => 'Menu', 'callback_data' => 'cabinet']]]],
]);
// Alias (audit): notify.send → same listener
```

Or `BotSend::enqueue([...])` when the bots module is enabled.

Drain with cron/agent: `POST /bots/sends/work?format=json&limit=20`.

## BotPlugins contract

Owning module `bootstrap.php` (when `ModuleManager::isEnabled('bots')`):

```php
BotPlugins::register('my_feature', [
    'priority' => 50,
    'cabinet_buttons' => function (array $ctx): array { /* rows */ return []; },
    'handle_callback' => function (array $ctx) { /* true|null */ return null; },
    'handle_text' => function (array $ctx) { return null; },
    'handle_message' => function (array $ctx) { return null; },
    'chat_context' => function (array $ctx): array {
        return ['title' => '…', 'summary' => '…', 'facts' => []];
    },
]);
```

`$ctx`: `audience`, `platform`, `chat_id`, `user`, `token`, `callback_data`, `text`, `raw`.

Events: `bots.inbound`, `bots.cabinet.collect`, `bots.send` / `notify.send`.

### Max groups (inbound)

`BotWebhook::handleMax` distinguishes **dialog** vs **group**: reply target = `recipient.chat_id` (negative / `chat_type=chat`); identity = `sender.user_id` or callback `user.user_id`. Unhandled group messages do **not** open the staff cabinet. Product group assistant: [`assistant-groups.md`](../../assistant_groups/docs/agent.md).

### Outbound enqueue (`BotSend` / `base_telegram_sends`)

Two modes:

1. **Entity link** (default): `user_id` or `client_id` + `text` → drain resolves Telegram/Max from `base_bot_links`.
2. **Direct chat** (groups / fixed recipient): `chat_id` + `platform` (`max`|`telegram`|`both`) + `text`. `user_id` may be `0`. Drain skips bot_links and sends only to that chat. Max **groups** use negative `chat_id` (API query `chat_id=`); dialogs use `user_id=`.

```php
BotSend::enqueue([
    'audience' => 'staff',
    'chat_id' => '-7168…',
    'platform' => 'max',
    'text' => '<b>Hello</b>',
    'name' => 'order_created_42',
    'dedupe_key' => 'order_created_42',
]);
```

Column `PLATFORM` on `base_telegram_sends` (migration `007_sends_platform`). Cron `bots.sends_drain` / `/bots/sends` drain.

## Client messenger handoff (`client_messenger`)

Dedicated Max/Telegram **client** bot with purpose `client_messenger` (plugin in `ClientMessengerHandoff`):

1. Linked client DM → human TYPE=2 ticket (`SHORT=[messenger:{clientId}]`) + comment; inbound stored in `base_bot_inbound` and shown on the client card via `clients.context.collect`.
2. Soft CRM: open deal on pipeline **Leads** (`UNVERIFIED` when `trust_tier=unverified`, else `NEW`); source `bot:{platform}`.
3. Staff **or digital employee** reply in ticket comments → outbound via purpose `client_messenger` (bot code taken from the last inbound row; no hardcoded registry code).
4. Unlinked chat → auth prompt (share phone only; no admin link-code for clients); inbound still journaled with `CLIENT_ID=0`.
5. `ClientIdentity` resolves `max`/`telegram` (bot_links + channels) and syncs CRM channels on successful bind.

### Publish checklist (public inbound → AI funnel)

1. Registry bot (audience `client`, purpose `client_messenger`) + webhook subscribe.
2. `/bots/settings` → Extra: `client_auto_create_on_contact=1`, pin `messenger_ai_employee_id` (sales digital employee with `crm.*`, `clients.*`, `core.news`, flag `CLIENTS_CRM_ACCESS`), optional `messenger_manager_user_id`, TTL days.
3. CRM module on (seeded Leads + stage `UNVERIFIED`); mail module on for corporate email challenge (`clients.verify_email.send`).
4. AI replies by commenting on the messenger ticket. With AI pinned, the client gets an immediate waiting ack (no chrome «Menu» button — that button is for product cabinets and would re-fire link/start). Follow-ups during the ~3 min wake cooldown stay on the ticket; after the specialist replies, a catch-up wake runs if extras arrived.
5. Unverified leads: consult OK; elevation via 6-digit code from corporate email pasted in chat → stage `NEW`, CRM company from email domain bound to the deal. `clients.update` must not send `trust_tier` (partial agent edits used to reset it to `verified`). Daily cron `clients.unverified_cleanup` moves stale `UNVERIFIED` deals to `JUNK` (hard purge only if `purge_unverified=1`).

Webhook for a dedicated client bot: `POST /bots/webhook/<platform>/<code>`. Replace the token in `/bots/settings`, then subscribe.

Identity: bots contribute chat-id matches via EventBus `clients.identity.candidates` (CRM channels stay generic in `ClientIdentity` — no Max/Telegram hardcode in `clients`).

## Bot registry: dedicated bots and purposes (`BotRegistry`)

All bot credentials live in `bots`. Besides the legacy `staff` / `client` bots (virtual entries, **generic**: they serve every plugin) you can register **dedicated** bots in `cfg/modules/bots.ini` `[bots]`:

```
bot.<code>.<platform>.audience = staff        ; staff|client
bot.<code>.<platform>.title = Employees bot
bot.<code>.<platform>.token = …               ; secret, never in the repo
bot.<code>.<platform>.webhook_secret = …      ; autogenerated when a token is saved without one
bot.<code>.<platform>.purposes = ai_employees ; comma list; empty or * = generic
```

`code` matches `^[a-z0-9][a-z0-9-]{0,15}$` (it is also the `BOT_CODE` on queued sends and the webhook channel); `platform` is `max` or `telegram`.

- **Webhook:** `POST /bots/webhook/<platform>/<code>` (same secret headers as above). `staff` / `client` keep their old paths.
- **Purposes** are declared by modules through EventBus `bots.purposes.collect` (`ai_employees` from `ai_employees_bot`). A plugin registered with `purpose` runs on a generic bot until a dedicated bot is pinned to that purpose and platform; after that only the dedicated bot serves it. A dedicated bot runs only plugins of its purposes, does not emit `bots.inbound` and does not collect other modules' cabinet buttons.
- **Sending:** `bots.send` / `BotSend::enqueue` accept `bot` (explicit code) or `purpose` (resolved platform → max → telegram). A row with `BOT_CODE` uses exactly that bot's token (no fallback to the legacy channel). Without both, nothing changes (legacy channel by audience).
- **Manage:** UI `/bots/settings` → «Dedicated bots»; agent `GET|POST /agent/bots/registry` (`action=save|delete`); CLI `php bin/freesaas.php bots list|add|delete` and `bots subscribe --code=<code> --platform=max`.
- **Replace a token:** `/bots/settings` → dedicated bot row → «Replace token» (probes the new token right away; re-subscribe the webhook if the bot changed). Agent: `POST /agent/bots/registry` `{action:save, code, platform, token}`.
- **Test the link to the platform** (legacy and dedicated bots): buttons «Test connection» (Max `GET /me` + `GET /subscriptions`, Telegram `getMe` + `getWebhookInfo`; shows the platform response, whether the webhook matches this host, last delivery error) and «Send test message to me» (one real message to the caller's linked chat). Agent: `POST /agent/bots/test` `{code, platform, mode:connection|send, chat_id|user_id, text}`. Secrets are scrubbed from every response. Max `verify.token / Invalid access_token` = the token is wrong or revoked.
- Chat identities (`base_bot_links`, link codes) are shared by all bots of an audience: one linked staff user talks to every staff bot.
- Buttons of old messages: `BotClient::replyKeep()` with buttons takes them off its previous message, and so does the next menu (`replyUi`). For a queued message whose buttons are out of date call `BotSend::dropButtons($sendId)`: the text stays. Habit reminders use it when the day is over or the slot is marked.
- Max replies longer than 4000 characters are split into several messages (buttons on the last).

## MVP adapters already wired

| Plugin / hook | Module |
|---------------|--------|
| `my_tasks`, `news`, `password_restore` | `core` |
| `voice_transcribe` | `asr` (queue `var/voice_transcribe/`, worker `/asr/voice-transcribe/worker`; BC alias `/audio/voice-transcribe/*`) |
| `fit_food_entry` (+ recipes) | `wellness` (`BotChatState`, EventBus `bots.voice.transcription_result`) |
| `medcard_audio` | `medcard_audio` — fill visit medcard from voice (no cabin analytics); see [`medcard-audio.md`](../../medcard_audio/docs/agent.md) |
| Procedure notify on create/update | `procedures` (`ProcedureBotNotify` → `bots.send`) |
| Order Max-group notify | `orders` (`OrdersMaxNotify` → `bots.send` direct chat) |
| `client_cabinet` | `clients` (`ClientBotPlugin`) |
| `client_password_restore` | `client_portal` (`ClientPasswordRestoreBotPlugin`) — generate cabinet password in chat |
| `booking` | `booking` (`BookingClientBotPlugin`) — deep link to storefront `/cart` |
| `visits` | `procedures` (`VisitsClientBotPlugin`) — recent visits list |
| `orders` | `orders` (`OrdersClientBotPlugin`) — upcoming orders list |
| `ai_employees_bot` (purpose `ai_employees`) | `ai_employees_bot` — digital employees management in DM; see [`ai-employees-bot.md`](../../ai_employees_bot/docs/agent.md) |

Staff/client messenger fields: `bots` via EventBus — `core.user_edit.*`, `core.users.list`, `clients.edit.*`, `clients.view.profile`, `clients.list` (data in `base_bot_links`, not core/clients columns).

## Tables

- `base_telegram_sends` — outbound queue (`BOT_SOURCE` 1=client, 2=staff; STATUS 1/2/3/100; optional `PLATFORM` for direct `CHAT_ID`; optional `BOT_CODE` pins a registry bot)
- `base_bot_links` — messenger identities (`BOT_SOURCE`, `ID_ENTITY`, `telegram_chat_id`, `max_user_id`, `BOT_NO_SEND`)
- `base_bot_inbound` — thin inbound/outbound journal for ClientContext + messenger tickets
- `base_bot_auth_log` — capped link/auth attempts (phone / code) for ops debug

Legacy columns on `base_users` / `base_clients` (if present) are copied then dropped by migration `002_bot_links_extract`. Fresh installs never add them.
