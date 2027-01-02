# media — attachments & public image library

Alpha module: store resized images (local `var/media` or FTP) keyed by **owner table + id**, plus a **public library** for URL fields (staff photo, product cover, site `bg_url`, …). Photo **requirements** stay on scope tables (`base_procedure_types`, `base_products`).

## Access

| Surface | Who |
|---------|-----|
| `/media`, `/media/requirements` journal, `/media/settings`, bulk delete | `SUPERADMIN_ACCESS` + `media.manage` |
| Upload / private file | Logged-in; ACL via EventBus `media.owner.acl` + owner `upload_permission` |
| Public object URL `/media/o/{id}/{token}` | Anonymous (only `VISIBILITY=1` + matching token) |
| Photo kinds for procedures (`before` / `after` / `zone` / `other`) | Fixed in `MediaOwners` for `base_procedures` |
| Library kinds (`image` / `other`) | Public by default; owner_table=`media_library` |

### Owner-only files (`base_mem_*`)

Files of personal chats are visible to their author only: no `SUPERADMIN_ACCESS` bypass, no public URL, absent from the `/media` journal. `MediaUpload::original()` keeps the original untouched (any type, thumbnail for images when memory allows); identical files of one author are stored once (`SHA256`) and removed with the last row that uses them. Images, PDF, plain text, audio and video open in the browser, everything else is served as a download.

### Articles as KB (`base_news`)

Owner `base_news` (kinds `image`/`other`, private). On `/news/{id}` for **TYPE=1** articles (not folders) media renders an image panel via `core.news_item.section`. View ACL = `NewsRepository::canView` (+ archive subtree for non-directors); upload = `NewsRepository::canEdit` on the row. Upload API unchanged: `POST /media/upload` with `owner_table=base_news&owner_id=<news id>`. Images only (JPEG/PNG/WebP) — media does not store PDFs/docs yet.

Private files are **never** under the web root. Serve ACL paths `/media/file/{id}` and `/media/thumb/{id}`, or public `/media/o/{id}/{token}`.

## Agent recipe (no FTP)

1. Upload → get `public_url`
2. Patch the entity URL field (`photo`, `cover_url`, `bg_url`, …)

### Surface B (session / staff MCP)

```http
POST /media/upload
Content-Type: application/json
Accept: application/json

{
  "owner_table": "media_library",
  "kind": "image",
  "content_base64": "<…>",
  "filename": "avatar.jpg"
}
```

Response includes `public_url` (e.g. `/media/o/12/abcdef…`). Then:

- Staff photo: `POST /users/{id}/edit` with `photo=<public_url>`
- Product cover: `POST /products/{id}/edit` with `cover_url=<public_url>`
- Page background: `POST` sites page update with `bg_url=<public_url>`

Optional: bind upload to an owner (`owner_table=base_users`, `owner_id=…`, `kind=avatar`) for journal grouping; still set the VARCHAR yourself.

Localized alt/caption in `META_JSON`: `{"alt":{"ru":"…","en":"…"},"caption":{"ru":"…","en":"…"}}` (or a plain string). Pass `alt` / `caption` on upload, or `POST /media/{id}/meta` / `POST /agent/media/meta`. Storefront helpers: `MediaPublic::localizedText`, `MediaPublic::imageAttrs` (full URL + thumb srcset).

For blog locale twins, prefer `owner_table=base_social_materials` so one illustration is reused across RU/EN posts; post-level `base_social_posts` still works for covers.

List owners: `GET /media/owners`. List files: `GET /media/for-owner?owner_table=…&owner_id=…`.

### Surface A (`X-FreeSaaS-Agent-Token`)

Same contract under `/agent/media/upload`, `/agent/media/owners`, `/agent/media/for-owner` (see `MediaAgentOps`).

## Settings (`cfg/modules/media.ini`)

- `mode` = `local` \| `ftp`
- Resize: `max_upload_bytes`, `max_edge_px` (default 2048), `thumb_edge_px` (400), `jpeg_quality`, `strip_exif`
- FTP + **Copy FTP from audio/backups** (credentials; path `/freesaas-media`)

## Consumers

- Procedure edit panel (`procedures.edit.sections`) — private attachments
- Soft upload buttons next to URL fields (users photo, product `COVER_URL`, sites `bg_url`) via `MediaUrlField`
- Requirements editors on procedure type / product cards

Enable with risk ack: `module enable media --accept-risk`.
