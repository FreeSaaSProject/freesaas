# Social (`social`)

Editorial hub: **materials** (ideas/articles) → multilingual **posts** (locale × format × channel) → account **channels** → reliable **outbox** with pluggable publishers.

**Maturity:** alpha — expect instability; diagnose and repair locally.

**Runtime:** `both` — admin editorial UI plus storefront mount (`SocialFront` on `sites.front.resolve`).

## Enable

```bash
php bin/freesaas.php module enable social --accept-risk --format=json
# soft deps as needed:
php bin/freesaas.php module enable media --accept-risk --format=json
php bin/freesaas.php module enable bots --format=json   # Telegram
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

Drivers (registry): `manual`, `telegram`, `sites`, `instagram`, `threads`. Meta is **not** the architecture center — add VK/etc. via the same `SocialPublisher` contract later.

## Telegram

1. Enable `bots`; pin a bot to purpose `social` (or set channel secret `bot_code` / `telegram_token`).
2. Channel settings JSON: `{"chat_id":"-100…","bot_code":"social","parse_mode":"HTML"}`.
3. Approval mode `full_auto` or `auto_after_approve` + approve the post; schedule or publish-now.

## Sites

Channel settings:

| mode | Behavior |
|------|----------|
| `mount` (default) | **No CMS copy.** Storefront resolves `/blog/{slug}` from the social post via `sites.front.resolve` + `SocialFront`. Index `/blog/` is the social listing by default (`mount_index` defaults on; set `mount_index=0` to leave the CMS page). |
| `cms` | Legacy upsert into `base_page_categories` (`parent_page_id`, `cms_page_id`, locale `link_rw`). |

Example mount: `{"site_host_id":1,"url_prefix":"/blog","mode":"mount"}`.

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
