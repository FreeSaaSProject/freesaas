# Social (`social`)

Editorial hub: **materials** (ideas/articles) → multilingual **posts** (locale × format × channel) → account **channels** → reliable **outbox** with pluggable publishers.

**Maturity:** alpha — expect instability; diagnose and repair locally.

**Runtime:** `both` — admin editorial UI plus storefront mount (`SocialFront` on `sites.front.resolve`).

## Enable

```bash
php bin/freesaas.php module enable social --accept-risk --format=json
# soft deps as needed:
php bin/freesaas.php module enable media --accept-risk --format=json
php bin/freesaas.php module enable bots --format=json   # Telegram / Max
php bin/freesaas.php module enable sites --format=json  # CMS channel
```

Copy [`modules/social/config.example.ini`](../../modules/social/config.example.ini) → `cfg/modules/social.ini`.

## Concepts

| Entity | Role |
|--------|------|
| Material | Source idea/article; workflow `status` (`idea`…`archived`) independent of `editorial_status` (`unreviewed`…`needs_research`); `summary`, `material_kind` (empty→`source`), priority/score, fact/experience stamps, optional provenance; `author_name` + `sources`; linked posts via `material_id`; `used` includes indirect via `part_of` |
| Tags | Internal thematic dictionary (`base_social_material_tags` + M2N) — not public post hashtags; types `technology`/`domain`/`experience_type`/`other` |
| Relations | Typed links (`related`/`duplicate`/`part_of`/…); symmetric pairs stored once; no self-links; `part_of` cycle-safe |
| Series | Thematic ordered sets (`base_social_series` + M2M); one material may belong to many series |
| Post | Adaptation: `locale`, `format` (`article|text|image|carousel|video|reel`), channel, content status vs delivery; optional per-locale `author_name` (overrides material for storefront byline) |
| Channel | Concrete account (`driver` + settings); many Telegram/IG/site rows allowed |
| Outbox | Per post×channel delivery with lease, retries, payload snapshot, external ids |
| Policy | Module + channel override text for agents (MCP `social.policy.get`) |

Drivers (registry): `manual`, `telegram`, `max`, `sites`, `instagram`, `threads`. Meta is **not** the architecture center — add VK/etc. via the same `SocialPublisher` contract later.

## Telegram

1. Enable `bots`; pin a bot to purpose `social` (or set channel secret `bot_code` / `telegram_token`).
2. Channel settings JSON: `{"chat_id":"-100…","bot_code":"social","parse_mode":"HTML"}`.
3. Approval mode `full_auto` or `auto_after_approve` + approve the post; schedule or publish-now.
4. **Formatting:** post `body` is Telegram HTML (not re-escaped). Title is plain text wrapped in `<b>`. Transport is `BotClient` (`bots`): `sendWithImages(..., $parseMode, attachCaption: true)` puts caption+`parse_mode` on the first photo when text ≤1024 chars; longer text is photo(s) then `sendMessage` with `parse_mode`. Example body: `Hello <b>world</b> — <a href="https://freesaas.ru">site</a>`. Update **`bots` and `social` together** — social only orchestrates; it does not call Telegram HTTP directly.

## Max

1. Enable `bots`; register a Max bot in BotRegistry with `code=social`, `platform=max`, `purposes=social` (or channel secret `max_token` / `bot_code`).
2. Channel settings JSON: `{"chat_id":"-…","bot_code":"social"}`. Negative `chat_id` = Max group/channel; positive = dialog (`user_id`).
3. Formats in v1: `text` / `image` / `carousel` / `article` (no `video`/`reel` until BotClient Max video upload exists).
4. Same approval / outbox / cron as Telegram (`social.outbox_tick`).

## Sites

Channel settings:

| mode | Behavior |
|------|----------|
| `mount` (default) | **No CMS copy.** Storefront resolves `/blog/{slug}` from the social post via `sites.front.resolve` + `SocialFront`. Index `/blog/` is the social listing by default (`mount_index` defaults on; set `mount_index=0` to leave the CMS page). |
| `cms` | Legacy upsert into `base_page_categories` (`parent_page_id`, `cms_page_id`, locale `link_rw`). |

Example mount: `{"site_host_id":1,"url_prefix":"/blog","mode":"mount","index_lede":"…","featured_post_id":0,"index_per_page":12,"tag_nav_limit":8}`.

**Storefront blog UI:** `SocialFront` builds DTOs and renders theme partials `blog_*` (fallback `modules/social/views/storefront/`). Channel settings: `index_title`, `index_lede`, `featured_post_id` (0 = latest), `index_per_page`, `tag_nav_limit`. Covers from media `kind=cover` (else first image / first `<img>` in HTML). End-of-article gallery (`figures`) skips attachments already referenced in `html_body` (`/media/o/{id}/…` or matching `src`/`srcset`). Hashtags: `NAME` + optional `NAMES_JSON` (`{"ru":"…","en":"…"}`) via `SocialHashtagsRepository::displayName($locale)`; non-ru storefronts fall back to `names.en` or a humanized slug when `NAME` is Cyrillic. Optional home teaser: `SocialFront::renderLatestPartial(['limit'=>3])` from a theme home partial. `sites.page.inject` embeds `blog.css` (and article progress JS / OG / JSON-LD) for mount paths and whenever the latest block rendered on the page.

**Blog SoT (mandatory):** article bodies live in Social only — materials → posts → sites channel `mode=mount`. Prefer `mode=mount`; `mode=cms` is legacy and reintroduces a second copy.

**Nav stub (CMS):** themes that build the header from `Sites → Articles` need an **enabled root CMS page** with `link_rw` equal to the channel `url_prefix` (and a locale twin with the same `link_rw`) so the blog item appears in the menu. Keep that stub empty — Social still renders the mount via `SocialFront` + `menuFlatPrefixes`. Do **not** enable per-post CMS copies under `{prefix}/{slug}/` (feed/sitemap drift). Evergreen marketing pages stay in CMS on other paths.

**Covers / figures:** upload with `POST /agent/media/upload` (or `/media/upload`) `owner_table=base_social_posts` (or `base_social_materials` for locale reuse), `owner_id=…`, `kind=cover|image|gallery`, optional `alt`/`caption` maps. Cards use thumb; article hero/figures use full URL + srcset. Editorial HTML classes (`article-lead`, `article-callout`, `article-takeaway`, `article-steps`, `article-comparison`, `article-figure`, `article-figure-wide`) survive `rich_html` sanitizer (no inline JS/styles).

**Outbox UI:** `/social/outbox` shows post title/slug and channel name; Mark posted is for `manual` / non-sites `manual_place` (hidden when `sent`); Retry for failures. Sites channels default to `full_auto`. Sites `mount` is already live by `content_status`+`publish_at` — drain auto-reconciles pending rows via `SitesPublisher::probe` (ignores deferred `NEXT_ATTEMPT_AT` from old `manual_place`), so operators should not need Mark for blog mounts.

**Schedule SoT:** a post has at most one unsent outbox row, moved by one mechanism — `SocialOutboxRepository::syncSchedule()` — from every entry point: `social.posts.schedule` / UI «schedule» (`SocialWorkflow::schedulePost`), editor save and `social.posts.update` (`SocialWorkflow::updatePost`, only when `publish_at` changes), and publish now (reuses the row, never a second send). Cancel: `social.posts.unschedule` / UI «Cancel publication» (`SocialWorkflow::unschedulePost`) cancels unsent rows and returns the post to `draft`. Once a worker took the row (`claiming`/`sending`) or it is `sent`, schedule/update/publish-now/unschedule fail with `SocialScheduleException` → HTTP **409** `{code: in_flight|already_sent, outbox_id}` and the post is left untouched (no date-only change). Content edits keep the same row consistent: when what reaches the channel changes (title, text, links/UTM, hashtags, images, channel — `SocialPostsRepository::deliveryFingerprint`), `SocialOutboxRepository::syncPayload()` refreshes the unsent row's snapshot + revision and keeps its date/status/retry gate (the drain publishes the snapshot); during `claiming`/`sending` such an edit is refused with 409 `in_flight` and nothing is written. A no-op re-save and non-delivered fields (timezone, status) are not "content". `sent` cards stay editable; sent outbox rows are never modified. Clearing `publish_at` on a scheduled post is refused — unschedule instead. Regression: `php bin/check-social-schedule.php` (in smoke).

## Preview

"Preview" (button in the editor and on the post card, any status) → `/social/posts/{id}/preview` (`{id}` = 0 for a new post), op `social.posts.preview` (`POST /agent/social/posts/preview`, `social.view`). **Read-only by construction:** `SocialPreview::forPost` builds a candidate (`SocialPostsRepository::previewCandidate` = saved row + unsaved editor fields, same parser `SocialPostForm` as save), never writes post/outbox/journal/status/date and never calls a channel (no test sends). Responses carry `Cache-Control: no-store` + `X-Robots-Tag: noindex`; blog HTML gets `<meta robots noindex>` and no canonical. The editor posts the form (nothing saved); `?channel_id=` / the switcher previews the same content in another channel.

Per driver, publishers implement `SocialPreviewable::preview(array $snapshot)` → `{mode: frame|inline, title, html, warnings[], facts{}, plan?}`; a driver without it returns `supported=false` + a warning. New driver = implement the interface, built from the same code as `publish()`.

- **sites (blog):** the real storefront render — `SocialFront::previewArticle` runs `SocialFront::renderPost` inside `SitesHostContext::runAs(site_host_id, …)` (host theme + locale, partials `blog_*`, cover/typography/author/date/tags), shown in a script-less sandboxed `srcdoc` iframe with a desktop/mobile switch.
- **telegram:** `TelegramPublisher::compose()` is the one text/attachment builder shared with `publish()`; `BotClient::planTelegram()` / `telegramCaption()` hold the real send rules (caption ≤ 1024 only with `attachCaption` and no buttons, album cap 10, video caption cut, 4000-char chunking, parse_mode). `SocialTelegramHtml` renders the allow-listed Telegram HTML subset and warns about tags Telegram would reject.

**Share link (no login):** `social.posts.preview_link` (`POST /social/api/posts/preview-link`, token twin `/agent/social/posts/preview-link`, `social.edit`) with `id`, optional `ttl_hours` (default 24, max 72) and `channel_id`, returns an absolute `url` (`/social/preview/{token}` on `app.admin_host`) that a plain browser opens without cookies or login: the full storefront page (real theme, host locale, cover and inline images from public media / theme assets) or the Telegram message preview. The page always shows the **current saved revision** of that one post, so an agent edits, saves and reloads. The link is **stateless** (no table): token = `{post_id}-{channel_id}-{expires}-{hmac}`, HMAC-SHA256 over those three values with a key derived from `salts.site`; it is bound to one post (optionally one channel), cannot be forged, extended or reused for another post, and every bad / forged / expired link answers the same 404. Trade-off: no early revoke - keep lifetimes short; deleting the post kills its links. Responses: `Cache-Control: no-store`, `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer`, no session cookie. Creating or opening a link never changes post status/date or the outbox. Like every module write op, it needs a staff session (MCP/OAuth user), not the bare instance agent token.

Regression: `php bin/check-social-preview.php` (in smoke; includes link signing, forgery, expiry, scope, latest revision, no outbox changes).

## Meta (Instagram / Threads)

Settings UI `/social/settings`: access token + `public_base_url` (HTTPS URLs for media). Channel settings: `ig_user_id` or `threads_user_id`. Container id stored on outbox for probe-before-retry.

## Cron

Host `*/5` → `/cron/tick` (or `php bin/freesaas.php cron tick`) runs `social.outbox_tick`.

## Agent ops

Two surfaces, same handlers:

| Surface | Paths | Auth | MCP `/llm/mcp` |
|---------|-------|------|----------------|
| Session (product) | `/social/api/*` (+ UI `/social/*`) | staff session / OAuth (`social.*` permissions) | yes (`social.policy.get`, `social.materials.list`, …) |
| Agent-token | `/agent/social/*` | `app.agent_token` | no (`social.token.*`, `assistant: false`) |

Both surfaces stay available: MCP/assistant use session paths; remote/CLI install agents use the token twins. OAuth scopes stay `ops.read` / `ops.write` only — **no per-module scopes**. After enabling `social`, reconnect is not required for scopes; the consenting staff user must have `social.*` grants (activate wizard grants the director full rights). Secrets never returned — only `secrets_configured`.

Materials backlog ops (prefer compact lists to avoid MCP truncation):

| Op | Notes |
|----|-------|
| `social.materials.list` | Server pagination: `page`, `per_page`, `has_more`, `total`; default `compact=1`; filters `q`, `editorial_status`, `tag`/`tags`/`tag_ids` (AND), `series_id`, `used` (direct or `part_of` indirect) |
| `social.materials.batch_get` | `ids[]` + optional `fields[]` / `compact` / `with_relations=1` |
| `social.materials.get` | Full material + posts + relations + series |
| `social.materials.moderate` | Same editorial_status for many ids |
| `social.materials.bulk_update` | **Per-item** patches up to 50 (`items[{id,…}]`); tags modes `add`/`remove`/`replace`; one failure does not stop the batch |
| `social.materials.summary` | Aggregates by editorial/status/priority/tags/series/used |
| `social.tags.*` | Internal tag dictionary CRUD + `merge` |
| `social.relations.*` | List/create/delete/`bulk_create` typed links |
| `social.series.*` | CRUD thematic series |

Do **not** auto-generate summaries or editorial metadata — the editor fills them. Empty `material_kind` is seeded to `source` on migrate.

## Tables

`base_social_materials`, `base_social_material_tags`, `base_social_material_tag_links`, `base_social_material_relations`, `base_social_series`, `base_social_series_materials`, `base_social_posts`, `base_social_channels`, `base_social_outbox`, `base_social_assets`, `base_social_hashtags`, `base_social_post_*`, `base_social_policy`, `base_social_journal`, stub `base_social_metrics`.

## Not in v1

- Embeddings / vector DB / auto LLM classification
- Graphical relation editor
- CCTV `video` module reuse
- Full metrics ingestion
- Legacy `base_postings` migrator
