# Agent runbooks

Operation-first guides (not project history). Platform standard: [`../agent-native-audit.md`](../agent-native-audit.md). Hard rules: [`../../AGENTS.md`](../../AGENTS.md). License/CLA: [`../../LICENSE`](../../LICENSE), [`../../CONTRIBUTING.md`](../../CONTRIBUTING.md).

| Runbook | When |
|---------|------|
| [QUICKSTART.md](QUICKSTART.md) | Fast path: config → bootstrap → doctor/smoke |
| [agent-surfaces.md](agent-surfaces.md) | Platform `agent_token` vs product session/MCP/OAuth |
| [security-review-guide.md](security-review-guide.md) | Reviewing a security fix: recurring fail-open classes, where gates belong, verify commands |
| [security-hardening-checklist.md](security-hardening-checklist.md) | Per-finding review checklist for the `security/fix-audit-findings` branch |
| [connect-mcp.md](connect-mcp.md) | Connect external agents (MCP hub) |
| [ai-clients.md](ai-clients.md) | AI client compatibility: live, protocol, experimental |
| [client-mcp.md](client-mcp.md) | Public client MCP `/mcp` per storefront domain: agents book on behalf of clients (no auth); tool registry for modules |
| [connect-chatgpt.md](connect-chatgpt.md) / [connect-codex.md](connect-codex.md) / [connect-cursor.md](connect-cursor.md) / [connect-claude-code.md](connect-claude-code.md) / [connect-gemini.md](connect-gemini.md) | Per-environment 5-minute connect |
| [repair.md](repair.md) | Doctor codes → next command → upstream issue |
| [upstream.md](upstream.md) | Doctor → issue → CLA → PR flywheel |
| [mcp-catalog.md](mcp-catalog.md) | How to list instance MCP in external catalogs |
| [../LAUNCH.md](../LAUNCH.md) | Maintainer launch narrative |
| [DISTRIBUTION_REPORT.md](DISTRIBUTION_REPORT.md) | Agent Skills / skills.sh distribution status |
| [skill-activation-matrix.md](skill-activation-matrix.md) | Prompt → skill smoke matrix (test A) |
| [../../.agents/skills/](../../.agents/skills/) | Portable Agent Skills (discovery, deploy, module-config) |
| [install.md](install.md) | Greenfield / shared-host bootstrap (first admin + token + migrate) |
| [sites.md](sites.md) | Public storefront (`site.php`): hosts, themes, cart, **`sites.status` diagnose**, agent JSON |
| [webanalytics.md](webanalytics.md) | Cookieless web analytics: collect, GeoIP upload, optional daily uniques, BI dashboard |
| [booking.md](booking.md) | Slot engine + advance book into orders (alpha); cart wizard; `/t` later |
| [themes.md](themes.md) | Port legacy skin → `themes/<id>/`, bind host, sync to storefront copy |
| [create-module.md](create-module.md) | New product module |
| [authoring-contract.md](authoring-contract.md) | Stable create → enable → validate → bump → catalog |
| [modify-module.md](modify-module.md) | Change existing module / field / EventBus |
| [migrations.md](migrations.md) | Schema / data migrators |
| [db-backup.md](db-backup.md) | DB hub: dump/restore/maintenance (`/db`, owned for agents) |
| [backups.md](backups.md) | Scheduled DB+files → FTP/FTPS, CDC hourly incr, restore wizard |
| [standby.md](standby.md) | Warm standby replication (`backups`) |
| [bank-plugin.md](bank-plugin.md) | Authoring/configuring `type=bank` provider plugins for `banks` |
| [sms.md](sms.md) | SMS hub: queue, drain, aggregator choice |
| [sms-plugin.md](sms-plugin.md) | Authoring `type=sms` aggregator plugins |
| [asr_dia.md](asr_dia.md) | Cabin speaker diarization (`audio_diarize`, WeSpeaker on edge) |
| [localization.md](localization.md) | New locale |
| [remote-api.md](remote-api.md) | Shared hosting: HTTPS `/agent/*` + token |
| [update.md](update.md) | Self-update: core + private module zips (`cfg/updates.ini`) |
| [demo.md](demo.md) | Public demo stands: `demo_readonly`, provision, update CLI, nightly restore |
| [module-agent-api.md](module-agent-api.md) | Product JSON ops (`module.json` → `agent.ops` on all modules; session auth) |
| [assistant.md](assistant.md) | In-system LLM harness (UI + bot, tools, confirm writes) |
| [assistant-groups.md](assistant-groups.md) | Max group channel: mention → draft → manager confirm |
| [audio-summaries.md](audio-summaries.md) | Audio summary profiles: construct + run via JSON |
| [audio-scripts-debug.md](audio-scripts-debug.md) | Remote script debug via `/agent/audio_*` (token): scripts, dicts, collections, instances, day-reparse |
| [llm.md](llm.md) | LLM tokens, OAuth/MCP adapter, chat op, audio studies |
| [clients.md](clients.md) | Client CRM: list/get/create/update + statuses/tags JSON |
| [acquisition.md](acquisition.md) | Soft first-touch sources + inquiry/call journal (beta) |
| [bonuses.md](bonuses.md) | Client loyalty ledger + event apply (JSON) |
| [ledger.md](ledger.md) | Company accounts / DPS (cash-flow moves) / recon / promised payments (JSON) |
| [recons.md](recons.md) | Day board of account reconciliations (`recons`) |
| [ledger-chart.md](ledger-chart.md) | Agent-led chart seeding (three-root skeleton, FOT + act_in, no hardcoded article names) |
| [bots.md](bots.md) | Telegram/Max transport, queue, webhooks, BotPlugins; `/agent/bots/*` repair |
| [mail.md](mail.md) | SMTP email transport, queue, `mail.send`; `/agent/mail/*` |
| [notify.md](notify.md) | Rules, confirmations, journal; `/agent/notify/*` |
| [gcal.md](gcal.md) | Google Calendar sync; `/agent/gcal/*` diagnose/repair |
| [likespa-restores.md](likespa-restores.md) | Spa instance pack: legacy cutover, restores, FREE_TICKET, settlement JSON |
| [terminals.md](terminals.md) | Terminals/therms: registry, occupancy, sync jobs + JSON |
| [yclients.md](yclients.md) | YClients pull: settings tokens, session ping, clients import JSON |
| [clientics.md](clientics.md) | Clientics dual-run: SoT appointments, clients/appointments pull, outbox push, inventory |
| [cron.md](cron.md) | Platform hard cron: `/cron/tick`, `Cron::register`, journal |
| [long-jobs.md](long-jobs.md) | Heavy ops: `LongJob` start/tick/cancel, module budgets, agent surfaces, UI overlay |
| [debugging.md](debugging.md) | Health, blocked modules, workers |
| [workers.md](workers.md) | Edge workers host Mac/Windows: whisper/diarize/asr_dia, video, audioloader, freesaas, agent_host, timetrack_cursor, egisz (+ llm stub); dashboard / gateway / logs — index [`workers/README.md`](../../workers/README.md) |
| [audioloader.md](audioloader.md) / [audioloader-worker.md](audioloader-worker.md) | Pointer → workers.md (badge USB → FTP → ingest plugin) |
| [video-worker.md](video-worker.md) | Pointer → workers.md (video plugin) |
| [whisper-worker.md](whisper-worker.md) | Pointer → workers.md (whisper plugin) |
| [core.md](core.md) | Platform core: users, news, modules, help (`core.help.*`) |
| [cases/](cases/) | Reproducible agent scenario benchmarks |
| [showcase/](showcase/) | Real staff asks to Max (warehouse, shifts, vacation, calendar) |
| [../skills/](../skills/) | Short in-repo command recipes (create-module, diagnose, …); portable skills live in [`.agents/skills/`](../../.agents/skills/) |

### Product modules (`module.json` → `agent.docs`)

Staff/MCP how-to uses these via `core.help.search` / `core.help.get`. Keep **Human UI** updated with the module.

| Runbook | Module |
|---------|--------|
| [asr.md](asr.md) | `asr` |
| [audio.md](audio.md) | `audio` |
| [audio_dicts.md](audio_dicts.md) | `audio_dicts` |
| [audio_llm.md](audio_llm.md) | `audio_llm` |
| [audio_pipeline.md](audio_pipeline.md) | `audio_pipeline` |
| [audio_phrases.md](audio_phrases.md) | `audio_phrases` |
| [audio_script_coach.md](audio_script_coach.md) | `audio_script_coach` |
| [audio-summaries.md](audio-summaries.md) | `audio_reports` |
| [banks.md](banks.md) | `banks` |
| [bi.md](bi.md) | `bi` |
| [bonuses.md](bonuses.md) | `bonuses` |
| [booking.md](booking.md) | `booking` |
| [bots.md](bots.md) | `bots` |
| [mail.md](mail.md) | `mail` |
| [notify.md](notify.md) | `notify` |
| [cabinets.md](cabinets.md) | `cabinets` |
| [calendar.md](calendar.md) | `calendar` |
| [catalog.md](catalog.md) | `catalog` |
| [certificates.md](certificates.md) | `certificates` |
| [clientics.md](clientics.md) | `clientics` |
| [client-mcp.md](client-mcp.md) | `client_mcp` |
| [clients.md](clients.md) | `clients` |
| [comments.md](comments.md) | `comments` |
| [contracts.md](contracts.md) | `contracts` |
| [finance.md](finance.md) | `finance` |
| [funds.md](funds.md) | `funds` |
| [budget.md](budget.md) | `budget` |
| [planner.md](planner.md) | `planner` |
| [gcal.md](gcal.md) | `gcal` |
| [ledger.md](ledger.md) | `ledger` |
| [likespa-restores.md](likespa-restores.md) | `likespa` |
| [liquid_assets.md](liquid_assets.md) | `liquid_assets` |
| [llm.md](llm.md) | `llm` |
| [norms.md](norms.md) | `norms` |
| [orders.md](orders.md) | `orders` |
| [payments.md](payments.md) | `payments` |
| [poll_invites.md](poll_invites.md) | `poll_invites` |
| [polls.md](polls.md) | `polls` |
| [procedures.md](procedures.md) | `procedures` |
| [procents.md](procents.md) | `procents` |
| [rates.md](rates.md) | `rates` |
| [recons.md](recons.md) | `recons` |
| [remittances.md](remittances.md) | `remittances` |
| [laundry.md](laundry.md) | `laundry` |
| [sites.md](sites.md) | `sites` |
| [webanalytics.md](webanalytics.md) | `webanalytics` |
| [staff_reports.md](staff_reports.md) | `staff_reports` |
| [stickers-qr.md](stickers-qr.md) | `stickers` |
| [stocks.md](stocks.md) | `stocks` |
| [suppliers.md](suppliers.md) | `suppliers` |
| [tables.md](tables.md) | `tables` |
| [terminals.md](terminals.md) | `terminals` |
| [units.md](units.md) | `units` |
| [update.md](update.md) | `updates` |
| [vacations.md](vacations.md) | `vacations` |
| [wellness.md](wellness.md) | `wellness` |
| [workweeks.md](workweeks.md) | `workweeks` |
| [yclients.md](yclients.md) | `yclients` |
| [assistant.md](assistant.md) | `assistant` |
| [assistant-groups.md](assistant-groups.md) | `assistant_groups` |
| [abcd.md](abcd.md) | `abcd` |
| [acquiring.md](acquiring.md) | `acquiring` |
| [advisor.md](advisor.md) | `advisor` |
| [sales_sla.md](sales_sla.md) | `sales_sla` |
| [ai-employees.md](ai-employees.md) | `ai_employees` |
| [ai-employees-bot.md](ai-employees-bot.md) | `ai_employees_bot` |
| [amocrm.md](amocrm.md) | `amocrm` |
| [backups.md](backups.md) | `backups` |
| [bitrix.md](bitrix.md) | `bitrix` |
| [branches.md](branches.md) | `branches` |
| [client_portal.md](client_portal.md) | `client_portal` |
| [courses.md](courses.md) | `courses` |
| [crm.md](crm.md) | `crm` |
| [docs.md](docs.md) | `docs` |
| [egisz.md](egisz.md) | `egisz` |
| [import.md](import.md) | `import` |
| [medcard-audio.md](medcard-audio.md) | `medcard_audio` |
| [media.md](media.md) | `media` |
| [poll_speech.md](poll_speech.md) | `poll_speech` |
| [projects.md](projects.md) | `projects` |
| [resources.md](resources.md) | `resources` |
| [social.md](social.md) | `social` |
| [timetrack.md](timetrack.md) | `timetrack` |
| [video.md](video.md) | `video` |
| [video-label.md](video-label.md) | `video_label` |

Canonical CLI: `php bin/freesaas.php … --format=json`. First bring-up: `bootstrap` or `POST /agent/bootstrap`. HTTP twin: `/agent/*` (see remote-api). Diagnose: `doctor`. Smoke: `php bin/smoke.php`.
