# Digital employees (`ai_employees`)

Alpha. FreeSaaS stores the **state** of a digital employee: identity (persona), job instructions, memory,
skills, knowledge base, goals, task leases, approvals and the work journal. An **external runtime**
(for example Hermes Agent on a Mac or a server) executes the duties and reaches the employee's state only
through MCP or `/llm/api/tools/call`, with a runtime token of its own. FreeSaaS never runs an LLM loop itself.

## Enable

1. Enable `llm` and `assistant` first (hard requirements).
2. Activate `ai_employees` in `/modules` (alpha: acknowledge the risk panel, or `module activate ai_employees --accept-risk`).
3. Run migrations (`php bin/freesaas.php migrate run --module=ai_employees`).

The module adds one lease sweep cron job (`ai_employees.sweep`, every 5 minutes).

## Create an employee

1. The employee needs a **staff user account**. Superadmin roles are refused (`superadmin_role_forbidden`).
2. `/ai-employees/new`: choose the user, persona, instructions, the disclosure switch.
3. Grant the user the permission **`ai_employees.self`** (plus the business permissions the job needs, for example `crm.view`, `clients.view`, and for mail `mail.view` + `mail.draft` + `mail.inbox` — never `mail.manage`). Do not give `SUPERADMIN_ACCESS`.
4. On the card, `Access and runtimes` → issue a token. It is shown **once**.
5. Optional: apply the starter preset `freesaas_sales_manager` (card, overview). It fills only **empty**
   sections (persona, instructions, goals by title, corporate KB by title with a binding to this employee,
   skills by slug). It does not grant permissions or flags; the role stays a manager decision.

### Manager staff MCP (external agents helping you)

A director OAuth session on `/llm/mcp` sees manager ops (`ai_employees.list` / `.create` / `.get` /
`.card.action` / `.inbox.decide` / `.connection_pack`, plus `ai_employees_bot.status` /
`.settings.save`). All of these are `assistant: true` — no silent opt-out. Use `card.action` with
`action=token_issue|persona|instructions|status|approval_decide|chat_send|…` (enum in `module.json`).
Grant tools: `core.users.update` with `permissions[mail.draft]=1` etc. Mail SMTP/IMAP setup: see
[`mail.md`](mail.md) (`mail.settings.*`, `mail.accounts.*`, `mail.imap.poll`).

## Connection pack

`GET /ai-employees/{id}/connection-pack` (manager, JSON download; the card's Access tab has the link) returns:
MCP and tool-call endpoints, an `mcp_servers` block with the token placeholder `<FSAE_TOKEN>`, a bootstrap
note and a recovery prompt. The pack never contains tokens. Paste the token issued in the card into the
runtime config. Adapt the neutral `mcp_servers` block to the runtime's own file format.

## Connect a runtime

- MCP endpoint: `/llm/mcp` with `Authorization: Bearer fsae_…`. Tools are named `ai_employees__<op>` (for example `ai_employees__context__get`).
- Plain tools endpoint: `POST /llm/api/tools/call` with the same bearer token.
- Start every session with `ai_employees.context.get` (MCP tool `ai_employees__context__get`). Pass
  `known_versions` (`persona`, `instructions`, `memory`, `skills`, `kb`, `goals`) to receive only what changed.

The token resolves to the employee's staff user. Its scopes come from the token (`ops.read`, `ops.write`).
Every request re-checks: token not revoked/expired, employee not `paused`/`disabled`/`archived`, user enabled.

## Push to a runtime (no polling)

A runtime that polls `tasks.claim` all day hammers hosts that ban constant requests from one address. Instead
FreeSaaS **pushes**: when a task appears it is leased and sent through the workers gateway (`/edge-hosts`,
service `agent`, plugin `agent_host` — [workers.md](workers.md) § 12b) to the machine where Hermes runs; the plugin
starts it locally. Hermes works as long as it needs and answers **by itself** with `tasks.complete(task_id,
lease_id, result_md)` (manager chat replies reach the manager's messenger through `ai_employees.chat.reply`).
Without an enabled `agent` host nothing changes: tasks wait in the queue for `tasks.claim`.

What wakes an employee (a task with `SOURCE`):

| Source | Trigger |
|--------|---------|
| `manager_chat` | the manager writes in the Max bot / UI chat |
| `manager_bot` | the manager assigns with `Прими задачу …` / `Take task …` in the dedicated bot |
| `event` | `EventBus::emit('ai_employees.wake', …)` or `AiEmpWake::event(...)`; mail replies, a failing lead and similar. The body is wrapped as untrusted data in the prompt |
| decision | a decided approval (`ai_employees.approval.decided`) and a manager answer to `tasks.ask` re-queue / wake the task |

A successful push to the edge host emits `ai_employees.task.pushed` (employee_id, task_id, host) for debug trails and monitors.

Delivery rules (`AiEmpWake`): per-employee lock, concurrency = the host's `max_inflight` for the service,
highest priority first. A failed push returns the task to the queue **without counting an attempt** and puts the
host into the shared backoff ladder (5 → 10 → 30 → 60 min). The only cron, `ai_employees.wake_dispatch` (5 min), acts
solely when undelivered tasks exist and a host is not backing off — an idle system sends nothing. A task delivered
5 times without a result is left in the queue for the manager. The lease is 60 min; the runtime extends it with
`tasks.renew`. The prompt (`AiEmpWake::buildPrompt`) tells the runtime to call `ai_employees__context__get`, use
`tasks.checkpoint` / `tasks.ask` and finish with `tasks.complete`.

## Operations (summary)

| Area | Ops |
|---|---|
| Brief | `context.get`, `heartbeat` |
| Identity | `persona.get`, `persona.update` (only if the manager allowed self-edit), `instructions.get` |
| Memory | `memory.search`, `memory.top`, `memory.changes`, `memory.by_entity`, `memory.get`, `memory.create`, `memory.update`, `memory.archive`, `memory.merge` |
| Skills | `skills.search`, `skills.get`, `skills.export`, `skills.create`, `skills.update`, `skills.import` |
| Knowledge | Managed **Knowledge Pack** (`context.get` → `versions.knowledge_pack` + download `knowledge.pack` zip: `SKILL.md` + `references/`; adapter sync into runtime skills). Fallback MCP `knowledge.search` (sites/catalog/KB; scored snippets). Manager probe `knowledge.search_as`. `kb.search` / `kb.get` / `kb.save` (personal only) |
| QA sandbox | Manager `qa.create` / `qa.send` / `qa.get` / `qa.list` / `qa.finish` / `qa.fire_deferred` — synthetic client dialog. Server dry-runs booking, mail, CRM writes, bot send, memory; verify-email codes go to manager secrets only. Replies store `LATENCY_MS` + `TOOL_LOG_JSON` (`runtime` + `isolation.blocked` / `isolation.dry_runs` / `isolation.deferred`). **Comparative LLM:** `qa.series.create|get|finish` (shared snapshot + USD budget, default/max `$2` via `cfg/modules/ai_employees.ini`), `qa.create` accepts per-session `provider`/`model`/`reasoning_effort`/`temperature`/`max_*`/`budget_usd`/`allow_fallback`/`openrouter_provider`/`api_base` (session META only — does **not** change employee defaults). `qa.get.telemetry` joins usage (requested vs actual model, tokens, `cost_usd`, outcomes incl. failed/429; `model_mismatch` when actual ≠ requested). Edge: ephemeral `HERMES_HOME` **rewrites** `config.yaml` `model.default`/`provider` + `agent.max_turns` + `tool_loop_guardrails` (upsert, no duplicate keys) from session inference, plus CLI `--model`/`--provider`/`--reasoning` (Hermes has no `--max-turns` flag); `allow_fallback=false` clears Hermes fallbacks and fail-fasts usage as `error_class=model_mismatch` (does not invent actual from requested). `max_tool_iterations` → `agent.max_turns` + guardrail hard-stops (API/tool loop cap). |
| Models (manager) | `models.list` (OpenRouter catalog via ini `openrouter_api_key`, no secrets), `models.get` / `models.set` — FreeSaaS `INFERENCE_JSON` defaults; wakes pass CLI overrides; Hermes `config.yaml` not rewritten |
| Journal / goals / approvals | `journal.list`, `journal.add`, `goals.list`, `goals.progress`, `approvals.list`, `approvals.request` |
| Tasks (runtime / self) | `tasks.list`, `tasks.claim`, `tasks.renew`, `tasks.checkpoint`, `tasks.complete` (optional `usage`), `tasks.usage_report`, `tasks.release`, `tasks.ask` |
| Tasks (manager) | `ai_employees.tasks.list_manager` (`GET /ai-employees/tasks?employee_id=&status=done\|open\|…`), `ai_employees.tasks.get` (`GET /ai-employees/tasks/{id}`) — assignment `body_md`, full `result_md`, lease fields, status including finished |
| Resources (manager) | `ai_employees.resources.summary` (`GET /ai-employees/{id}/resources`) — 24h/7d token totals, attempts (incl. failed/429), `api_calls_error` when known; card tab **Resources** |

### Runtime token usage (`base_ai_emp_task_usage`)

Edge `agent_host` (CLI transport) always runs Hermes with `--usage-file` and **POSTs** `tasks.usage_report` after every process exit (success, 429/quota, timeout, cancel) — not only when the agent calls `tasks.complete`. Multiple rows per task (one per attempt/session); idempotent on `(employee, task, idempotency_key)` (`session_id:provider:model` or edge-generated key). Optional `usage` on `tasks.complete` uses the same ingest (no-op if already reported). When the edge CLI watcher posts usage with `process_finished` / `exit_code` and the lease is still `running` — including `outcome=completed` without MCP `tasks.complete` (GPT-OSS often prints the answer and exits 0) and `process_exit` after `max_tool_iterations` — FreeSaaS **abandons** the lease: marks the task done, writes a QA employee turn with a `[RUNTIME EXIT…]` banner + stdout tail, and frees the inflight slot. Mid-flight MCP `usage_report` without `process_finished` does not abandon.

**Late completion.** If the watcher abandoned a task while the agent was still alive (Hermes runs the loop in a separate gateway process, so killing the `--oneshot` client does not stop it), the agent's later `tasks.complete` no longer fails with `lease_lost`: for non-QA, non-`manager_chat` tasks whose `RESULT_MD` is still a `[RUNTIME EXIT…]` placeholder (within 6 h, `AiEmpTasks::LATE_COMPLETE_WINDOW`), the real `result_md` replaces the placeholder and a `report` journal entry is added. A genuine result is never overwritten.

**Stall watchdog.** The `--oneshot` process is only a thin client of the Hermes gateway (≈0 % CPU, usage-file written at exit), so the watcher treats activity in the employee `HERMES_HOME` (`logs/agent.log`, `state.db`, `state.db-wal` mtime) as progress; `push.cli_stall_sec` (default 300) counts silence since the last such signal, `cli_timeout_sec` stays the hard cap.

**Usage buckets.** Hermes `--usage-file` reports `input_tokens` as the whole prompt (`total_tokens = input + output`, `cache_read ⊂ input`). `agent_host` stores `input_tokens` as the **uncached** remainder (equal to state.db), `cache_read_tokens` separately — never add them. A killed oneshot writes no usage-file; the edge then salvages the `session_model_usage` row touched since launch from the employee `state.db`.

**Parallel CLI / shared install:** ephemeral QA HOMEs symlink the employee `hermes-agent` (Anna often → Ivan). Hermes would otherwise run source-update / dep sync under `hermes-update.lock` on that shared checkout for every new temp HOME (`venv_is_current=false`) → concurrent QA dies with `update_paused` before any LLM call. `agent_host` queues oneshots **per resolved install root** (`max_parallel_per_install`, default `1`), sets `HERMES_DISABLE_LAZY_INSTALLS=1` on ephemeral launches, reclaims dead update locks, and retries `infra_update_paused` a few times. Different checkouts can still run in parallel. Soft global queue cap: `max_parallel` (default 8). FreeSaaS `ai_employees` edge `max_inflight=8`; QA push `busy` does **not** burn `MAX_ATTEMPTS`.

Fields: `outcome` (`completed`|`error`|`timeout`|`cancelled`|`quota_exhausted`|`process_exit`|`unknown`), `api_calls`, optional `api_calls_error`, `input_tokens` / `output_tokens` / `cache_read_tokens` / `cache_write_tokens` / `reasoning_tokens`, optional `cost_usd` / `cost_status` / `cost_source` (from Hermes `estimated_cost_usd`), `requested_provider` / `requested_model`. **Note:** Hermes treats `input` and `cache_read` as separate prompt buckets (not additive full-price tokens). QA series budget settles on each usage insert (including failed/429): known `cost_usd` (incl. `0`) is spent and the attempt reserve is released; missing cost refunds the reserve (`spent += 0`) — never charges the full reserve on crash/no-inference.

**OpenRouter setup (comparative QA):** put `OPENROUTER_API_KEY` in each employee `HERMES_HOME/.env` for inference; put the same key in `cfg/modules/ai_employees.ini` → `openrouter_api_key` for `models.list` catalog only (never returned via MCP). Ceiling: `qa_series_budget_max_usd=2`.

### QA isolation contract

A QA push mints a **short-lived scoped runtime token** (`fsae_*` with `QA_SESSION_ID` / `QA_TASK_ID`) and injects it into the ephemeral Hermes `.env`. MCP calls on that token bind `AiEmpQaContext` to that session/task only. Production long-lived tokens are **not** blocked by a sibling QA lease (prod + QA can run together). There is **no** “latest open session for employee” fallback — unbound writes never attribute into another session’s `isolation`.

While the request is QA-bound (`AiEmpQaContext` / scoped token), writes that would leave the contour are **simulated**:

| Kind | Behaviour | Agent sees | Manager sees |
|------|-----------|------------|--------------|
| `booking` | No order / slot | `{ok, dry_run, qa, dt_start, …}` | `isolation.dry_runs[]` + `tool_calls[]` |
| `mail_send` / `email_verify_*` | No SMTP; no trust_tier change | dry-run without code | `secrets.email_verify_code` + dry_runs |
| `crm_*` / `crm_communications_log` | No `base_crm_*` rows | `{ok, dry_run, qa, id:0, …}` | dry_runs; `next_action_at` → `isolation.deferred[]` (idempotent) |
| `task_defer` | `tasks.release(defer_until)` cancels lease, does not wake later | dry-run | deferred intent |
| `bot_send` / `memory_write` | No queue / no memory row | blocked / exception | blocked + dry_runs |

Server `isolation.tool_calls` is authoritative (call id, task/attempt, safe request, result, dry-run). Model `tool_log` on `tasks.complete` is optional and explanatory. `TOOL_LOG_JSON.isolation` never includes `secrets`. `POST …/qa/{session}` `action=fire_deferred` turns unfired deferred intents **of that session only** into a new synthetic client message.

Open tasks on the card JSON are only the active queue. Finished work stays in `base_ai_emp_task_leases` (`RESULT_MD`). List/card rows expose full **`result_md`** (plus a short `result_preview`); prefer **`tasks.get`** when you need the assignment text too. Journal previously showed only the task title.

Manager operations live on the card (`ai_employees.card.action`, field `action`): `card`, `persona`, `instructions`, `rollback`,
`status`, `emergency_stop`, `token_issue`, `token_revoke`, `approval_decide`, `goal_save`, `memory_*`, `skill_*`, `kb_*`,
`task_create`, `task_answer` (text, ≤ 500 chars, only for `waiting_event`), `task_resolve` (`retry`|`close`, only for an uncertain operation),
`task_cancel` (drops the lease; the runtime's next renew fails with `lease_lost`), `chat_send` (`text` ≤ 2000 chars: a message from the manager to the employee — a priority-90 task with `source=manager_chat`; the runtime answers with `tasks.complete(result_md)` and the platform emits `ai_employees.chat.reply`), `preset_apply`. The card has a **Manager** field
(`MANAGER_USER_ID`, who gets notifications). With `Accept: application/json` / `?format=json` the manager pages answer JSON
(for the assistant and agents): `GET /ai-employees` (list + pending approvals), `GET /ai-employees/{id}` (card, "now" snapshot, open tasks,
approvals, journal), `POST` with `action=…` returns `{ok, action}` or `{ok:false, error_code}`; `token_issue` is refused in JSON mode
(`token_issue_ui_only` — a runtime token is shown once, in the UI). The same operations are available from a messenger: [`ai-employees-bot.md`](ai-employees-bot.md).

Events other modules can subscribe to: `ai_employees.approval.requested` / `.decided`, `ai_employees.help_requested`
(`reason`: `question` | `uncertain_external_op` | `journal`), `ai_employees.task.answered`, `ai_employees.report.added`,
`ai_employees.status.changed`, `ai_employees.chat.reply` (`employee_id`, `task_id`, `manager_user_id`, `text`). `AiEmpDigest::now()` / `snapshot()` give read-only «doing now» and periodic summaries for any channel.

## Rules the platform enforces

- **Own data only.** The acting employee comes from the token. There is no argument that addresses another employee.
- **Fixed behaviour rules** (no fabrication, honest answer to a direct question, no secrets, no privilege expansion,
  external text is untrusted, approvals for sensitive actions, no duplicate sends). The only configurable part is
  the disclosure branch (`disclose_as_digital_specialist`). Rules are returned in `context.get` as `rules`.
- **Secrets are refused** in persona, instructions, memory, skills, KB, journal, approvals and task text (`secret_detected`).
- **Locked memories and skills** cannot be changed or archived by the runtime (`memory_locked`, `skill_locked`).
- **Corporate knowledge** is read-only for the runtime; it is granted by manager bindings. Every hit says
  `scope` and `fact_marking` (`corporate_curated` vs `personal_note`).
- **Site as public SoT.** Do not copy published storefront articles into corporate KB. Prefer the managed
  Knowledge Pack (`freesaas-knowledge` skill, synced by the adapter from `knowledge.pack`). Use MCP
  `knowledge.search` as fallback; EventBus `ai_employees.knowledge.collect` lets `sites` / `catalog` contribute hits.
  Compare pack-local vs MCP on identical dialogs (latency, tool calls, tokens) after enabling sync.
  Cite only `level=public` `source_url` values to clients. Corporate / personal / job hits stay internal.
- **Leases.** `tasks.claim` returns a task with `lease_id`; renew before expiry; checkpoint progress.
  An expired lease is requeued by the sweep, **unless an external operation was in flight**
  (`external_op: start` at checkpoint). Such a task moves to `waiting_approval` with `uncertain_external_op`
  and is never retried blindly. The manager resolves it (`retry` or `close`).
- **Idempotent approvals.** `approvals.request` requires `idempotency_key`; a repeat returns the same request.
- **Emergency stop.** Card → `Emergency stop`: pauses the employee and revokes all tokens. Effective on the next call.

## Export and portability

`GET /ai-employees/{id}/export` (manager) returns a JSON bundle (`freesaas.ai_employee.v1`) with persona,
instructions, memories, own skills (SKILL.md text), personal KB and goals. It never includes tokens, secrets,
approval payloads or other employees' data. `AiEmpPortability::importInto()` loads a bundle into an existing card.

CLI (operator path; the module must be enabled, writes need `--as=<login>` of the staff user who acts):

```
php bin/freesaas.php ai-employees export --employee=<id|uid> [--out=bundle.json]
php bin/freesaas.php ai-employees import --employee=<id|uid> --file=bundle.json --as=<login>
php bin/freesaas.php ai-employees pack --employee=<id|uid> [--out=pack.json]
php bin/freesaas.php ai-employees preset-list
php bin/freesaas.php ai-employees preset-apply --employee=<id|uid> --preset=freesaas_sales_manager --as=<login>
```

Presets live in `modules/ai_employees/presets/*.json`. Their content is product data (currently Russian).

## Mail (with module `mail`)

When `mail` is enabled, employees with `mail.draft` / `mail.inbox` can create many outbound drafts
(without sending), submit one for outreach approval, and read IMAP inbox messages. Approve enqueues
SMTP; new IMAP mail emits `mail.message.received` and wakes the linked employee (untrusted EVENT body).
When `messages` is enabled and the mailbox owner has published the mailbox and turned triggers on,
a live inbound line emits `messages.message.received` and wakes the bound employee the same way.
The employee opens the chat with `owner_id`, reads the history, and drafts a reply. Send stays behind the owner's agent-sending switch.
Read ops and bot pushes expose absolute `open_url` / Max URL buttons via `EntityLinks`. See
[`modules/mail/docs/agent.md`](mail.md). Attachment binary store and per-employee SMTP are still out of scope.

## Not in this release (planned)

FreeSaaS does not run an agent loop and does not call an LLM for an employee. Runtimes limit their own
model calls; FreeSaaS stores per-attempt usage when the edge reports it. The following are still open:

- Full MIME attachment storage on disk/S3, remote GitHub doc indexing,
  CRM qualification tools beyond the existing communications operations.
  (`knowledge.search` covers published site/catalog + in-system KB; live web fetch is still out.)
- Process supervision per employee in `agent_host` (push delivery exists; restarting a dead Hermes does not).
- Additional callers of `ai_employees.wake` (lead monitors, etc.) beyond mail inbound.
- Manager chat inside the FreeSaaS web UI (the messenger bot is the module `ai_employees_bot`).
- The end-to-end `verify-portability` acceptance run (needs a disposable database).
- The `backups.sources` hook (tables are already listed in `module.json`, so CDC/backups cover them).
