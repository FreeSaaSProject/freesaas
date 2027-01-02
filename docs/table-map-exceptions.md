# Table map exceptions

Rows the module manifests cannot express. Appended by `bin/build-table-map.php`.

| Table(s) | Owner module | Notes |
|---|---|---|
| ~~`base_system`~~ (legacy) | — | Settings moved to ini: company → `[app] instance`; SEO/tel → `[sites]`; work hours → `[calendar]`; flyer/promo/free ticket → `[likespa]`; day bounds → `[audio_reports]`. Copied by `*_from_base_system` migrations; the table is no longer owned by any module — drop it as a foreign table in `/db` after migrate |
