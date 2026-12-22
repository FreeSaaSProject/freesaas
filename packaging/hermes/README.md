# Hermes plugin package

Public repository: https://github.com/FreeSaaSProject/hermes-plugin-freesaas

Catalog pull request (merged): https://github.com/NousResearch/hermes-agent/pull/173274

Digital employees already run Hermes through `workers/plugins/agent_host`. This package does not start Hermes and does not copy that bridge.

## Why the package is a skill, not a fixed MCP URL

Staff MCP is `https://HOST/llm/mcp` on each instance. Tool calls need staff OAuth.

Hermes portable `mcp.json` requires an absolute URL and has no OAuth fields. A baked demo URL is not a working FreeSaaS scenario.

The working path stays native:

```bash
hermes mcp add freesaas --url https://HOST/llm/mcp --auth oauth
```

The package skill tells the operator to do that. After `FREESAAS_HOST` is set, Hermes can also resolve `https://${FREESAAS_HOST}/llm/mcp` in native `config.yaml`.

## Catalog pin

`hermes plugins validate` passed for the skill-only package. A disposable Hermes 1.0.7 stand then installed the package, loaded skill `freesaas:connect`, completed staff OAuth, and called `core__doctor` and `core__modules__list`. The catalog entry pins commit `5a1175fd76bfec9dbab9657d39fd1cdbbe46fa90`. The Hermes maintainers merged the listing on 2026-12-19 as `plugin-catalog/freesaas.yaml` (tier `community`). Copy of the entry: [`catalog/freesaas.yaml`](catalog/freesaas.yaml).
