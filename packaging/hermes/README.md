# Hermes plugin package

Local catalog candidate. No public plugin repository and no Hermes catalog pull request have been created.

Digital employees already run Hermes through `workers/plugins/agent_host`. This package does not start Hermes and does not copy that bridge.

## Why the package is a skill, not a fixed MCP URL

Staff MCP is `https://HOST/llm/mcp` on each instance. Tool calls need staff OAuth.

Hermes portable `mcp.json` requires an absolute URL and has no OAuth fields. A baked demo URL is not a working FreeSaaS scenario.

The working path stays native:

```bash
hermes mcp add freesaas --url https://HOST/llm/mcp --auth oauth
```

The package skill tells the operator to do that. After `FREESAAS_HOST` is set, Hermes can also resolve `https://${FREESAAS_HOST}/llm/mcp` in native `config.yaml`.

## Catalog later

`hermes plugins validate` passed for the skill-only package. A disposable Hermes 1.0.7 stand then installed the package, loaded skill `freesaas:connect`, completed staff OAuth, and called `core__doctor` and `core__modules__list`. A listing still needs a public repository and a pull request that pins a full commit SHA in `NousResearch/hermes-agent`. Draft catalog entry: [`catalog/freesaas.yaml`](catalog/freesaas.yaml). Do not open that pull request until the owner approves the public repository. The package does not start Hermes and does not copy `workers/plugins/agent_host`.
