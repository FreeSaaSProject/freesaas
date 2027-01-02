# Clients CRM

Product module `clients`: slim CRM (`base_clients`), statuses (`base_client_statuses`), tags (`base_shopusers_tags` + `base_client_tag_links`), contact channels (`base_client_channels`). Online login identity = phone (`tel`) — but a client may exist **without a phone**: create/update require at least one of `tel`, `mail` or a channel.

## Contact channels

`base_client_channels` (`ClientChannelsRepository`): `type` = `phone` | `telegram` | `max` | `whatsapp` | `email` | `vk` | `instagram` | `other`, `value`, `label` (work / personal …), `is_primary`; `value_norm` for matching (phones → `7XXXXXXXXXX`, Telegram → lowercase username without `@` / `t.me/`, email lowercase). UI: section "Contact methods" on the client form; card shows clickable links (`tel:`, `t.me`, `wa.me`, `mailto:`). JSON: `channels[]` on `clients.create` / `clients.update` (replaces the list only when sent), returned on `clients.get`. Messenger chat ids used by bots for delivery stay in `bots` `base_bot_links` — channels are contact info, not delivery bindings. CRM matches existing contacts by phone → channel → email (`CrmContactResolver`).

## Enable

```bash
php bin/freesaas.php module enable clients --format=json
php bin/freesaas.php module validate clients
php bin/smoke.php
```

Permissions: `clients.view`, `clients.edit`, `clients.statuses`, `clients.tags`.

## Human UI

| Path | Role |
|------|------|
| `/clients` | List / filters / bulk |
| `/clients/{id}` | Read-only card |
| `/clients/new`, `/clients/{id}/edit` | Create / edit |
| `/client-statuses` | Status dictionary |
| `/client-tags` | Tags dictionary |

Extension hooks (other modules): `clients.list`, `clients.edit.sections`, `clients.edit.save`, `clients.view.profile`. Write guard: `ClientsRepository::create()` / `update()` first emit `clients.write.guard` (`{op, id, data}`); a listener may set `blocked` + `message` and the repository throws `RuntimeException`. The only shipped listener belongs to `import` (pseudonymized data mode, analytics-only instance): it refuses every write whose `tel` is not a `ps:<key id>:<32 hex>` pseudonym — so on such an instance `base_clients.tel LIKE 'ps:%'` marks a pseudonymized client and card/booking/bot writers fail by design ([`import.md`](../../import/docs/agent.md#data-mode-identified-default-or-pseudonymized-analytics-only)). Client-keyed tables of other modules register purge targets on `import.pseudo.purge.targets` (for `clients` itself: `modules/clients/lib/ClientsPurgeTargets.php`). Lifecycle: `clients.created` / `clients.updated` (payload `id`, `data`, optional `sync_origin`). 1C visit bindings / staff NFC live in `terminals` (not on `base_clients`). Sales companies/deals: [`crm`](../../crm/docs/agent.md); bridges [`bitrix`](../../bitrix/docs/agent.md) / [`amocrm`](../../amocrm/docs/agent.md).

## Agent JSON (session)

Same routes as UI; `?format=json` or `Accept: application/json`. See `module.json` → `agent.ops`.

```bash
curl -sS -b jar.txt 'https://example/clients?format=json'
curl -sS -b jar.txt 'https://example/clients?q=7900&enabled=1&status_id=2&format=json'
curl -sS -b jar.txt 'https://example/clients/123?format=json'
curl -sS -b jar.txt -X POST -d 'tel=79001234567&name=Test&enabled=1' \
  'https://example/clients/new?format=json'
# without a phone — Telegram only
curl -sS -b jar.txt -X POST -H 'Content-Type: application/json' \
  -d '{"name":"Anna","enabled":"1","channels":[{"type":"telegram","value":"@anna"}]}' \
  'https://example/clients/new?format=json'
curl -sS -b jar.txt 'https://example/client-statuses?format=json'
curl -sS -b jar.txt 'https://example/client-tags?format=json'
```

Password hashes are omitted from JSON (`ClientsRepository::forAgent`). Create/update still accept `password` in POST when set.

## Notes

- Default list filter `enabled=1` (active only); pass `enabled=` for all.
- Tag assignment on save: POST `tag_ids[]` (replaces set).
- Bulk delete/enable/disable/tag via HTML list form (same as other modules).
