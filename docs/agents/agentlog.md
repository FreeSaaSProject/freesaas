# Agent call log (`agentlog`)

Journal of external AI agent / MCP / in-system assistant tool calls: who, when, which op, read or write, result, duration.

Maturity: **alpha**.

## Enable

```bash
php bin/freesaas.php module enable agentlog --accept-risk --format=json
# Grant agentlog.view to directors / auditors.
```

Soft dependencies: `llm` (MCP `/llm/mcp`) and `assistant` (tool dispatch). Without them the module loads but nothing is logged.

## How logging is hooked

`AssistantTools::invokeOpMeta()` (assistant) emits `EventBus::emit('agent.tool.executed', …)` after every in-process tool call. That single path covers assistant chat, assistant groups and MCP `tools/call`. `agentlog` subscribes and writes a row via `AgentlogRepository::log()`; listener failures never break the tool call.

Payload keys: `op_id`, `method`, `path`, `side_effect` (`read|write`), `ok`, `error`, `user_id`, `channel` (`assistant|assistant_group|mcp`), `client_id`, `scope`, `arg_keys` (names only — values are never stored), `duration_ms`.

`agent_label` is `assistant`, `assistant_group`, or `mcp:<oauth client name|id>`.

## Table

`base_agentlog` — `id`, `created_at`, `user_id`, `agent_label`, `op_id`, `method`, `path`, `side_effect`, `ok`, `error_code`, `meta_json`, `duration_ms`.

## Agent ops

- `agentlog.list` — `GET /agentlog?date_from&date_to&user_id&agent&side_effect=read|write` (`agentlog.view`) → `items[]`, `summary[]`, `total`.
