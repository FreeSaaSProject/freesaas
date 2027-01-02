# Listing FreeSaaS in MCP catalogs

FreeSaaS exposes **per-instance** MCP (not a global SaaS URL):

- **Transport:** MCP Streamable HTTP  
- **URL template:** `https://<customer-host>/llm/mcp`  
- **Auth:** OAuth 2.1 (staff consent); `tools/list` public; `tools/call` Bearer  
- **Discovery:** `/.well-known/oauth-authorization-server`, `oauth-protected-resource`  
- **Requires modules:** `llm`, `assistant`

Separate **public client** MCP (`client_mcp`, no auth): one server per storefront domain `https://<domain>/mcp`, discoverable via that domain's `/.well-known/ai-catalog.json` → `/mcp/server-card` — [client_mcp](../../client_mcp/docs/agent.md). List each business domain separately, not as the FreeSaaS ops server.

## Checklist before submitting a listing

1. Documented self-host path ([QUICKSTART.md](../../../docs/agents/QUICKSTART.md), Docker Compose). The public stands [demoen.freesaas.ru](https://demoen.freesaas.ru) / [demoru.freesaas.ru](https://demoru.freesaas.ru) are a read-only UI tour with `llm` / `assistant` / MCP switched off ([demo](../../demo/docs/agent.md)) — link them as «see the product», not as the MCP endpoint.
2. README tagline + [connect-mcp.md](connect-mcp.md) linked from the listing.
3. Example first tools: `core__modules__list`, `core__doctor`, `core__health__detail`.
4. Clear note: **lifecycle** (enable/migrate) uses `agent_token` / CLI — [agent-surfaces.md](../../../docs/agents/agent-surfaces.md).
5. License: AGPL-3.0-or-later (+ commercial option).

## Suggested listing blurb

> FreeSaaS — open-source business OS operated by AI agents. Connect MCP to your self-hosted instance for CRM/finance/booking tools; install and repair via CLI or `/agent/*`.

A public MCP endpoint needs a closed AI stand (`http_lock=auth`, see [demo](../../demo/docs/agent.md)); none is published yet. Add concrete catalog URLs here once listings exist.
