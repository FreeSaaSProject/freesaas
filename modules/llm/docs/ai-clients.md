# AI client compatibility

Staff MCP is `https://HOST/llm/mcp` with OAuth. Storefront `/mcp` is a separate customer channel and is not listed here.

Support levels:

- **live** — a real client completed staff authorization and an MCP tool call on a FreeSaaS stand.
- **protocol** — FreeSaaS accepts the client's DCR, CIMD, or callback shape. The client itself has not finished a live tool call.
- **experimental** — connection is incomplete, blocked, or only reached a public `initialize` / `tools/list`.

Date of this record: 2026-12-19. Machine-readable copy: [`packaging/integrations/clients.json`](../../../packaging/integrations/clients.json).

| Client | Version checked | Connect | DCR | CIMD | Callback | Live auth | Live tool | Level | Checked |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Manual OAuth probe | FreeSaaS stand | HTTPS MCP | yes | n/a | `http://127.0.0.1:8765/callback` | yes | `core__doctor` | live | 2026-12-19 |
| Qwen Code | 0.30.6 | `qwen mcp add --oauth-enabled` | yes | no | `http://localhost:7777/oauth/callback` | yes | `core__doctor` | live | 2026-12-19 |
| ChatGPT | docs | connector URL | yes | `https://chatgpt.com/oauth/client.json` | `https://chatgpt.com/connector_platform_oauth_redirect` | no | no | protocol | 2026-12-19 |
| Codex | docs | native MCP | yes | `https://chatgpt.com/oauth/codex/client.json` | loopback `/callback` | no | no | protocol | 2026-12-19 |
| Claude.ai | docs | connector | yes | `https://claude.ai/oauth/mcp-oauth-client-metadata` | `https://claude.ai/api/mcp/auth_callback` | no | no | protocol | 2026-12-19 |
| Claude Code | docs | native MCP | yes | `https://claude.ai/oauth/claude-code-oauth-client-metadata` | loopback `/callback` | no | no | protocol | 2026-12-19 |
| Cursor | CIMD document fetched | MCP OAuth | yes | `https://cursor.com/oauth/mcp-client.json` | web, loopback `8787`, `cursor://anysphere.cursor-mcp/oauth/callback` | DCR and CIMD reach login | no | protocol | 2026-12-19 |
| Antigravity | CIMD document fetched | plugin / MCP | yes | `https://antigravity.google/oauth/client-metadata.json` | local and Remote Agents callbacks | DCR and CIMD reach login | no | protocol | 2026-12-19 |
| VS Code | CIMD document fetched | MCP OAuth | yes | `https://vscode.dev/oauth/client-metadata.json` | loopback and `https://vscode.dev/redirect` | no | no | protocol | 2026-12-19 |
| Hermes Agent | 1.0.7 | native MCP + skill plugin | yes | Hermes CIMD | loopback `27890`–`27894` | yes | `core__doctor`, `core__modules__list` | live | 2026-12-19 |
| GitHub Copilot desktop | CIMD document fetched | MCP OAuth | yes | pinned GitHub document | `github-app://oauth/callback` and loopback | no | no | protocol | 2026-12-19 |
| GitHub Copilot CLI | CIMD document fetched | MCP OAuth | yes | pinned GitHub document | loopback | CIMD reaches login | no | protocol | 2026-12-19 |
| Zed | CIMD document fetched | MCP OAuth | yes | `https://zed.dev/oauth/client-metadata.json` | loopback | no | no | protocol | 2026-12-19 |
| goose | CIMD document fetched | MCP OAuth | yes | `https://goose-docs.ai/oauth/client-metadata.json` | loopback, including `[::1]` | no | no | protocol | 2026-12-19 |
| opencode | CIMD document fetched | MCP OAuth | yes | `https://opencode.ai/oauth/opencode/client.json` | loopback | no | no | protocol | 2026-12-19 |
| Kiro | CIMD document fetched | MCP OAuth | yes | `https://kiro.dev/oauth/client-metadata.json` | loopback | no | no | protocol | 2026-12-19 |
| pi | CIMD document fetched | MCP OAuth | yes | `https://pi.dev/oauth/client.json` | loopback | no | no | protocol | 2026-12-19 |
| Grok | docs | connector | yes | no FreeSaaS CIMD pin | `https://grok.com/connectors-oauth-exchange-code/` | no | no | protocol | 2026-12-19 |
| Yandex Alice | docs | pre-created client | form has no DCR | no | `https://alice.yandex.ru/plugins/oauth/callback` | no | no | protocol | 2026-12-19 |
| Gemini CLI | 0.74.1 | extension MCP | expected loopback | no | loopback `/oauth/callback` | no | public connect only | experimental | 2026-12-19 |
| Qwen Code extension | 0.30.6 | extension settings | no from extension install | no | unsubstituted until `~/.qwen/.env` | no | no | experimental | 2026-12-19 |

## Rules

- Unknown callback hosts and unknown CIMD URLs are rejected.
- `github.com` is not a general CIMD host. Only the two Copilot documents are pinned.
- CIMD fetch is HTTPS, no private targets, redirects re-checked. A pinned document must not finish on another URL.
- Regression check: `php bin/check-oauth-clients.php`.

## Not claimed

Public demo stands keep staff MCP off. A catalog listing is not a live client check. Antigravity sign-in from a Russia-associated account or network is outside the supported Google country list.
