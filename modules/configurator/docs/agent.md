# Needs configurator (`configurator`)

Alpha module. A customer marks what the business needs and in which queue; everything the picks depend on joins on its own; the result lands on the **lead / deal** as a rollout matrix and a module plan for the integrator. Requires `core`, `clients`, `crm`; soft `sites` (widget on a site) and `intake` (site requests).

**No own tables.** Two additive columns on tables of other modules (never dropped):

| Column | Meaning |
|--------|---------|
| `base_crm_deals.configurator_json` | picks of a lead / deal (only the picks; the rest is computed on read) |
| `base_site_hosts.configurator` | widget switch of a storefront host |

## The `configurator` block of a module.json

Every public module says how it is offered to a customer. A module **without** the block does not exist for the configurator — private instance packs must not carry it.

```json
"configurator": {
    "role": "feature",
    "area": "sales",
    "num": 10,
    "title": "booking.module.offer",
    "pitch": "booking.module.pitch",
    "industries": { "beauty": 1, "clinic": 1 },
    "only": ["beauty", "clinic", "fitness"]
}
```

| Role | Meaning | Fields |
|------|---------|--------|
| `feature` | tile the customer picks | `area`, `title`, `pitch`; optional `industries`, `only`, `num` |
| `option` | variant / add-on of a parent, asked only when the parent is in | `of`, `title`; optional `pitch`, `only`, `num` |
| `integration` | outside system, asked in a separate step | `group`, `title`; optional `pitch`, `only`, `num` |
| `part` | comes silently with its parent | `of` |
| `base` | never shown, joins only as a dependency | — |
| `system` | always on, never asked | — |
| `hidden` | takes no part | — |

- `title` / `pitch` are i18n **keys of the same module** (`<id>.module.offer`, `<id>.module.pitch`) with texts in `lang/{ru,en,zh}.php`. Limits: title ≤ 30 characters, pitch ≤ 70. Write what the customer gets, not the module name.
- `area`: `sales | clients | finance | team | analytics | platform`. `group`: `booking_systems | crm_systems | aggregators | maps | accounting | medical | ads | calendars` (`ConfiguratorManifest`).
- `industries`: preset for the first step, `1` = first queue, `2` = second (features only). Other visible features of that industry start as `no` (gray tiles); a feature pulled in as a dependency stays on. `only`: show the item only for these industries (everything is shown in free mode). Free choice («I will choose myself») leaves every tile unanswered.
- Built-in industries: `beauty, clinic, fitness, services, retail, education`. A pack adds its own through EventBus `configurator.industries` (`items[] = {id, label}`).
- `of` points to a `feature` or an `integration`. Dependencies are **not** repeated in the block: they come from `requires`.

Checks: `php bin/check-configurator.php` (in `bin/smoke.php` and CI) — every public module has a valid block, wording exists in three locales within the limits, nothing pickable requires a module the configurator cannot see, engine rules hold. `php bin/freesaas.php module validate <id>` reports block errors when `configurator` is enabled (`core.module.validate`). `bin/build-modules-catalog.php` copies the block with resolved texts into `modules-catalog.json`, so an instance also offers modules it has not installed yet (from the cached update catalog).

## Engine

`ConfiguratorCatalog::current()` → `ConfiguratorEngine::resolve($catalog, $items, $industry)` → `ConfiguratorPlan::build()`. Pure, the same call serves the site, the deal card and agents.

- Queues: `now`, `next`, `later`, `no`.
- A pick drags its transitive `requires` (minus `system` / `hidden`) and the `part` modules of everything it drags.
- A dependency takes the **earliest** queue of its dependants; `no` on a needed dependency loses.
- An option without its parent is dropped; options are asked for every parent that is in (picked or joined).
- An integration is asked when it depends on no tile, or every tile it depends on is already in.
- `system` modules are always in the first queue and are not listed in the plan.
- Plan: modules per queue in dependency order with maturity and CLI lines (`module install`, `module activate [--accept-risk]`). The lines are complete — they are run on the client's instance; `installed` / `enabled` describe the instance that shows the plan.

## Site

1. Enable the switch in the host card (`/sites/hosts/{id}/edit`, event `sites.host_edit.sections|save`). Only an enabled host of kind `storefront` serves the widget.
2. The ready page is `/configurator` on that host. On any CMS page put the marker `{{configurator}}` on its own line; in a theme view call `<?= ConfiguratorWidget::html() ?>`.

Tile icons are same-origin. A module on disk uses its own SVG; otherwise `ConfiguratorIcons` serves `var/cache/configurator-icons/{id}/`. Cron `configurator.icons` fills missing files from the update source. The catalog JSON never points the browser at GitHub.

A page body is sanitized, so the marker becomes a plain link `#configurator`; styles and the script arrive through `sites.page.inject` and the script mounts the widget there. The draft lives in the visitor's `localStorage` — nothing is stored on the server until the form is sent.

Steps of the widget: industry → features → details (options) → integrations → summary with the request form. A link `/configurator?industry=clinic` opens the preset of that industry; a visitor who already has picks keeps them.

**Hand the request to an integrator.** `handoff_url` empty: this site shows the contact form. Set to the absolute configurator address of the integrator (`https://integrator.example/configurator/`): the summary step has no name, phone, email or consent. The button «Pass to the integrator» opens that address with the scope in the fragment `#scope=` (deflate + base64url: industry, items, other, and the sending host). The fragment is not sent to the server. The receiving configurator applies the scope, opens the summary and shows its own contact form. Items the receiver does not know are dropped and counted on the summary. `POST /configurator/request` on a site with `handoff_url` answers 409, so contacts cannot be posted there anyway. The lead note names the sending host.

**Form texts of a site.** Without listeners the form shows one short consent checkbox with the link from `consent_url`. A site pack changes that through EventBus `configurator.form.options` (`ConfiguratorHosts::formOptions()`):

| Key | Meaning |
|-----|---------|
| `consent_text`, `consent_link`, `consent_url` | wording of the mandatory checkbox and the link to the full text |
| `marketing` = `{text, link, url}` | optional mailing checkbox, never pre-checked; `null` = not shown |
| `after_send` = `{text, label, url}` | next step under «Request sent», for example a call booking page |

The answers reach `intake.request.accepted` as `payload.consent` and `payload.consent_marketing`; keeping a register of consents is the job of the pack.

## Routes

| Route | Access | Purpose |
|-------|--------|---------|
| `GET /configurator` | public on a host with the switch; staff preview on the admin host (no requests are taken there) | ready page |
| `GET /configurator/catalog.json` | same | items, industries, areas, groups, queues, widget texts, `csrf` |
| `POST /configurator/request` | public on a host with the switch | JSON `{name, phone, email, comment, industry, items, other, from?, consent, consent_marketing?, csrf}` → intake request |
| `GET\|POST /configurator/d/{token}` | signed token | personal link of a deal: the client reads and corrects the picks |
| `GET\|POST /configurator/deals/{id}` | `configurator.view` / `configurator.edit` (+ `crm.view`) | scope page: widget, plan, not-asked list, client link; `action=save\|rotate_link` |
| `GET\|POST /configurator/settings` | director | `consent_url`, `rate_per_minute`, `handoff_url`; rail section «Site» (one more tab of the site settings) |

Public POSTs go through the session CSRF check (the token comes with `catalog.json`), a per-IP minute limit (`rate_per_minute`, files under `var/configurator/throttle`), a honeypot field and a mandatory consent flag. The anonymous answer is only `{"ok":true}`.

## Lead and deal

- `POST /configurator/request` calls `IntakeProcessor::accept()` with the source `configurator` (created on first use) and `payload.configurator = {industry, items, other}`. The listener on `intake.request.accepted` stores it on the new lead with `origin: site` and adds a note. **Any** outside form posting to an intake webhook may send the same `configurator` object.
- A lead is a deal in a lead pipeline, so the picks stay when the lead is converted. On a lead the panel says it is reference information marked by the customer alone; after qualification the manager goes through it with the client (`origin: manager`).
- Deal card: panel «Rollout scope» (`crm.deal.sections`) is always open. It shows the queue matrix, the rollout plan by queue, and the personal link with WhatsApp / Telegram / email actions for the deal contacts. The actions open the messenger or the mail client with the link in the message; the manager sends it. `crm.deals.get` returns the same scope as `configurator` (`link`, `matrix`, `plan`, `not_asked`) when the caller has `configurator.view`.
- Personal link: `/configurator/d/{dealId}-{rev}-{signature}` (HMAC over `salts.site`), nothing is stored. An empty deal opens the configurator from the first step. `rotate_link` raises `rev` and kills earlier links. Saves by the client set `origin: client` and add a note.

Stored value:

```json
{"v":1,"industry":"beauty","origin":"site","items":{"booking":"now","banks":"next","banks_tochka":"next"},"other":"…","rev":1,"updated_at":1767000000,"updated_by":0}
```

## Agent ops

`configurator.catalog`, `configurator.deals.get` (state + `matrix` + `not_asked` + `plan` + `link`), `configurator.deals.save`, `configurator.deals.rotate_link`, `configurator.settings.get|save`; public: `configurator.page`, `configurator.request`, `configurator.link.get|save`. The personal link of a deal is also on `crm.deals.get` as `configurator.link`.

A dialog (bot or agent) needs nothing else: read the catalog, propose the industry preset, write the answers with `configurator.deals.save`, then ask what `not_asked` returns.

## Config

`cfg/modules/configurator.ini` (`modules/configurator/config.example.ini`): `consent_url`, `rate_per_minute`, `handoff_url`.
