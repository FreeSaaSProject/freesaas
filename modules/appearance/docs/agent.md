# Appearance (admin UI packs)

Product module `appearance`: CSS/JS **theme-packs** for the staff UI on top of `assets/css/core.css`. Independent of storefront `themes/` / `SiteTheme`.

## Mental model

| Piece | Role |
|-------|------|
| `modules/appearance/packs/<id>/` | Built-in packs (`liquid`, `oled`, `books`, `ny_frost`, …) |
| `var/appearance/packs/<id>/` | Uploaded packs |
| `cfg/modules/appearance.ini` | `default_pack`, `disabled_packs` (soft-delete for built-ins) |
| `html[data-theme-pack]` | Applied in `modules/core/views/layout.php` |
| Light/dark/system | Core `freesaas.theme` localStorage — chrome picker sets both pack + mode |

## Resolve

Free choice per user: `UserPrefs` `appearance.pack` → instance `default_pack` → stock (empty). Value `stock` / `none` forces stock chrome. No rollout gate, no seasonal stack, no opt-in.

## Chrome picker

When the module is enabled, the core light/dark/system switch is replaced by one appearance icon. The popover lists packs (including stock); each row has day / night / system. Footer link **Menu settings** → `/dashboard`.

## Pack contract

```
pack.json
assets/*.css   # prefer CSS variables under html[data-theme-pack="<id>"]
assets/*.js    # optional
preview.png    # optional
```

Upload rejects remote `@import` / `url(https:…)` / `javascript:` in CSS.

## Delete

Any pack except the instance **default** can be deleted. Uploaded packs are removed from disk; built-ins are added to `disabled_packs`.

## UI / agent

- `/appearance` — settings (SUPERADMIN for instance default / upload / delete)
- `/appearance/preview` — personal pack pick (`action=set_pack`; any logged-in staff, no `appearance.view`)
- `/appearance/pack-asset/{id}/{file}` — serve pack files (auth session)
- `/appearance/export/{id}` — zip download
- Session `agent.ops`: `appearance.get` / `.save` / `.preview` / `.export`

## Local package IO

Appearance packs are one kind of **local zip** (alongside modules and storefront themes). The appearance module claims `pack.json` via `update.local.*`. See [`docs/agents/update.md`](../../../docs/agents/update.md) § Local package import/export and CLI `package import|export`.

## Enable

```bash
php bin/freesaas.php module enable appearance --accept-risk --format=json
# or activate wizard: /modules/appearance/activate
```

Copy `modules/appearance/config.example.ini` → `cfg/modules/appearance.ini`, set `default_pack=liquid` (or `oled` / empty for stock).
