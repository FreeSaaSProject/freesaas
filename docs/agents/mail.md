# Email (SMTP + drafts + IMAP)

Product module `mail` (alpha): pure-PHP SMTP client, outbound queue `base_mail_sends`, drafts with outreach approval (`base_mail_drafts`), IMAP inbox (`base_mail_accounts` / `base_mail_messages`), `mail.send` EventBus enqueue, cron drain + IMAP poll. Domain modules never talk SMTP — they enqueue. Binary attachment storage is out of scope for this stage (attachment metadata may live in `META_JSON`).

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

IMAP accounts are rows in `base_mail_accounts` (UI `/mail/settings`, SUPERADMIN): per digital employee (`EMPLOYEE_ID`) or shared (`0`). Instance SMTP is used for all outbound; From/Reply-To may come from the account.

## Permissions

| Permission | Who |
|------------|-----|
| `mail.manage` | Director: SMTP/IMAP settings (also `SUPERADMIN_ACCESS` on `/mail/settings`) |
| `mail.view` | Outbound queue `/mail/sends` |
| `mail.draft` | Drafts list/API; digital employees create many drafts without sending |
| `mail.inbox` | IMAP inbox list/read |

Employees should get `mail.view` + `mail.draft` + `mail.inbox` — not `mail.manage`.

## Drafts → approval → send

1. Create any number of drafts (`status=draft`) via `mail.drafts.create` / UI.
2. `mail.drafts.submit` → `pending_approval` + `AiEmpApprovals::request` category `outreach` (payload `{kind:mail_draft,draft_id}`).
3. Manager approves/rejects (UI or Max bot). On `ai_employees.approval.decided`:
   - **approve** → `MailSend::enqueue` → draft `sent` (+ `SEND_ID`); enqueue errors keep draft as `approved` with error in `META_JSON`.
   - **reject** → draft `rejected`.
4. Cron `mail.sends_drain` sends `base_mail_sends` as before (does not touch drafts).

ACL: employees see only their `EMPLOYEE_ID`; `mail.manage` / SUPERADMIN see all. There is no “send without approve” path for employees.

## IMAP inbound

Cron `mail.imap_poll` (every 5): enabled accounts → UID fetch → `base_mail_messages` → `EventBus::emit('mail.message.received')`. `ai_employees` listens and wakes the linked employee with the body as untrusted EVENT data. Absolute `open_url` for the message is included when available.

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
