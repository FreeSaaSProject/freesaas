# Agent runbooks

Operation-first guides (not project history). Platform standard: [`../agent-native-audit.md`](../agent-native-audit.md). Hard rules: [`../../AGENTS.md`](../../AGENTS.md). License/CLA: [`../../LICENSE`](../../LICENSE), [`../../CONTRIBUTING.md`](../../CONTRIBUTING.md).

This index is hand-maintained. Product runbooks live in `modules/<id>/docs/` (`agent.docs` in `module.json`); staff help reads those through `core.help.search` / `core.help.get`. Inventory of modules: [`../MODULES.md`](../MODULES.md).

| Runbook | When |
|---------|------|
| [QUICKSTART.md](QUICKSTART.md) | Fast path: config → bootstrap → doctor/smoke |
| [agent-surfaces.md](agent-surfaces.md) | Platform `agent_token` vs product session/MCP/OAuth |
| [security-review-guide.md](security-review-guide.md) | Reviewing a security fix: recurring fail-open classes, where gates belong, verify commands |
| [security-hardening-checklist.md](security-hardening-checklist.md) | Per-finding review checklist for the `security/fix-audit-findings` branch |
| [repair.md](repair.md) | Doctor codes → next command → upstream issue |
| [upstream.md](upstream.md) | Doctor → issue → CLA → PR flywheel |
| [../LAUNCH.md](../LAUNCH.md) | Maintainer launch narrative |
| [DISTRIBUTION_REPORT.md](DISTRIBUTION_REPORT.md) | Agent Skills / skills.sh distribution status |
| [skill-activation-matrix.md](skill-activation-matrix.md) | Prompt → skill smoke matrix (test A) |
| [../../.agents/skills/](../../.agents/skills/) | Portable Agent Skills (discovery, deploy, module-config) |
| [install.md](install.md) | Greenfield / shared-host bootstrap (first admin + token + migrate) |
| [themes.md](themes.md) | Port legacy skin → `themes/<id>/`, bind host, sync to storefront copy |
| [create-module.md](create-module.md) | New product module |
| [authoring-contract.md](authoring-contract.md) | Stable create → enable → validate → bump → catalog |
| [modify-module.md](modify-module.md) | Change existing module / field / EventBus |
| [migrations.md](migrations.md) | Schema / data migrators |
| [db-backup.md](db-backup.md) | DB hub: dump/restore/maintenance (`/db`, owned for agents) |
| [localization.md](localization.md) | New locale |
| [remote-api.md](remote-api.md) | Shared hosting: HTTPS `/agent/*` + token |
| [update.md](update.md) | Self-update: core + private module zips (`cfg/updates.ini`) |
| [module-agent-api.md](module-agent-api.md) | Product JSON ops (`module.json` → `agent.ops` on all modules; session auth) |
| [cron.md](cron.md) | Platform hard cron: `/cron/tick`, `Cron::register`, journal |
| [long-jobs.md](long-jobs.md) | Heavy ops: `LongJob` start/tick/cancel, module budgets, agent surfaces, UI overlay |
| [debugging.md](debugging.md) | Health, blocked modules, workers |
| [workers.md](workers.md) | Edge workers host Mac/Windows: whisper/diarize/asr_dia, video, audioloader, freesaas, agent_host, timetrack_cursor, egisz (+ llm stub); dashboard / gateway / logs — index [`workers/README.md`](../../workers/README.md) |
| [../security/](../security/) | Instance-owner security pack: overview, control matrix, hardening checklist, known limitations |
| [cases/](cases/) | Reproducible agent scenario benchmarks |
| [showcase/](showcase/) | Real staff asks to Max (warehouse, shifts, vacation, calendar) |
| [../skills/](../skills/) | Short in-repo command recipes (create-module, diagnose, …); portable skills live in [`.agents/skills/`](../../.agents/skills/) |

### Module runbooks (examples)

| Topic | Path |
|-------|------|
| Staff MCP connect | [`modules/llm/docs/connect-mcp.md`](../../modules/llm/docs/connect-mcp.md) |
| Public client MCP | [`modules/client_mcp/docs/agent.md`](../../modules/client_mcp/docs/agent.md) |
| Security module | [`modules/security/docs/agent.md`](../../modules/security/docs/agent.md) |
| Core | [`modules/core/docs/agent.md`](../../modules/core/docs/agent.md) |

Canonical CLI: `php bin/freesaas.php … --format=json`. First bring-up: `bootstrap` or `POST /agent/bootstrap`. HTTP twin: `/agent/*` (see remote-api). Diagnose: `doctor`. Smoke: `php bin/smoke.php`.
