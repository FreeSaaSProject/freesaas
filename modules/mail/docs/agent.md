# Email (SMTP + drafts + IMAP)

Product module `mail` (alpha): transport — SMTP queue `base_mail_sends`, drafts `base_mail_drafts`, IMAP `base_mail_accounts` / `base_mail_messages`, `mail.send` EventBus enqueue, cron drain + IMAP poll. **`ai_employees` is optional**: ownership and approval plug in via EventBus (`mail.owner.for_user`, `mail.account.owner_options`, `ai_employees.approval.decided`). Domain modules never talk SMTP — they enqueue.

## Enable

```bash
cp modules/mail/config.example.ini cfg/modules/mail.ini
# fill smtp_host / smtp_user / smtp_pass / from_email in cfg/modules/mail.ini (or /mail/settings)
php bin/freesaas.php module enable mail --accept-risk --format=json
php bin/freesaas.php migrate run --module=mail --format=json
php bin/freesaas.php module validate mail
php bin/freesaas.php locale validate
php bin/smoke.php
```

Config keys (`[mail]`): `smtp_host`, `smtp_port` (587), `smtp_encryption` (`tls` STARTTLS · `ssl` implicit TLS · `none`), `smtp_user`, `smtp_pass`, `from_email`, `from_name`, `reply_to`. SMTP is "configured" when host and a valid `from_email` are set; until then queued mail stays pending.

IMAP accounts are rows in `base_mail_accounts` (UI `/mail/settings`, SUPERADMIN): optional owner id (`EMPLOYEE_ID`, often a digital employee when AI is on) or shared (`0`). Instance SMTP is used for all outbound; From/Reply-To may come from the account.

## ACL (shared + AI)

`EMPLOYEE_ID` on accounts/messages/drafts means mailbox owner, not a second CRM:

| Box | Who reads/writes | Who configures IMAP |
|-----|------------------|---------------------|
| Shared (`EMPLOYEE_ID=0`) | Any staff with `mail.inbox` / `mail.draft` | `mail.manage` + SUPERADMIN |
| AI card (`EMPLOYEE_ID=ai_id`) | `mail.manage` / SUPERADMIN, or the human linked via `mail.owner.for_user` | same |
| Staff drafts without AI | Author (`USER_ID`) + managers | — |

Staff with an AI card see **shared ∪ own AI** (not AI-only). Directors with `mail.manage` / SUPERADMIN see all boxes — intentional bypass. Soft AI link stays EventBus-only (`mail.owner.for_user`, `mail.account.owner_options`).

Inbox / dialogs / drafts accept optional CRM filters: `?company_id=` / `?deal_id=` / `?client_id=` (from `CLIENT_ID` / `META_JSON`). Compose: `/mail/drafts/new` from deal, company, client, or project cards (`MailCrmBridge::composeUrl`; optional `project_id` in meta). No separate address book — use clients/companies emails.

## Permissions

| Permission | Who |
|------------|-----|
| `mail.manage` | Director: SMTP/IMAP settings (also `SUPERADMIN_ACCESS` on `/mail/settings`) |
| `mail.view` | Outbound queue `/mail/sends` |
| `mail.draft` | Drafts list/API; staff and digital employees create drafts |
| `mail.inbox` | IMAP inbox list/read |

Employees should get `mail.view` + `mail.draft` + `mail.inbox` — not `mail.manage`.

## Drafts → send

1. Create drafts (`status=draft`) via `mail.drafts.create` / UI. Pass **`company_id` / `deal_id` / `client_id` / `touch_kind`** (or the same keys inside `meta`) so CRM context survives approval and async SMTP.
2. `mail.drafts.submit`:
   - **With** `ai_employees` + owner card → `pending_approval` + outreach approval; on `ai_employees.approval.decided` approve → enqueue / reject → `rejected`. Re-delivery of the same approval does not double-enqueue once `SEND_ID` is set.
   - **Without** AI (or no card) → enqueue SMTP immediately (`sent`).
3. Cron `mail.sends_drain` drains `base_mail_sends`. After SMTP accept, **`MailCrmBridge`** system-logs a CRM communication with `external_id` / `dedupe_key` = `mail_send:{id}` (LLM need not call CRM). Emits `mail.send.completed`.

ACL: see **ACL (shared + AI)** above.

## Bounce / DSN

IMAP poll runs `MailBounce` before prospect wake. Permanent failures mark the send `STATUS=4` (bounced), insert/update `base_mail_invalid`, CRM-log the bounce, emit `mail.bounce` (AI wake: find alternate contact — never reply to mailer-daemon). Further proactive `MailSend::enqueue` to a blocked address fails with `mail.err.addr_invalid` unless `force_invalid`. Soft MX probe: `GET /agent/mail/mx?email=`.

## IMAP inbound

Cron `mail.imap_poll` (every 5): enabled accounts → UID fetch (bodies + attachments) → `base_mail_messages` →:

1. `mail.message.received` — `ai_employees` may wake the linked card (subscriber lives in AI, not mail). Skipped for DSN/bounce.
2. `mail.inbound.route` — payload `{attachments, from, …}` → `{handled, purpose, result}` (RM-14). Example: `banks_1c_file` imports 1C `.txt` statements.

## Enqueue from another module

```php
$id = MailSend::enqueue([
    'to' => 'client@example.com',
    'to_name' => 'Anna',          // optional
    'subject' => 'Booking confirmed',
    'text' => 'See you at 14:00',  // text and/or html
    'html' => '<p>See you at <b>14:00</b></p>',
    'dedupe_key' => 'booking-42',  // optional; collapses duplicate pending rows per recipient
    'client_id' => 42,             // optional
    'meta' => ['source' => 'booking'],
]);
// or: EventBus::emit('mail.send', [...]) → payload['queued_id'], ['handled'], ['error']
```

Drain: platform cron job `mail.sends_drain` (every 5 min via `/cron/tick`). Force: `POST /cron/tick?job=mail.sends_drain&force=1` with `agent_token`. Rows: `STATUS` 1 pending, 2 sent, 3 error, 100 skipped.

## Session ops (staff MCP / `agent.ops`)

Staff MCP (`/llm/mcp`, OAuth) and the in-system assistant expose the same ops when `assistant` is not `false`. Director needs `mail.manage` + `SUPERADMIN_ACCESS` for settings; digital employees need `mail.draft` / `mail.inbox` (not `mail.manage`).

| Op | Route | Permission | MCP |
|----|-------|------------|-----|
| `mail.settings.get` / `.save` / `mail.send.test` | `/mail/settings` | `mail.manage` + SUPERADMIN | yes (setup) |
| `mail.accounts.save` / `.delete` | `POST /mail/settings` (`action=account_*`) | `mail.manage` + SUPERADMIN | yes (IMAP) |
| `mail.imap.poll` | `POST /mail/settings` (`action=imap_poll`) | `mail.manage` + SUPERADMIN | yes (verify fetch) |
| `mail.queue.list` | `GET /mail/sends` | `mail.view` | yes |
| `mail.drafts.list` / `.get` | `/mail/drafts`, `/mail/drafts/{id}` | `mail.draft` | yes |
| `mail.drafts.create` / `.update` / `.discard` / `.submit` | `POST /mail/api/drafts` (`action=…`) | `mail.draft` | yes |
| `mail.inbox.list` / `.get` / `.mark_seen` | `/mail/inbox`, `/mail/inbox/{id}` | `mail.inbox` | yes |
| `mail.dialogs.list` / `.get` | `/mail/dialogs`, `/mail/dialogs/{key}` | inbox and/or view | yes (merged peer timeline) |
| `mail.token.*` | `/agent/mail/*` | agent_token | **no** (platform Surface A only) |

Typical MCP setup for a director: `mail.settings.save` → `mail.send.test` → `mail.accounts.save` (bind `employee_id`) → `mail.imap.poll` → grant the employee `mail.view` + `mail.draft` + `mail.inbox` via `core.users.update` (never `mail.manage`).

Read ops return absolute **`open_url`** (via `EntityLinks`) when the admin base URL is known. Add `?format=json` or `Accept: application/json`.

## Platform agent ops (Surface A — `agent_token`)

Same auth as `/agent/health` (`X-FreeSaaS-Agent-Token`). The SMTP password is **always masked** in responses.

```bash
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" https://example.com/agent/mail/settings
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" -H "Content-Type: application/json" \
  -d '{"smtp_host":"smtp.example.com","smtp_port":587,"smtp_encryption":"tls","smtp_user":"u","smtp_pass":"secret","from_email":"noreply@example.com"}' \
  https://example.com/agent/mail/settings
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" -H "Content-Type: application/json" \
  -d '{"to":"you@example.com"}' https://example.com/agent/mail/test
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/mail/sends?status=3&limit=20"
```

| Op | Route | Notes |
|----|-------|-------|
| `mail.settings.get` | `GET /agent/mail/settings` | `settings` (password masked, `has_pass`, `configured`), `pending` |
| `mail.settings.save` | `POST /agent/mail/settings` | Only keys present are changed; masked `smtp_pass` keeps the stored one, empty clears it |
| `mail.test` | `POST /agent/mail/test` | Body `to`, optional `subject`, `text`; sends synchronously, returns `ok`, `id`, `error`, `message_id` |
| `mail.sends.list` | `GET /agent/mail/sends` | `status`, `q`, `limit` (≤200), `page`; no bodies |

## Deep links

`app/EntityLinks.php` builds relative paths and absolute admin URLs for mail drafts/messages/sends, AI employee cards/approvals/tasks, CRM, clients, and other Activity targets. Digital-employee prompts require markdown links in `result_md` to use tool `open_url` values only. Max bot approval / chat pushes may include URL buttons to the admin card, approval, or draft.

## Diagnose

- Test send fails with `STARTTLS` / handshake error → wrong `smtp_encryption` for the port (587 → `tls`, 465 → `ssl`); certificate must be valid for `smtp_host`.
- `535` → bad credentials / app password required.
- Rows stay `pending` → SMTP not configured, or cron tick not running (`/cron` journal).
- A row claimed by a crashed worker is retried after 10 minutes.
- Drafts submit fails with «linked digital employee» → staff user has no `base_ai_employees` card.
- IMAP poll errors → check account host/user/pass/folder on `/mail/settings`; `LAST_ERROR` on the account row.
