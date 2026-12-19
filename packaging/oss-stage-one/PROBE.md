# OSS stage one — compatibility probe

Date: 2026-12-19. Nothing in this note was published.

Authorized checks used a disposable stand. They did not use the likespa database, likespa passwords, or the live likespa tree.

## Stand

Docker Desktop 4.47 did not start. The backend crashed while repairing vmnetd privileged port mapping (`applescript error`). The daemon socket never appeared.

Fallback stand:

- copy of the tree at `/tmp/freesaas-oss-probe`, without the live `cfg/config.ini`
- separate MySQL database
- PHP on `127.0.0.1:18080`
- local TLS proxy on `https://127.0.0.1:18443`
- modules `llm` and `assistant` enabled
- local test staff login created by bootstrap

`core__doctor` on this stand returned `ok: true` and `status: degraded` with warning `health_degraded`. That is the disposable install, not a client failure.

## Staff MCP on the disposable stand

| Check | Result |
| --- | --- |
| `initialize` asking `2025-11-25` | HTTP 200, server answered `2025-03-26` |
| `GET` with `Accept: text/event-stream` | 405 |
| `tools/list` without Bearer | 200, 38 tools, includes `core__doctor` |
| `tools/call` `core__doctor` without Bearer | 401, `WWW-Authenticate` points at protected-resource metadata |
| `/.well-known/oauth-authorization-server` | issuer, authorize, token, registration, PKCE `S256`, CIMD |
| protected-resource metadata | resource `https://127.0.0.1:18443/llm/mcp` |
| dynamic client registration | 201 |
| staff login, consent `allow`, token | Bearer token issued; callback included `iss` |
| `tools/call` `core__doctor` with Bearer | 200, doctor JSON |

## Gemini CLI 0.74.1

- Local extension installed from `/Users/ilyakleshnin/Sites/gemini-cli-extension-freesaas`.
- `gemini mcp list` substituted `FREESAAS_HOST` from the extension `.env` and reported `https://127.0.0.1:18443/llm/mcp` Connected.
- Connected here means public `initialize` / `tools/list`. It is not an authenticated tool call.
- A Gemini session stopped at Google model sign-in. No Gemini API key was available, and this probe did not start a Google login.
- `/mcp auth freesaas` and `core__doctor` through Gemini CLI were not reached.

Gallery install is not a proven working scenario.

## Qwen Code 0.30.6

- `qwen extensions install` accepted the same directory and wrote `qwen-extension.json`.
- Without `FREESAAS_HOST` in the process environment, Qwen left the URL as `https://${FREESAAS_HOST}/llm/mcp` and failed DNS. The extension `.env` was not substituted.
- With `FREESAAS_HOST` in the process environment, the extension server connected and `tools/list` worked.
- A tool call on that extension server returned 401 and did not start OAuth. Qwen treated the 401 as a connection failure and skipped replay.
- Manual path that did work: `qwen mcp add --transport http --oauth-enabled …`, interactive `/mcp` → Authenticate, staff login, consent, callback `http://localhost:7777/oauth/callback`. The server then showed 38 tools.
- After that token was stored, headless Qwen called `mcp__freesaas-oauth__core__doctor` and received the doctor JSON.

Qwen can complete staff OAuth and `core__doctor` after a manual OAuth-enabled MCP add and an interactive Authenticate step. The Gemini extension install alone did not do that.

## What this stage does not claim

- Gemini gallery, as an end-to-end OAuth client, is unverified.
- Qwen gallery-style install is unverified until host substitution and OAuth work from the extension settings.
- Open WebUI, n8n, and Dify were not installed and were not tested.
