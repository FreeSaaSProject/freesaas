# FreeSaaS for Hermes

This package connects a Hermes agent to the staff MCP of the operator's own FreeSaaS instance.

It does not ship a Hermes runtime. FreeSaaS digital employees already use the workers plugin `agent_host`.

## Setup

1. Enable modules `llm` and `assistant` on the instance.
2. Add the staff MCP server and sign in:

```bash
hermes mcp add freesaas --url https://HOST/llm/mcp --auth oauth
```

3. Call `core__doctor`.

`HOST` is the admin host. Tool calls go to that instance and run with the signed-in staff user's permissions. `tools/list` can be public; `tools/call` needs the OAuth token.

Do not point this package at a public demo. Demo stands keep staff MCP off.

## Disclosure

- Network calls go only to the FreeSaaS host the operator configures.
- The package stores no credentials. Hermes keeps the OAuth token.
- No shell commands and no background process are started by the package itself.
