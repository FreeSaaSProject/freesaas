# Sales CRM (`crm`) + Bitrix / Amo bridges

Slim **sales CRM** for FreeSaaS: companies, deals (incl. leads via pipeline kind), pipelines/stages, contact links, custom fields, notes. Contacts remain in [`clients`](../../clients/docs/agent.md) (`base_clients`). Suppliers / orders / calendar stay separate SoTs.

Bridges: [`bitrix`](../../bitrix/docs/agent.md), [`amocrm`](../../amocrm/docs/agent.md). Dual-run (bidirectional sync) is the base scenario; cutover is optional later.

## Canonical entities

| FreeSaaS | Table(s) | Bitrix REST | Amo / Kommo v4 |
|----------|----------|-------------|----------------|
| Contact | `base_clients` | `crm.contact.*` | `/api/v4/contacts` |
| Company | `base_crm_companies` + `base_crm_company_contacts` + `base_crm_company_tags` / `_tag_links` | `crm.company.*` (+ requisites → CF/INN cols) | `/api/v4/companies` |
| Deal (sale) | `base_crm_deals` (`pipeline.kind=sale`) | `crm.deal.*` | `/api/v4/leads` |
| Lead | same `base_crm_deals` (`pipeline.kind=lead`) | `crm.lead.*` | (no separate entity — map to lead pipeline) |
| Pipeline | `base_crm_pipelines` | `crm.category.*` / deal categories | `/api/v4/leads/pipelines` |
| Stage | `base_crm_stages` (`semantic` P\|S\|F) | `crm.status.*` (`STAGE_ID`) | pipeline `_embedded.statuses` |
| Custom field def | `base_crm_custom_fields` | `crm.*.userfield.*` / UF_* | `/{entity}/custom_fields` |
| Custom value | `base_crm_custom_values` | UF_* on entity get/update | `custom_fields_values` |
| Note | `base_crm_notes` | `crm.timeline.comment.*` (subset) | `/api/v4/{entity}/notes` |
| Stage history | `base_crm_stage_history` | stage change events | status change webhooks |
| Ext id map | `base_bitrix_id_map` / `base_amocrm_id_map` | entity id | entity id |
| Sync state | `base_*_sync_state` | cursors / last_run | same |
| Outbox | `base_*_outbox` | push queue | push queue |
| Webhook claim | `base_*_webhook_events` | outbound webhook / offline | account webhooks |

**Lead rule:** one local row type — `deal` — distinguished by **pipeline.kind** (`lead` \| `sale`). Bitrix leads land in a lead-kind pipeline; Bitrix deals and Amo leads land in sale-kind pipelines (or mapped pipelines).

**Not** SoT for companies: [`suppliers`](../../suppliers/docs/agent.md) / `base_suppliers` (procurement + ledger counterparty). Optional later link by INN only.

**Not** SoT for deals: [`orders`](../../orders/docs/agent.md) / `base_orders` (checkout/booking lifecycle strings). Soft link fields may appear later; do not merge pipelines into `STATUS`.

## Domain events

| Event | When | Payload keys |
|-------|------|--------------|
| `clients.created` / `clients.updated` | `ClientsRepository` create/update | `id`, `data`, optional `sync_origin` |
| `crm.company.created` / `.updated` / `.deleted` | company CRUD | `id`, `row`, `sync_origin` |
| `crm.deal.created` / `.updated` / `.deleted` / `.stage_changed` | deal CRUD / stage move | `id`, `row`, `from_stage_id`, `to_stage_id`, `sync_origin` |
| `crm.note.created` | note add | `id`, `entity`, `entity_id`, `sync_origin` |
| `crm.deal.timeline` | deal card / `crm.deals.get` build the feed | `deal_id`, `deal`, `items[]` — append `{type, id, at, author_id, text \| html, kind_label}` (html via `safe_html`) |
| `crm.deal.sections` | deal card HTML, and `crm.deals.get` JSON | `deal_id`, `deal`, `html`; JSON calls also pass `contacts` and `json{}`. Listeners append HTML or add JSON keys the deal answer does not already use |

Contact add/remove/role/primary on a company or deal also emit `crm.company.updated` / `crm.deal.updated`.

## Human UI

- `/crm/deals` — list (company, stage pill, amount, responsible) or **kanban** `?view=kanban&pipeline_id=` (columns = enabled stages, count + sum per currency, drag-and-drop → same `move_stage` POST). Filters: search, pipeline, responsible (`responsible=me` = "Mine"). Pipeline / responsible selectors appear only when the deal dataset has more than one value. Kanban column visibility is saved in CRM settings (`kanban_hide_empty`, `kanban_hide_stages`): empty columns and unchecked stages stay hidden on every visit. Stages listed in `no_act_skip_stages` are omitted from the «No activities» counter, the `desk=no_act` filter and the card badge.
- `/crm/activities` — **My activities** (menu when `[crm] activities=1` and desk on): open deal activities, default `responsible=me`. Filters: status, due window, kind, responsible. Complete/delete from the list. Create stays on the deal card.
- `/crm/pipelines` — enable/disable a funnel from the list (`action=set_enabled`). Disabled funnels are hidden unless `show_disabled=1`. Empty funnels can be deleted; funnels with deals can only be disabled. The last enabled funnel cannot be disabled.
- `/crm/deals/quick` — **new lead** in one form: company (existing / matched by INN → exact name / created) + contact person (phone **optional**: any of phone, email, Telegram, Max, WhatsApp; matched by phone → channel → email, else created with `clients.edit`; linked to the company with a role) + deal. One DB transaction.
- Contacts on deal/company cards show all channels from `clients` (`base_client_channels`) as links; "New contact" accepts the same channels.
- `/crm/deals/{id}` — card: stage bar on top (click = move stage), left column details (amount, pipeline, responsible, source, typed custom fields, description) + contacts (role from company, primary, add from company / by phone, unlink), right column note form + timeline (notes + stage changes with author, newest first; other modules extend via `crm.deal.timeline`). Opt-in **Activities** (`desk_enabled` + `activities`): call/meeting/reminder/task with due date; create/complete/delete on the card (`crm.deals.add_activity` / `complete_activity` / `delete_activity`).
- `/crm/deals/{id}/edit`, `/crm/companies/{id}/edit` — responsible is a staff picker (`UsersRepository::staffNamesIncluding`), custom fields render by type (`bool` checkbox, `enum` select from `enums_json`, `text` textarea, `number`). Contacts are managed on the card, not in the form.
- `/crm/companies` — list with completeness icons (INN / email / phone / website / address / contact), company tags, funnel participation (`deals_count`). Filters: `q`, `enabled`, `tag_id`, `has_inn|has_email|has_phone|has_website|has_address|has_contact|has_deals` (`0`|`1`). Sort by `has_*` / `deals_count`. Bulk: assign/unassign tag, delete.
- `/crm/company-tags` — dictionary of company tags (separate from client labels).
- `/crm/companies/{id}` — card with contacts + role (`base_crm_company_contacts.role`, e.g. "decision maker", "contact person"), deals of the company, notes.
- **Meetings / tasks** on the deal card: "Meetings and tasks" creates a core ticket (`base_news` TYPE=2; assignee = deal responsible by default, curator = you) linked via `base_crm_links` (`entity=deal`, `target=ticket`); link an existing ticket by number, unlink keeps the ticket. Comments, status, deadline and assignees stay on the ticket (`/news/{id}`, `comments` module); Google Calendar sync is the usual `gcal` path. Ticket card shows "CRM deals" (hook `core.news_item.section`); ticket JSON carries `extensions.crm.deals` (`core.news_item.agent`). Needs `core.news` in addition to `crm.edit`.
- **Questionnaires** on the deal card (soft `poll_invites`): "Questionnaires" → choose a poll + deal contact + personal intro → personal public link `/q/{code}` to send (copy field). States: sent / started / completed / expired; answers summary inline; "Repeat questionnaire" = new link with previous answers prefilled (history kept). B2B stages advance automatically, forward only: send → `QUESTIONNAIRE_SENT`, respondent completes → `QUESTIONNAIRE_DONE`. Placeholders for the respondent page: `{client.name}`, `{company.name}`, `{deal.title}`, `{manager.name}`. Needs `poll_invites.edit`.
- **Contact-center hub** `/crm/contact-center` (opt-in: `cfg/modules/crm.ini` → `[crm] contact_center=1`, default `0`; flag off → menu item hidden, route 404). Tiles `{title,url,module}`: built-in Clients, Deals, Mail (`mail` enabled + `mail.inbox|mail.view`), Intake (`intake` enabled + `intake.view`); other modules append via EventBus `crm.contact_center.tiles` (`{tiles:[]}` emitted empty, listeners append; urls must be same-origin paths). Agent op `crm.contact_center`. Independent of `desk_enabled`.
- **Docs panel placeholder** (opt-in: `[crm] docs_panel=1`, default `0`): the deal card gets a «Documents» section with a link to `/documents` and the note «invoices via docs later», only when `docs` is enabled and the user has `docs.view`. Soft: implemented as a `crm.deal.sections` subscriber (`CrmDocsPanel`); the docs module's own B2B section, when present, is separate.
- **Deal products** (opt-in: `[crm] deal_products=1`, default `0`; independent of `desk_enabled`): «Products» section on the deal card — lines in `base_crm_deal_products` (`product_id`, `title`, `sku`, `qty`, `price`, `amount`, `sort`). Soft catalog: with `catalog` enabled pick a product (title/sku=`onec_id`/price prefilled, overridable), otherwise free-text title. Deal `amount` = sum of lines while at least one line exists (removing the last line leaves the amount). Agent ops `crm.deals.add_product|update_product|remove_product` (`POST /crm/deals/{id}` `action=…`, `line_id`); `crm.deals.get` returns `products[]`.
- **Robots MVP** (opt-in: `[crm] robots=1`, default `0`): `/crm/robots` (`crm.pipelines`; route always registered, the page shows an enable hint while off). Rule = «deal enters stage» → `create_activity` (kind/title/`due_hours`, responsible = deal responsible) | `add_note` | `notify` (stub: EventBus `crm.robot.notify`). Text placeholders `{deal}` `{stage}` `{pipeline}`. Runs on `crm.deal.stage_changed`, skipped for bridge-origin (`CrmSyncContext::isExternal`); one failing robot never blocks the move. Table `base_crm_robots`. Agent ops `crm.robots.list|create|update|toggle|delete`.
- **Lead convert**: on a deal in a `lead` pipeline the card shows «Convert lead» — pick an open stage of an enabled `sale` pipeline (`action=convert_lead&stage_id=`, op `crm.deals.convert_lead`); moves pipeline + stage (history + `crm.deal.stage_changed`), adds a note, keeps contacts.
- **Mail → CRM lead**: `mail` emits `mail.inbox.message_actions` on `/mail/inbox/{id}`; crm appends «Create CRM lead» → `/crm/deals/quick?prefill[contact_mail|contact_name|title|source|notes]=…` (prefill keys: company_*, contact_*, title, pipeline_id, amount, source, notes; defaults to the lead pipeline). Needs `crm.edit`.
- **Webhook intake** lives in [`intake`](../../intake/docs/agent.md) (public `POST /intake/hook/{code}` → client + lead deal with UTM).
- Seeded pipelines: `Leads` (lead), `Sales` (sale), `B2B` (sale: new lead → meeting → questionnaire sent → questionnaire received → proposal → pilot/contract → won/lost). Stage names are data, not i18n.

Bridges set `CrmSyncContext` / `sync_origin` (`bitrix` \| `amocrm`) while applying inbound so outbox listeners **skip echo**.

## Out of scope (v1)

Documented gaps — **do not** build inside `crm` / bridge modules:

| External | Policy |
|----------|--------|
| Bitrix projects / workgroups (`sonet_group.*`) | Stay in Bitrix; no FreeSaaS workgroup module |
| Bitrix Smart Processes | Out of scope |
| Bitrix news feed (`log.blogpost.*`) | Optional one-way archive → `base_news` TYPE=1 only; no reverse |
| Bitrix / Amo tasks | Soft one-way → `base_news` TYPE=2 optional; no UF_CRM_TASK parity |
| Full telephony / activity stream | Notes + stage history only |
| Amo Digital Pipeline robots / talks | Out of scope |
| Deal product rows ↔ catalog | Phase 2+ |
| Company ↔ `base_suppliers` by INN | Phase 4 helper only |

## Maturity

All three modules ship as **`alpha`** until a human has exercised dual-run against a real Bitrix/Amo portal (or local CRM CRUD has been soak-tested). Enable needs `accept_risk` / `--accept-risk`.

## Enable (agent / CLI)

```bash
php bin/freesaas.php module activate crm --action=enable --accept-risk --format=json
# grant director crm.* permissions via activate snapshot/apply
php bin/freesaas.php migrate run --module=crm --format=json
# optional bridges:
php bin/freesaas.php module activate bitrix --action=enable --accept-risk --format=json
php bin/freesaas.php module activate amocrm --action=enable --accept-risk --format=json
```

Copy `modules/bitrix/config.example.ini` → `cfg/modules/bitrix.ini` (and amocrm) before pull/push. Secrets are director-only (`SUPERADMIN_ACCESS` on `/bitrix/settings`, `/amocrm/settings`).

## Agent ops (assistant / MCP session)

Same routes as UI; `?format=json` or `Accept: application/json`. Catalog: `module.json` → `agent.ops`.

| Area | Typical sequence |
|------|------------------|
| New B2B lead | `crm.deals.quick_form` → `crm.deals.quick_create` (company + contact with role + deal; dedupe by INN/name and phone) |
| CRM day-to-day | `crm.deals.list` (`view=kanban`, `responsible=me`) → `crm.activities.list` (`responsible=me`) → `crm.deals.get` (timeline) → `crm.deals.move_stage` / `crm.deals.add_note` / `crm.deals.update` (PATCH). Kanban hidden stages: `crm.settings.save` (`kanban_hide_empty`, `kanban_hide_stages`); skip «No activities» for statuses: `no_act_skip_stages` |
| Hide unused pipelines | `crm.pipelines.list` → `crm.pipelines.set_enabled` (`enabled=0`) or `crm.pipelines.update` |
| Meeting / task for a deal | `crm.deals.add_ticket` (name, deadline) → work on it with `core.news.get` / `core.news.act` (comments, status, assignees) → `crm.deals.get` shows `tickets[]` + timeline; `crm.deals.link_ticket` / `unlink_ticket` |
| Questionnaire for a deal contact | `polls.list` (or build one: `polls.create` root → questions → options) → `crm.deals.send_poll` (returns `url` to send) → `crm.deals.get` `polls[].state` / `answers` → `crm.deals.refill_poll` for a follow-up |
| Personal configurator link of a deal | `crm.deals.get` → `configurator.link` (also `matrix`, `plan`, `not_asked`). Same data as `configurator.deals.get`, without the catalog |
| Contacts | `crm.companies.add_contact` / `set_contact_role` / `set_primary_contact` / `remove_contact`; `crm.deals.add_contact` (`link_company=1`) / `remove_contact` / `set_primary_contact` |
| Classic forms | `crm.deals.new_form` → `crm.deals.create`; companies + `crm.pipelines.list` |
| Dictionaries | `crm.pipelines.*`, `crm.stages.*`, `crm.fields.*`, `crm.company_tags.*` |
| Company tags | `crm.company_tags.list/create/update`; assign via `crm.companies.create|update` `tag_ids[]` or list bulk `assign_tag` / `unassign_tag` |
| Bitrix dual-run | `bitrix.settings.save` (rest_url + tokens) → `bitrix.ping` → `bitrix.import` with `dry_run=1` then `0` |
| Amo dual-run | `amocrm.settings.save` → `amocrm.ping` → `amocrm.import` dry_run then write |

**Agent cannot invent** Bitrix/Amo secrets — ask the user, then `*.settings.save`. Worker/cron job URLs stay out of the assistant catalog (`jobs` + token header); use after settings are saved.

Contacts stay on [`clients`](../../clients/docs/agent.md) ops (`clients.create` / `clients.update`); CRM links them via the contact ops above (or `client_ids` on company/deal writes, which replaces the whole list).

**PATCH rule:** `crm.deals.update` / `crm.companies.update` keep every field the request did not send (incl. contacts when `client_ids` is absent, custom fields not in `cf[]`). Send only what changed.
