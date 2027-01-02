# Integrations metadata

This directory is the source for a future FreeSaaS Integrations page. It is not published on the site yet.

- [`clients.json`](clients.json) — machine-readable client list, support level, callbacks, and check date.
- Human matrix: [`modules/llm/docs/ai-clients.md`](../../modules/llm/docs/ai-clients.md).

## Connect any listed client

1. Enable modules `llm` and `assistant` on the operator's own instance.
2. Use only `https://HOST/llm/mcp`. Do not use storefront `/mcp` for staff tools.
3. Sign in with a staff account. `tools/list` can be public; `tools/call` needs the OAuth token.
4. First tools: `core__modules__list`, `core__doctor`.
5. Module enable, migrate, and repair stay on CLI or `/agent/*` with `app.agent_token`.

Public demo stands keep staff MCP off. Do not point a client at a demo host.

## Levels on the future page

Show **live**, **protocol**, and **experimental** as separate states. A protocol row means FreeSaaS accepts the client's OAuth shape. It does not mean that client has completed a tool call.
