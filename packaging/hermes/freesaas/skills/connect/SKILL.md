---
name: connect
description: Connect Hermes to the staff MCP of one self-hosted FreeSaaS instance.
---

# Connect FreeSaaS staff MCP

Use this skill when the user wants Hermes to operate **their own** FreeSaaS instance.

Staff MCP URL:

```text
https://HOST/llm/mcp
```

`HOST` is the admin host, without a path. Modules `llm` and `assistant` must be enabled.

This is not the storefront server `/mcp`. Do not use the platform agent token, and do not call `/agent/*`.

## Connect

Portable `mcp.json` cannot declare OAuth, and a catalog package cannot bake one operator host. Use the native Hermes MCP path:

```bash
hermes mcp add freesaas --url "https://HOST/llm/mcp" --auth oauth
hermes mcp login freesaas
```

If `FREESAAS_HOST` is already in the environment or `~/.hermes/.env`, the URL may be `https://${FREESAAS_HOST}/llm/mcp`. Hermes fails closed when that variable is unset.

Finish staff login and consent in the browser. Then call `core__doctor`.

Digital employees already reach Hermes through the workers plugin `agent_host`. Do not start a second Hermes runtime from this skill.

## Stop

- The host is a public demo with MCP disabled.
- The user asks to connect a storefront `/mcp` URL for staff administration.
- OAuth never starts, or the callback is rejected.
