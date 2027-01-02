# Agent surfaces (auth contract)

FreeSaaS exposes **two** machine interfaces on purpose (not four). CLI and HTTP `/agent/*` are the same Surface A; session and OAuth/MCP are the same Surface B. Mixing A vs B causes 401/503 and wrong mental models.

## Surface A — Platform ops (`agent_token`)

| | |
|--|--|
| **Purpose** | Install, lifecycle, schema, health, self-update, **module repair** (ini secrets, webhook subscribe, LLM tokens) |
| **CLI** | `php bin/freesaas.php … --format=json` (same `AgentOps` as HTTP). Platform verbs in `bin/freesaas.php`; product commands via `Cli::register` from the enabled module. Any registered `/agent/…` module op: `agent catalog` / `agent GET\|POST /agent/…` |
| **HTTP** | `/agent/*` (catalog at `GET /agent`) |
| **Auth** | `X-FreeSaaS-Agent-Token` = `app.agent_token` in `cfg/config.ini` (always required for `/agent/*`) |
| **First install** | HTTP: pre-set `agent_token` **or** `var/setup.key` + `X-FreeSaaS-Setup-Key` — **no** anonymous bootstrap. CLI: `freesaas.php bootstrap` (no HTTP gate). See [install.md](install.md) |

Typical ops: `bootstrap`, `system status`, `module list/inspect/enable/install/disable/validate`, `migrate`, `db *`, `health`, `doctor`, `update *`, `agent catalog`, plus module-registered repair ops under `/agent/bots/*`, `/agent/gcal/*`, `/agent/llm/*`, `/agent/banks/*`, `/agent/bi/*` (BI legend / family validate-save / run — [`../../modules/bi/docs/agent.md`](../../modules/bi/docs/agent.md)) (`AgentOps::registerModuleOp` from enabled-module bootstrap). Named module CLI commands (`bots`, `sites`, `backups`, …) register with `Cli::register` in the same bootstrap.

Docs: [remote-api.md](remote-api.md), [install.md](install.md), [QUICKSTART.md](QUICKSTART.md), [bots](../../modules/bots/docs/agent.md), [gcal](../../modules/gcal/docs/agent.md), [llm](../../modules/llm/docs/agent.md).

**Threat model:** root-equivalent for the instance. Do not put this token in browser JS or OAuth clients. Rotate via Settings → Agent token. Responses mask secrets (`has_*` / masked); subscribe reads tokens server-side from ini.

## Surface B — Product ops (session / OAuth / MCP)

| | |
|--|--|
| **Purpose** | Business data: clients, orders, booking, ledger, … |
| **Discovery** | `module.json` → `agent.ops[]` |
| **HTTP** | Same UI routes with `?format=json` or `Accept: application/json` |
| **In-app** | Assistant tools (`AssistantTools`) |
| **Remote agents** | MCP Streamable HTTP `POST /llm/mcp` + OAuth Bearer |
| **Auth** | Staff session **or** OAuth token; permissions via `Auth::can` |

Docs: [module-agent-api.md](module-agent-api.md), [assistant](../../modules/assistant/docs/agent.md), [llm](../../modules/llm/docs/agent.md), [connect-mcp.md](../../modules/llm/docs/connect-mcp.md).

**Threat model:** acts as a **staff user** (least privilege). Writes may require assistant confirm / `ops.write` scope. Superadmin screens stay capability-gated.

## Not a surface: public client MCP

`/mcp` on each storefront domain (`client_mcp`) is a **customer** channel, like the website cart: no staff identity, no `Auth::can`, only client tools (business info, services, slots, book, own bookings, cancel, plus tools other modules register). Off by default per domain; on the admin host `/mcp` is 404 so OAuth discovery there always points to the staff `/llm/mcp`. Docs: [client_mcp](../../modules/client_mcp/docs/agent.md).

## Overlap (read carefully)

| Capability | Surface A | Surface B |
|------------|-----------|-----------|
| List/inspect modules | `/agent/modules*` | `core.modules.list` / `get` (session/MCP) |
| Enable / install / migrate | **Yes** | **No** |
| Health / doctor | **Yes** | Partial (module health checks if exposed as ops) |
| bots/gcal/llm **ini secrets** + webhook subscribe | **Yes** (`/agent/bots|gcal|llm/…`) | UI twins (`/bots/settings`, …) — session SUPERADMIN |
| Storefront hosts list + **theme switch** | **Yes** (`/agent/sites/hosts`, `/agent/sites/hosts/theme`; CLI `sites hosts\|theme`) | `sites.hosts.list` / `.update` (session SUPERADMIN; all host fields) |
| CRM CRUD | No | **Yes** |

MCP `tools/list` catalogs product tools (Surface B). Platform enable/install/repair stays on Surface A until an explicit admin OAuth scope exists (not shipped).

## Decision tree

```
Need to bootstrap / enable module / run migrations / update code /
repair webhook secrets / fill LLM api_key / diagnose gcal app?
  → Surface A (CLI or agent_token)

Need to call booking/clients/orders as a staff role?
  → Surface B (session cookie, or OAuth → /llm/mcp)

Need to deploy/validate/run BI recipes remotely without a staff session?
  → Surface A `/agent/bi/*` (agent_token) — [bi.md](../../modules/bi/docs/agent.md)
  → UI/MCP twin still Surface B (`bi.manage`)
```

Do **not** send `X-FreeSaaS-Agent-Token` to `/llm/mcp`, and do **not** expect OAuth Bearer to authorize `/agent/modules/*/enable`.
