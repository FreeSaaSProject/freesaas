# LLM engine and audio studies

Product modules: `llm` (shared client + token UI) and `audio_llm` (studies over transcripts).

## Enable

```bash
php bin/freesaas.php module enable llm --format=json
php bin/freesaas.php module enable audio_llm --format=json
# copies example → cfg/modules/llm.ini if missing; run migrations for audio_llm
```

Or Modules UI. Secrets live only in `cfg/modules/llm.ini` (gitignored). Do not commit live API keys.

## Tokens

1. Open `/llm/tokens` (SUPERADMIN + `llm.manage`).
2. Add a profile: API key, base URL (default DeepSeek chat completions), model.
3. Mark one profile as default.

Health check `llm.profile` warns when no enabled profile has a key.

### Platform agent (Surface A — `agent_token`)

Fill/diagnose without a staff session (keys masked in GET responses):

```bash
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/llm/status"
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/llm/tokens"
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"id":"main","api_key":"sk-…","label":"Main","set_default":true,"enabled":true}' \
  "https://example.com/agent/llm/tokens"
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" -d '{"profile":"main"}' \
  "https://example.com/agent/llm/ping"
```

## Spending and limits

Every `LlmClient` call (`chat`, `chatStream` and everything on top of them) is counted by `LlmUsage` in `base_llm_usage`: day, user (0 = background job), profile, model, calling module, tokens in / cached / out, cost, time. Do not count tokens or money in another module: read `usage` from the call result (`in`, `cached`, `out`, `ms`, `cost`, `calls`, `model`). If the server does not report usage, tokens are estimated at 3 characters each.

- Screen `/llm/usage` (SUPERADMIN + `llm.manage`), ops `llm.usage.get` / `llm.usage.save`, read-only with `agent_token`: `GET /agent/llm/usage`, settings in `[llm]`: `prices` (USD per 1M tokens by model, optional peak multiplier and UTC hours such as `1-5 01:00-04:00, 06:00-10:00`) and `limit_day`, `limit_month`, `limit_user_day`, `limit_user_month` (0 = no limit).
- A reached limit stops priced models before the request is built; the call returns `ok=false` with a readable `error`. The request that crosses the limit is completed. Personal limits do not apply to background jobs.
- Local models without a price are never stopped. An external model without a price is refused while any limit is set, and a limit cannot be saved until enabled external models are priced.
- The advisor warns at 80% of a limit (`llm.limit_near`). Check: `php bin/check-llm-usage.php`.

## Chat (agents / bots)

```bash
curl -sS -b jar.txt -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"messages":[{"role":"user","content":"ping"}],"json":false}' \
  'https://example.com/llm/chat'
```

Permission: `llm.use`. Optional body fields: `profile`, `model`, `temperature`, `max_tokens`, `json`.

For tool-calling (product CRM assistant), use module [`assistant`](../../assistant/docs/agent.md) (`LlmClient::chatWithTools` + `AssistantHarness`), not raw `/llm/chat`.

## OAuth + MCP (external GPT / agents)

**Start here for copy-paste connect:** [connect-mcp.md](connect-mcp.md) (+ [connect-chatgpt.md](connect-chatgpt.md), [connect-codex.md](connect-codex.md), …). Surfaces: [agent-surfaces.md](../../../docs/agents/agent-surfaces.md).

Which agents may connect is controlled by `[llm] oauth_agents_allowed` (`*` all | `none` | profile ids; UI block on `/llm/oauth`, op `llm.oauth.agents.save`); see [`security.md`](../../security/docs/agent.md).

Requires `assistant` enabled for tools. UI: **LLM → OAuth / MCP** (`/llm/oauth`, SUPERADMIN + `llm.manage`).

1. Create a client; copy **client_secret** once; add exact redirect URI(s).
2. Scopes: `ops.read` (default), optional `ops.write` (write tools under OAuth consent).
3. Endpoints (also shown in UI):
   - MCP Streamable HTTP: `/llm/mcp` (`initialize` / `tools/list` without auth; `tools/call` needs Bearer)
   - Module registry in MCP: `core.modules.list` / `core.modules.get` → tool names `core__modules__list` / `core__modules__get` (needs `core.modules`). Not the same as platform `/agent/modules*` (`agent_token`).
   - Authorize / token / revoke: `/oauth/authorize`, `/oauth/token`, `/oauth/revoke`
   - Discovery: `/.well-known/oauth-authorization-server`, `/.well-known/oauth-protected-resource`
   - OpenAPI (ChatGPT Actions fallback): `/llm/openapi.json`
   - REST: `GET /llm/api/tools`, `POST /llm/api/tools/call`

### ChatGPT Custom MCP

1. Connector URL = MCP endpoint only (`https://…/llm/mcp`). Leave Bearer empty; use **Authenticate** (not a pasted well-known URL).
2. AS metadata advertises CIMD (`client_id_metadata_document_supported`) and DCR (`/oauth/register`). ChatGPT/Codex use `client_id=https://chatgpt.com/oauth/…`; Claude.ai uses `https://claude.ai/oauth/mcp-oauth-client-metadata` (pinned fallback — CDN often blocks server-side fetch). The same CIMD/DCR path accepts Antigravity, Cursor, VS Code, Zed, goose, opencode, Kiro, pi, Hermes, GitHub Copilot, and Grok. DCR accepts loopback, those vendor hosts, `https://alice.yandex.ru/…`, `https://antigravity.google.com/oauth/callback`, and the exact native callbacks `cursor://anysphere.cursor-mcp/oauth/callback` and `github-app://oauth/callback`. No manual client in their UI.
3. Codex native uses loopback redirects (`http://127.0.0.1:PORT/callback`); any loopback port is accepted (RFC 8252). If the host cannot fetch chatgpt.com, built-in CIMD fallbacks apply.
4. Authorize responses include `iss` (RFC 9207) so ChatGPT web can use `https://chatgpt.com/connector_platform_oauth_redirect`.
5. Mixed auth: catalog is public; calls require Bearer. `tools/call` without token → `401` + `WWW-Authenticate`.
6. Tool annotations include `readOnlyHint` / `destructiveHint`. `initialize` returns short `instructions` (≤512 chars).
7. After code deploy: `php bin/freesaas.php migrate run --module=llm` (widens `CLIENT_ID` for CIMD URLs).

OAuth/MCP issuer is `app.base_url` (System settings `/settings`). Not `app.public_host` (storefront). Legacy `llm.public_base` in `cfg/modules/llm.ini` is still read as a fallback — migrate to `app.base_url` and remove the duplicate. `GET /agent/llm/status` returns `app_base_url`, `oauth_base`, `mcp_url` (and legacy `public_base` if set).

**Nginx + PHP-FPM:** pass the Authorization header into PHP or Bearer auth silently fails after a successful browser consent:

```nginx
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

Apache `.htaccess` already maps `HTTP:Authorization` → `HTTP_AUTHORIZATION`.

Staff flow: GPT opens authorize → FreeSaaS login → Allow → code → token → Bearer calls as that staff user (`Auth::runAs` + module permissions).

## Studies UI

Menu: Audio analytics → LLM studies (`/audio/llm-studies`).

- Tabs: regular / cyclic / spawned
- Create: employee+range, record IDs, or cyclic template (trigger product + amounts)
- Process queue on study page or `POST /audio/llm-studies/work` (session + CSRF; body `study_id`, `limit`, `action`, `format=json`)

Agent ops: see `modules/audio_llm/module.json` → `agent.ops`.

## Cyclic + staff reports

1. Create a cyclic template (enabled) with `TRIGGER_GOOD_ID` and ± amounts.
2. On staff report position profile, enable **Run cyclic LLM studies**.
3. Generate day report (`/staff-reports/generate` or calendar Re-®). After the report comment is published, `staff_reports.day.after_publish` runs `CyclicDayRunner`: spawn/process child study, write `PRICE_OFFER` contract comments under the day report.

Requires `audio_llm` + `comments` + configured LLM token.

## Verify

```bash
php bin/freesaas.php module validate llm
php bin/freesaas.php module validate audio_llm
php bin/freesaas.php locale validate
php bin/freesaas.php health --module=llm
php bin/smoke.php
```
