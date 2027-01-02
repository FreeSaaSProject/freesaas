# Assistant — in-system AI (tool harness)

Product module `assistant`: conversational agent that calls product `agent.ops` automatically. Channels: UI `/assistant`, floating single-letter FAB on admin pages, and staff Telegram/Max-messenger bot («Ask {name}»). Not platform `/agent/*`.

**Persona name:** configurable under **System settings** (`/settings`, field «Assistant name»). Not set: `assistant.default_name` of the current locale («Ассистент» / “Assistant” / “助手”). Never write a persona name into code or texts: use `AssistantConfig::displayName()` or `{name}`. Stored in `cfg/modules/assistant.ini` (`[assistant] name=`). The system prompt, chat UI, rail chat item, FAB letter, and bot cabinet button use this name.

**Floating FAB:** one letter (first of the persona name) bottom-right on admin pages (not on `/assistant/*`). Opens a drawer that shares `AssistantDialog` history with the full chat and bot. Each FAB message sends `mode=page` + `page_context` JSON; the harness shrinks tools to the current module + `core.help.*` and appends the screen JSON to the system prompt. When the catalog is truncated, virtual meta-tools `assistant.tools.modules` → `list` → `unlock` let the model browse the full permitted catalog and unlock other modules mid-turn (still `Auth::can` — not a permission bypass).

**Personal prefs** (`/assistant/prefs`, every signed-in staff user): hide FAB everywhere (`assistant.fab_off`) or per path (`assistant.fab_hidden_paths`) via `base_user_prefs`. From the drawer: **Hide on this page** → `POST /assistant/fab/hide`. Full `/assistant` stays reachable by URL. Superadmin with `llm.manage` sees the OAuth/MCP issuer (`app.base_url`) and a link to System settings `/settings` to edit it (not `app.public_host`).

## Enable

```bash
php bin/freesaas.php module enable llm --format=json
php bin/freesaas.php module enable assistant --format=json
# optional bot channel:
php bin/freesaas.php module enable bots --format=json
```

Requires a ready LLM profile (`/llm/tokens`, `llm.manage` + SUPERADMIN). Assistant chat (`/assistant`) is available to every signed-in staff user — no `assistant.use` permission. Tool calls still respect each op’s own permissions (`procedures.view`, `staff_reports.view`, …).

## Behaviour

- **Tool catalog** is built automatically from enabled modules’ `module.json` → `agent.ops` (filtered by `Auth::can` and route presence). No per-module `AssistantTools::register`.
- **Tools on demand (separate chats):** a model has no memory between requests, so whatever it may call has to be in every request. Instead of all descriptions the prompt carries `AssistantTools::index()` (names of every permitted tool, one line per module; only counts when the list is long) and descriptions of a few common tools plus those used by the latest answers of the chat (`tools` in `USAGE_JSON`, `MemStore::usedTools()`). The rest is loaded with `assistant.tools.unlock`; a tool called by its name before loading is loaded and asked for again, it never runs with guessed arguments. Local models get the short list without the index. The shared dialog and bots without a chosen chat still send the full catalog.
- **External models:** when the profile points outside the local network (`LlmConfig::isExternal`), the catalog also passes EventBus `assistant.tools.model`; `llm` hides tools there by `[llm] model_superadmin_ops`, `model_deny_classes`, `model_deny_modules`, `model_deny_ops` (UI `/llm/oauth?tab=access`, nothing is hidden by default). A class is taken from `module.json` → `data` (`tables`, `keys`, or `classes` for the whole module); BI datasets of a closed module are closed too (`OAuthOpScope::closedInTurn`). With `[llm] model_own_opt_in=1` every user may open modules marked `data.owner_only` (own records only, e.g. `wellness`) in `/assistant/prefs`. The model is told which modules are closed. Same policy class as OAuth/MCP: `OAuthOpScope`. Secrets are masked by `AiEgress`; do not add another filter.
- **Invoke** runs the same page handler in-process with `format=json` / `AgentHttp::capture` (no HTTP loopback).
- **Read tools** run immediately inside `AssistantHarness`.
- **Write tools** never auto-run: harness stores `base_assistant_pending` and returns `pending_actions[]`. UI buttons or bot callbacks confirm/cancel (TTL 15 minutes). Draft detail (who/what changes) comes from EventBus `assistant.write.preview` — owning modules append `lines` / set `handled` (`*AssistantPreview` in workweeks, calendar, payments, clients, ledger, catalog, procedures); harness only formats a generic args fallback.
- **Write preflight:** EventBus `assistant.write.preflight` runs before pending is stored (`AssistantWritePreflight`). Modules may set `blockers` / `suggest` / `noop` (see [module-agent-api.md](module-agent-api.md)). Suggest ops join the same plan via the relations-style follow-up round.
- **After Confirm** the chat gets a report written from the stored records, not by the model: one line per action (✅ done / ❌ not done with the reason), then paragraphs of the owning modules. Hook `assistant.confirm.report` (`items[]` {`op_id`, `args`, `ok`, `result`, `error`} → set `text`; append Markdown to `footer[]`, or `{text, block}`: a page draws the block through `assistant.block.render`, a bot sends the text). `wellness` adds the food with its calories and the day total against the target (`WellnessConfirmReport`): a card with bars on the page, text in the bot.
- **"Saved" without a queued write** is caught by `AssistantHarness::claimsWrite()`. The words live in the dictionaries (`assistant.claim.who|did|not|done`, separated by `|`) and every locale is checked: the reply follows the language of the user, not of the screen.
- **Save this conversation from an outside model** (MCP only, module `memory`): `memory.history.find` finds the stored copy by title, project and exact phrases of the user and returns the last saved messages; `memory.history.save` appends what is missing (`MemSync`: repeats are recognised, a history that does not meet the end of the stored chat is refused). `create=true` stores a new chat. A later export takes these messages over instead of adding copies. The other way round `memory.history.news` returns the messages written here after the last one that came from outside (or after the latest of the given phrases), in parts (`left`, `after`); a chat closed to external models is refused. `find` reports their number in `news`. The own assistant does not get these tools (`assistant.tools.model`).
- **System prompt hints** for product tools: EventBus `assistant.system.hints` (`op_ids`, `group_mode`, append to `hints[]`). Owning modules (finance, bi, payments, workweeks, calendar, wellness, …) register their own copy — assistant does not hardcode other modules’ domain rules.
- **Tool progress titles** (`humanOpTitle`): place from owning module — `{mod}.assistant.area.{area}` → `{mod}.assistant.tool_title` → `{mod}.module.name`. Generic action verbs stay in `assistant.tool.act.*`.

Opt out of the assistant tool list with `"assistant": false` on an op (used for `assistant.chat` / `assistant.confirm` / `llm.chat` to avoid recursion).

## UI

- `GET /assistant` — full chat page (all tools). With `memory` enabled it also has separate chats (`?chat=ID`), project folders (`?project=ID`), an archive (`?archived=1`) and search; `?dialog=1` is the shared dialog also used by the FAB and bots. Without `memory` the page is the shared dialog only
- `GET /assistant/chats?q=…` — search own chats; `POST /assistant/chats` — `op=chat.update|chat.version|chat.delete|project.save|project.delete|settings.save` (`AssistantChats`; owner-only data, no `SUPERADMIN_ACCESS` bypass)
- `GET`/`POST` `/assistant/import` (needs `memory`; files need `media`; a settings tab next to `/assistant/prefs`, like `/assistant/memory`) — ChatGPT export: the ZIP is uploaded in parts (up to 4 MB, less when `post_max_size` is smaller) with resume into closed `var/memory/import/` and deleted after a successful import; overview before anything is written, names for projects (the archive has none), then LongJob `memory.import` (stop, continue, repeat without duplicates). The import is `done` as soon as everything is taken out of the archive; the index of search by meaning is a separate step of the same job that can be stopped and continued without the archive, search by words works meanwhile. A chat gets the found fragments together with the messages around them (`MemContext::around`, one budget). With an external model the same model first writes up to 4 other wordings of the question (`MemContext::queries`, one short call, two previous messages of the user are taken into account), the searches are joined into one ranking (`MemContext::fuse`) and the budget is doubled; when that call fails, the search goes by the question alone. A local model skips this step: it is too slow for it. Embeddings are computed by the edge plugin `llm` when a host has the service «Personal memory» on `/edge-hosts` ([workers.md](workers.md)), otherwise by the Ollama server `[memory] embed_base` (default `http://127.0.0.1:11434`, local network only). A registered host that is down is not replaced: the search goes by words. Cron `memory.vectors` (every 5 minutes) indexes new messages. The card `/projects/{id}` lists the viewer's own chats of the project with a link to its folder here (`AssistantChats::projectCard`, `projects.card.sections`). Imported chats are closed to external models until the owner opens them here
- Files of a question (needs `memory` + `media`; separate chats only, the shared dialog keeps none): up to 4 photos (JPEG, PNG, WebP, GIF) or PDF by paperclip, paste or drop; `POST /assistant/chat` takes them as multipart `files[]`. `MemFileReader::check()` reads everything before the chat is touched, so a refused file leaves no trace. Originals are `MemFiles` (owner only); `base_mem_files` keeps the text of a PDF by pages and a description of a picture. The model gets reduced copies (2048 px, upright, no metadata, cache `var/memory/view`), PDF pages as text (`MemPdf`, Ghostscript with `-dSAFER`, file through stdin, time and page limits; Imagick as a fallback) and scanned pages as pictures: in full for the last 3 questions with files, up to 10 pictures and 60 000 characters a request, with a note of the pages it has not seen. Older files are a line `[file 123: name]` with the description, opened again by the tool `memory.file.view` (`model_files` in a tool result is taken out by the harness and sent as a message with pictures). Only a profile marked «Sees pictures» (`vision` in `/llm/tokens`) gets pictures, another one is refused before sending. Cron `memory.files` describes new pictures with the model of their chat, for the search
- `GET`/`POST` `/assistant/memory` (needs `memory`) — what is remembered, kept without manual approval. Facts (`MemFacts`: `proposed` = found by a model and used, `active` = word of the owner, `rejected` = excluded, `superseded` = outdated) are raw material; answers get overviews (`MemOverview`, `base_mem_overviews`): one about the owner (up to 3000 characters) and one per project (up to 4000), plus up to 10 facts close to the question. `MemRefresh` runs the steps new messages → facts → place (`general` / `project` / `minor` = search only) and weight → repeats and contradictions → overviews whose facts have changed; one model call per step, the next step is found in the tables, so an error or a spending limit loses nothing. By hand it is LongJob `memory.refresh`, at night cron `memory.refresh` (02:00–05:00, each user turns it on). A later date wins; a correction of the owner gives way only to later own words. A project gets 3 lines of the common overview from 10% of recent messages, 1 from 3%, none after 90 days of silence; sizes, shares and numbers are checked in code (`MemOverview::fit`). The page carries one overview and counters, everything else is loaded when it is opened (`part=facts|quotes|version|chats`, 50 facts a page). In a chat «remember …» is `memory.fact.save` with a confirmation. An external model gets the memory only with the switch on this screen; facts of a project with a separate memory stay inside it
- `POST /assistant/chat` — JSON `{ "message":"…" }` or `messages[]`; `chat_id` (0 = new chat, optional `project_id`, `profile`) works in a separate chat and answers 409 `need_egress` until the owner allows this chat for an external model; `edit_id` (own question of this chat) stores `message` as a new version and continues from it, the old version and its answers stay as another branch (`versions[]` in `history`, switched by `op=chat.version`, `message_id`); FAB adds `mode:"page"` + `page_context` (path/module/title/breadcrumbs/…)
- `usage` of a reply (`ms`, `in`, `cached`, `out`, `calls`, `model`) is the sum over all model requests of the turn; it is stored with the message and shown under it
- `POST /assistant/voice` (multipart `audio`) → `{job}`, `GET /assistant/voice?job=…` → `{state,text,error}`: a question by voice through the shared `asr` queue (`AssistantVoice`, `consumer_module=assistant`), the page then puts the text into the message field; sending is held while recording and recognising. The button is shown only when `asr` has a worker; browsers give the microphone on https or localhost only
- `POST /assistant/confirm` — `{ "token":"…", "action":"confirm"|"cancel" }`
- `POST /assistant/feedback` — rate a reply `{ rating:"good"|"bad", reasons:[], comment, messages:[{role,content}] }`; stored as JSONL under `var/assistant/feedback/YYYY-MM.jsonl`
- `GET`/`POST` `/assistant/prefs` — personal FAB prefs (all staff); JSON ops `assistant.prefs.get` / `assistant.prefs.save`; superadmin+`llm.manage` also gets `app_base_url` / `oauth_base` / `mcp_url` (edit `app.base_url` on `/settings`)
- `POST /assistant/fab/hide` — `{ "path":"/…" }` hide FAB on that path for the current user
- `GET`/`POST` `/assistant/eval` — **SUPERADMIN** hybrid eval (deterministic + live LLM); JSON on `Accept: application/json`
- Persona name: **Settings** (`/settings`) → Assistant name (SUPERADMIN / `core.settings`)
- Layout stamps `#freesaas-page-context` JSON and injects FAB via `core.layout.gate` → `floating`

**Shadow UI (browser only):** when a write is queued, `POST /assistant/chat` may also return `ui_actions[]` (`navigate` / `fill` / `highlight`) derived from the first pending op’s path + args (`AssistantUiActions`). The FAB auto-opens the edit screen and cosmetically fills matching `name=` fields so staff can see the draft; **Confirm still runs the API** (no HTML form submit). After Confirm, `ui_actions: [{type:"reload"}]` refreshes the page. Full chat does not auto-navigate — pending card has «Show on screen». Messengers ignore this channel.

Outgoing assistant text runs through `AssistantLinks::absolutize`: relative `/paths` become absolute admin URLs, and bare module roots with a single menu/route screen (e.g. `/finance` → `/finance/balance`) are rewritten so messengers and the chat UI do not get 404s.

Link discipline: the system prompt is **tool-scoped** — no hardcoded product modules. Module hints (payroll fund / FOT, finance, BI `open_url`, wellness food chain) are appended only when the matching tool is in **this** user's catalog. If the final reply still invents denied admin URLs, the harness sends one **link_repair** turn (lists bad hrefs + allowed tool paths/`open_url`) and asks the model to rewrite. Then `AssistantLinks::filterUnauthorized` strips any leftovers so hallucinated links never reach the user.

## Blocks (charts in an answer)

A read tool may return `ui_block: {kind, data, args}` next to its data. The harness takes it out of what the model sees (the model gets `shown_to_user: true`), keeps up to `AssistantHarness::MAX_BLOCKS` per answer and stores them with the message (`base_mem_messages.BLOCKS_JSON`; the shared dialog keeps them in `HISTORY_JSON`). For the page `AssistantDialog::renderBlocks()` asks the owning module through `assistant.block.render` (`block` → `html`, `assets` = module id); `assistant.js` loads those files once and fires `freesaas:content` on the block. `args` of the latest blocks go back into the prompt, so «the same by weeks» works. A bot answer gets a link to the chat instead of the picture.

The only block today is `bi.chart` from `bi.chart.build` ([bi.md](../../bi/docs/agent.md)). It stays in the short tool set of page chats and local models.

## Cards in an answer

A model may put a card straight into the text of an answer: diagram, comparison, steps, calculator with sliders. `assets/js/cards.js` draws it in the browser from the stored text, so old and imported messages need no migration. The prompt with the format is `assistant.system_prompt.cards`, added only when `opts.cards` is set (page chats; bots and groups do not get it, and `AssistantBotChats::html()` leaves only the text of a card).

- **Tags:** `card`, `box`, `col`, `row`, `grid` + `grid-item`, `title`, `text`, `caption`, `label`, `badge`, `icon` (Lucide names from `assets/vendor/lucide/icons.svg`), `divider`, `spacer`, `list` + `list-item`, `table` + `table-row` + `table-cell`, `svg` with shapes. Markdown works between and inside tags; fenced code is never drawn.
- **Controls:** `slider`, `input`, `textarea`, `checkbox`, `select`, `segmented-control`, `radio-group` + `radio`, `button`, `pressable`, `form`. State: `{@body const [x,setX]=useState(5)}`, derived values `{@body const y=x*2}`, `{#each list as x,i}`, `{#if}` / `{:else}`. State lives until the page is reloaded.
- **Safety:** no `eval`; expressions go through a small parser that knows only arithmetic, literals, arrow functions and listed `Math` / string / number / array methods. Tags and attributes are allow-listed, every value is escaped, links are `http(s)` or same-site, work per redraw is limited. A button can fill the input field (`sendMessage("…")`, a person sends it), open a link or copy text, and only on a click. What cannot be read is shown as text.
- **Check:** `node bin/check-assistant-cards.js`.

Figures of the system still come from tools and server blocks; a card is for explanation and what-if.

## Eval (regression suite)

Universal cases (no tenant-specific staff ids): tool-allowlist personas + graders for link/prompt bugs (`/finance` vs `/finance/balance`, `/bi/shares` vs `/bi/run`, no finance links without the tool) and shift-name resolution (`live.workweeks_resolve_names`: must CALL `workweeks.day`/`list` before asking surname/ID). Live shift cases use **fixture packs** under `modules/assistant/eval/fixtures/`: `workweeks_resolve_names.json` (one Dasha / one Tanya) and `workweeks_resolve_names_two_tanyas.json` (full day roster, two Tanyas). Writes are stubbed pending and do not touch the DB. Add `fixture` on a case + JSON under `eval/fixtures/` for more packs. When `link_repair` actually fired, the UI marks the card yellow (**repaired**) vs green clean pass.

```bash
php bin/freesaas.php assistant eval --live=0 --format=json   # deterministic only
php bin/freesaas.php assistant eval --format=json            # + live LLM
```

UI: **Assistant → Assistant eval** (`/assistant/eval`, SUPERADMIN). Stepped progress (one case per `POST action=run_one`); panel shows progress bar, question/answer cards, running stats. Last run is saved per LLM profile under `var/assistant/eval/{profile}.json` (not DB) and restored on entry — **Run all** or **Retry fails** / per-card **Retry**. Missing modules or LLM config → `skip`, not `fail`.

```bash
curl -sS -b jar.txt -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"messages":[{"role":"user","content":"How were things yesterday?"}]}' \
  'https://example.com/assistant/chat'
```

## Bot (staff)

With `bots` enabled, plugin `assistant` handles free-text on the staff webhook. Confirm/cancel via `assistant:ok:{token}` / `assistant:no:{token}`. Auth: `Auth::runAs(staff_id)`.

With `memory` enabled the bot works with the same chats and projects as the page (`AssistantBotChats`). Every reply ends with the project and chat it belongs to (bold) and the buttons «History» (messages of this chat, page by page) and «Change»: pick another chat, a project, start a new chat or return to the shared dialog. The choice is per user (`base_user_prefs` `assistant.bot_place`), the default is the shared dialog. The buttons under a reply are `assistant:gohist` and `assistant:go`: they open the menu as a new message, the reply stays in the chat without buttons. Only the last reply has buttons (`BotClient::replyKeep`). Messages are sent as HTML: text of people and models goes through `AssistantBotChats::html()` / `esc()`. When a chat needs permission for an external model, the bot asks with «Allow» (`assistant:allow`) or «Allow in all chats» (`assistant:allow_all`). A failed answer has «Retry» (`assistant:retry`).

**External models in all chats:** a per-user setting (`base_user_prefs` `assistant.egress_all`, «Assistant settings» `/assistant/prefs`, `egress_all`; also `op=settings.save`). On: every chat written here is allowed and new ones start allowed; a single chat can still be forbidden. Off: every chat asks again. Imported chats (`SOURCE=chatgpt`) are never covered and need their own permission.

**Side panel:** a project folder only expands; its pencil opens the project window (shared projects go to `/projects/ID`), `＋` starts a chat inside. One chat menu serves the right click, `⋯` in the list and `⋯` in the header (`openMenu()` in `chats.js`): pin (`PINNED`, on top of its project or of the common list), rename, move, remove from the project, permission, archive, delete. After a change the page redraws the panel from its own HTML (`refresh()`), there is no second renderer. The collapsed state is the cookie `achats_side=0`.

Both the page and the bot answer through `AssistantChats::answer()`; do not build a second turn. A voice message sent while the assistant is listening goes to `asr`, the bot repeats what it heard and answers. Check: `php bin/check-assistant-bot.php`.

**Photos and PDF** (`AssistantBotFiles`, needs `memory`): a caption is the question; files without words wait up to an hour in `var/assistant/bot/` and the next text or voice message is the question about them. An image sent as a file works the same. With the shared dialog chosen a new chat is started, because only chats keep files. Telegram delivers an album as separate updates one after another, so each photo is stored and the webhook calls itself; the call made for the last photo asks one question. Telegram gives a bot files up to 20 MB, Max links are read up to 40 MB; limits of pages and pictures are those of the page (`MemFileReader`).

**Max groups:** optional module [`assistant_groups`](../../assistant_groups/docs/agent.md) — mention → draft with `CONFIRM_MODE=capability` → manager confirm (button or text). Private DM flow unchanged (`CONFIRM_MODE=self`).

## Other installations

`/assistant/connections` (`AssistantConnections`, `McpClient`, table `base_assistant_connections`): FreeSaaS installations connected by a staff user, see [connect-mcp.md](../../llm/docs/connect-mcp.md#freesaas-to-freesaas). Tokens are personal and always sealed.

- Tools of a connection carry its code in front: `likespa.core.news.create`; without a code a tool is always our own. They are added to a turn of a separate chat (page or bot) and never to `AssistantTools::availableOps()`, so our own MCP server does not pass them on. The shared dialog has none.
- The model gets the names of the modules only (`prompt()`); descriptions come with `assistant.tools.list` / `assistant.tools.unlock`, hints of the modules there are asked once and cached. A chat of a project linked to a connection works with it by default.
- Every write waits for Confirm here; headline, lines and blockers are asked from the other side (`freesaas/preview`) and start with its name. The confirmation token is the key of the write, so a repeat after a lost answer is not executed twice.
- What comes back is data: `ui_block` and `model_files` of another installation are dropped.
- Lists of tools are refreshed on demand and once a day (cron `assistant.connections`).

## How-to ("how do I…")

Staff how-to answers use **`core.help.search`** / **`core.help.get`**, which read `module.json` → `agent.docs` → `docs/agents/*.md` (permission-filtered). Keep the **Human UI** section in that runbook updated — do not duplicate guides in i18n. Same tools appear on MCP `/llm/mcp`.

## Updates (self-update)

When module `updates` is enabled, the assistant sees `updates.status` / `updates.check` / `updates.apply` (and settings) if the staff user has `updates.view` / `updates.apply`. **Apply** also requires `SUPERADMIN_ACCESS` (same as the Updates UI). Flow: check → summarize → apply only on explicit ask (write tool → Confirm/Cancel). See [update.md](update.md).

## Adding a tool

1. Add `agent.ops[]` entry (path, permission, description; optional `side_effect`, `parameters` JSON Schema).
2. Ensure the page responds with `AgentHttp::emit` / `error` when `AgentHttp::wantsJson()`.
3. Done — assistant picks it up on next request.

See [module-agent-api.md](module-agent-api.md).

## Verify

```bash
php bin/freesaas.php module validate assistant
php bin/freesaas.php locale validate
php bin/freesaas.php health --module=assistant
php bin/freesaas.php assistant eval --live=0 --format=json
php bin/smoke.php
```
