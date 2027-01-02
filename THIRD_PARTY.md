# Third-party components

Inventory of third-party / vendored material in the **public FreeSaaS**
distribution and how it relates to dual licensing (AGPL-3.0-or-later + optional
commercial license). **Nothing in this file authorizes removal or replacement**
of listed components; it is documentation only.

FreeSaaS first-party code is Copyright © 2026 Ilya Kleshnin
([`LICENSE`](LICENSE)). Third-party components remain under their own terms even
when FreeSaaS is used under a commercial license
([`COMMERCIAL-LICENSE.md`](COMMERCIAL-LICENSE.md)).

Audio-family notes also live in [`modules/audio/THIRD_PARTY.md`](modules/audio/THIRD_PARTY.md).

There is no Composer or npm lockfile; dependencies are either vendored in-tree
or (Google Fonts only) loaded at runtime from CDNs.

## Out of scope (not part of public FreeSaaS)

Instance-specific storefront themes and branding are **not** part of the public
FreeSaaS distribution. The LikeSpa pack lives in the private GitHub repository
[`ilcommm/freesaas-theme-likespa`](https://github.com/ilcommm/freesaas-theme-likespa)
and is deployed onto hosts as `themes/likespa/` (gitignored here). Do not treat
such themes as AGPL-covered FreeSaaS assets.

The public tree ships [`themes/default/`](themes/default/) as the reference
first-party storefront theme.

## Compatible / lower risk

| Component | Location | License (as found) | Notes |
|---|---|---|---|
| phpMorphy + morphology dicts | `modules/audio_pipeline/vendor/phpmorphy` | **LGPL-2.1+** (`LICENSE.LGPL-2.1.txt`, vendor README) | Sole lemmatizer for audio stem/reparse. Compatible with AGPL if notices kept. For commercial dual-license of FreeSaaS, keep as a separate LGPL library (do not strip LGPL rights). Binary dictionaries under `dicts/*.bin` are the standard phpMorphy morphology packs (RU/EN/DE/UA) as distributed with phpMorphy (Kamaev); historically derived from AOT / OpenCorpora-family morphology data. Redistribute with the LGPL notice; do not claim first-party authorship of dict binaries. |
| PHP QR Code (phpqrcode) | `modules/stickers/lib/phpqrcode` | **LGPL-3.0-or-later** (`LICENSE.LGPL-3.0.txt` + `LICENSE.GPL-3.0.txt`; vendor README) | Merged build **1.9.9 / 20130526** from http://phpqrcode.sourceforge.net/ (Dominik Dzienia; based on libqrencode LGPL 2.1). Used for sticker label QR. LGPL does not forbid commercial host builds, but library obligations remain (notices, replaceability / corresponding source for the LGPL library). Do not strip license texts. |
| Feather Icons (eye / eye-off) | Embedded SVG masks in `assets/css/core.css` (`.auth-pass-icon`) | **MIT** ([feathericons.com](https://feathericons.com)) | Password-visibility toggle only. |
| Lucide icons (subset, 369 symbols) | `modules/assistant/assets/vendor/lucide/` (`icons.svg`, `LICENSE`) | **ISC** (parts from Feather, **MIT**) | Icons of cards in assistant answers; loaded by the browser only when an answer has an icon. Keep `LICENSE`. |
| Phosphor Icons (subset) | `modules/core/assets/vendor/phosphor/` (`icons.svg`, `LICENSE`) and glyphs inside `modules/*/assets/catalog/*.svg` | **MIT** ([phosphoricons.com](https://phosphoricons.com)) | Rail menu glyphs and module catalog tiles. Keep `LICENSE`. |
| Chart.js 4.4.1 | `assets/vendor/chartjs/` (`chart.umd.min.js`, `LICENSE.md`) | **MIT** | Used by `modules/finance/views/balance.php` and `modules/wellness/views/calendar.php`. SHA-256 of umd: `d2af8974e95271638772e9e9524db5b9a6f58d6ec2d5d781400447b4a31c681e`. Keep `LICENSE.md`. |
| Apache ECharts 5.6.0 | `modules/bi/assets/vendor/echarts/` (`echarts.min.js`, `LICENSE`, `NOTICE`) | **Apache-2.0** (bundled zrender / related deps under Apache-2.0 / BSD-3-Clause as stated upstream) | Lazy-loaded by `modules/bi/assets/js/bi.js` for BI `chart` sections. SHA-256 of min: `bf4a223524e40b77c304bec67e1222cf551f14880cf42c69dc046558e11c07b1`. Keep `LICENSE` + `NOTICE`. Compatible with AGPL dual-license when notices preserved. |
| Google Fonts (DM Sans, Syne) | CDN in `modules/core/views/layout.php`, `layout_auth.php` | Typically OFL (font authors) | Runtime CDN (only remaining CDN dependency in the public PHP tree). |

## Runtime worker dependencies (not vendored in PHP tree)

| Component | Location | License (as found) | Notes |
|---|---|---|---|
| **Ultralytics YOLO** | `workers/plugins/video/requirements.txt` (`ultralytics>=8.4.0`) | **AGPL-3.0** (Ultralytics upstream; confirm current terms at install time) | Optional Mac/GPU worker for video analytics (`docs/agents/workers.md`). **Not** bundled in the PHP app tarball; installed by the operator on the worker host. FreeSaaS public AGPL distribution may use it when Ultralytics AGPL obligations are met on that worker. A FreeSaaS **commercial** license does **not** by itself grant rights to Ultralytics — closed/on-prem deployments that ship or run Ultralytics need a separate Ultralytics commercial license **or** must exclude/disable the video worker integration. |
| OpenCV (`opencv-python-headless`), Pillow, requests, urllib3 | `workers/plugins/video/requirements.txt` | Apache-2.0 / HPND / Apache-2.0 / MIT (typical) | Supporting libs for the video worker only. |
| requests, urllib3, psutil | `workers/core/requirements.txt`, `workers/plugins/whisper/requirements.txt` | Apache-2.0 / MIT / BSD (typical) | Workers host + Whisper pull client; not in PHP zip. |
| pydub, mutagen, tzdata, sounddevice, numpy, requests | `workers/plugins/audioloader/requirements.txt` | MIT / GPL-2+ (mutagen) / Apache-2.0 / MIT / BSD (typical) | Windows badge USB → FTP → ingest (`modules/audio/docs/audioloader.md`). Not in PHP zip; operator installs on the edge host. LAME/FFmpeg are separate binaries — see `workers/plugins/audioloader/THIRD_PARTY.md`. |
| **WeSpeaker** ONNX (`voxceleb_CAM++_LM.onnx`, optional ResNet34) + onnxruntime / kaldi-native-fbank / soundfile / numpy / **mlx** (Darwin-only) | `workers/plugins/diarize/` | Toolkit **Apache-2.0**; weights **CC-BY-4.0** (VoxCeleb, as stated by WeSpeaker); mlx typically Apache-2.0 | Optional Mac **voice vectorizer** (embed-only; file WeSpeaker diarize retired). Shared CAM++ weights used by `asr_dia` for speaker ID. Downloaded by `download-models`; not in PHP zip. Keep CC-BY attribution — see `workers/plugins/diarize/THIRD_PARTY.md`. Commercial FreeSaaS license does not remove CC-BY obligations for the weights. |
| **speech-swift** + **Nemotron-3-Diarization** (+ shared CAM++ / whisper.cpp) | `workers/plugins/asr_dia/` | speech-swift **Apache-2.0**; Nemotron weights **NVIDIA OpenMDW 1.1**; CAM++ as above; whisper.cpp typically MIT | Optional Apple Silicon **ASR-DIA** plugin (dia-first → ASR → CAM++). Binaries/models installed on the edge host only — see `workers/plugins/asr_dia/THIRD_PARTY.md` and `modules/audio_diarize/docs/agent.md`. FreeSaaS commercial license does **not** replace OpenMDW / CC-BY notices for those weights. |
| onnxruntime, numpy, requests (asr_dia pip) | `workers/plugins/asr_dia/requirements.txt` | Apache-2.0 / BSD / MIT (typical) | Edge host only; same families already listed for diarize/whisper. |
| certifi, trafilatura, pypdf, playwright | `workers/plugins/web/requirements.txt` | MPL-2.0 / Apache-2.0 / BSD-3-Clause / Apache-2.0 | Internet search and page reading for `websearch` (`modules/websearch/docs/agent.md`). Not in PHP zip; the operator installs them, and the Playwright browser, on the edge host. |
| **Ollama** + **Qwen3-Embedding-0.6B** | `workers/plugins/llm/` | Ollama **MIT**; model weights **Apache-2.0** | Optional embeddings for `memory` (`docs/agents/workers.md`). The plugin itself uses the Python standard library only. Not in PHP zip; the operator installs both on the edge host. |

## Intentionally not shipped

| Component | Notes |
|---|---|
| getID3 | GPL-2+ / commercial — documented in `modules/audio/THIRD_PARTY.md` as not vendored. Prefer not to add under AGPL dual-licensing without a clear decision. |
| audio.js / SWF | Obsolete; use native HTML5 `<audio>`. |
| LinguaStemRu | Former Porter/Snowball RU stemmer port (unclear provenance); removed — lemmatization is phpMorphy-only. |

## First-party (covered by project LICENSE)

| Location | Notes |
|---|---|
| `app/`, `bin/`, `modules/*/lib|pages|views|assets` (except vendor) | FreeSaaS first-party |
| `themes/default/` | First-party storefront theme |
| `assets/css/core.css`, `assets/js/core.js` | Admin chrome (Feather eye/eye-off masks attributed above) |

## Summary

- No GPL-only libraries are currently vendored in the public PHP tree.
- Ultralytics is an **optional AGPL worker dependency** (not vendored); commercial FreeSaaS
  licensees must license Ultralytics separately or omit `workers/plugins/video`.
- ASR-DIA edge deps (speech-swift Apache-2.0, Nemotron OpenMDW 1.1, WeSpeaker CAM++ CC-BY-4.0)
  stay on the worker host; commercial FreeSaaS does not waive those notices — see
  `workers/plugins/asr_dia/THIRD_PARTY.md`.
- Private / instance themes are out of scope for this file.
- No outstanding public review items for unclear-provenance code.
- phpMorphy (LGPL-2.1+) and phpqrcode (LGPL-3.0-or-later) stay manageable if
  notices and full GNU license texts are preserved.
