# Official MCP Registry

Published 2026-12-19 as `io.github.FreeSaaSProject/freesaas` version `1.1.37`. Public record: https://registry.modelcontextprotocol.io/v0/servers/io.github.FreeSaaSProject%2Ffreesaas/versions/latest

`server.json` describes the **staff** MCP of a self-hosted FreeSaaS instance:

- URL template: `https://{host}/llm/mcp`
- Transport: Streamable HTTP
- Auth: OAuth 2.1 (PKCE S256, dynamic client registration, client ID metadata documents)
- Modules required on the instance: `llm` and `assistant`

Do not list the storefront client server `/mcp` here.

## Owner authorization

The current `gh` login token starts with `gho_` and the registry rejects it. The registry accepts only a personal access token that starts with `ghp_` or `github_pat_`.

The person who logs in must be an Owner of `FreeSaaSProject`. Interactive `mcp-publisher login github` cannot grant the organization namespace, because that GitHub App token lacks `read:org`.

Create one of:

- classic PAT: https://github.com/settings/tokens — scope `read:org`
- fine-grained PAT: https://github.com/settings/personal-access-tokens — organization permission `Members: Read` for `FreeSaaSProject`

Then:

```bash
mcp-publisher login github --token "$MCP_GITHUB_TOKEN"
mcp-publisher publish packaging/mcp/server.json
```

Publish only if the login grants `io.github.FreeSaaSProject/*`.

Name: `io.github.FreeSaaSProject/freesaas`. Listing version follows `modules/core/module.json`.
