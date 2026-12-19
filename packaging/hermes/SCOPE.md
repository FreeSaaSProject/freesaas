# Hermes catalog plugin — scope note

This is an estimate. No plugin repository and no pull request were created.

## Precedent

Aave Labs listed `aave-mcp` in the Hermes plugin catalog:

- catalog file: `plugin-catalog/aave-mcp.yaml` in `NousResearch/hermes-agent`
- package: Agent Plugins v1, `plugin.json` + `mcp.json`
- remote URL fixed at `https://mcp.aave.com`
- no sign-in
- license MIT
- tier `community`

A third-party product is not merged into Hermes core. Listing means a public plugin repository, then a reviewed pull request that adds one catalog YAML and pins a full 40-character commit SHA.

## Why FreeSaaS is not the Aave case

Staff MCP URL is different on every instance: `https://HOST/llm/mcp`.

Tool calls need staff OAuth. `initialize` and `tools/list` can be public; `tools/call` returns 401 without a bearer token.

Hermes already supports the working path without a catalog plugin:

```bash
hermes mcp add freesaas --url https://HOST/llm/mcp --auth oauth
```

Digital employees already run Hermes through the workers plugin `agent_host`. A catalog plugin must not start a second runtime, and must not copy `agent_host`.

## Portable plugin limit

Agent Plugins `mcp.json` requires an absolute remote `url`. Clients must not expand placeholders in that URL. The spec also has no portable OAuth fields; the client owns authentication.

A catalog package in the Aave shape can therefore carry only one baked-in URL. That URL cannot be each operator's FreeSaaS host. A plugin that points at one demo host would also fail today: the public demos keep MCP off, and a demo must not expose staff tools.

Hermes-specific extensions were not verified on an installed Hermes binary in this stage. Until a Hermes plugin can ask for the host and then run `--auth oauth`, a catalog listing does not give a working FreeSaaS scenario.

## Minimum work, if Hermes later allows host + OAuth

Only then is a catalog plugin worth building:

1. Public repository with `plugin.json`, `mcp.json`, and a short README.
2. User-supplied host, resolved before connect. No fixed demo URL.
3. Client-managed OAuth, same staff login as `hermes mcp add --auth oauth`.
4. No bundled Hermes process and no second `agent_host`.
5. README disclosure: tool calls go to the operator's own instance; the server stores staff actions under that instance's permissions.
6. Catalog PR with a pinned SHA, after owner approval.

Estimated size after that confirmation: one small config package, not a new integration service.

## Cheaper Hermes presence

A skill tap that tells the user to run `hermes mcp add ... --auth oauth` is enough if Hermes presence is needed before a catalog entry. That path already matches the client's MCP support.

Do not open the catalog pull request in this stage.
