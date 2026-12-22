# FreeSaaS for Hermes

This package connects a Hermes agent to the staff MCP of the operator's own FreeSaaS instance.

It does not ship a Hermes runtime. FreeSaaS digital employees already use the workers plugin `agent_host`.

## Setup

1. Enable modules `llm` and `assistant` on the instance.
2. Add the staff MCP server and sign in:

```bash
hermes mcp add freesaas --url https://HOST/llm/mcp --auth oauth
hermes mcp login freesaas
```

3. Call `core__doctor`.

`HOST` is the admin host. Tool calls go to that instance and run with the signed-in staff user's permissions. `tools/list` can be public; `tools/call` needs the OAuth token.

Do not point this package at a public demo. Demo stands keep staff MCP off.

Portable `mcp.json` cannot declare OAuth and cannot take a per-instance host. This package is therefore a skill plus `plugin.json`. The skill tells the operator to use the native Hermes MCP path above.

## Disclosure

- The plugin itself makes no network calls. After the operator adds the MCP server, Hermes talks only to the FreeSaaS host the operator configures.
- The package stores no credentials. Hermes keeps the OAuth token.
- The package starts no shell commands and no background process. The skill asks the operator to run the Hermes MCP commands.
- There is no telemetry.
