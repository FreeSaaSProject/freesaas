# Web search (`websearch`)

The assistant searches the internet and reads pages. The PHP server never opens an address chosen by a model: the `web` plugin of an edge host does the network work ([workers.md](workers.md) § Plugin `web`), so shared hosting is enough.

## Setup

1. Edge host: enable plugin `web`, give the FreeSaaS key the scope `web.jobs`.
2. FreeSaaS: `/edge-hosts` → service `web` on; enable the module; check on `/websearch/settings`.
3. Search source, first that answers: Yandex / Brave API key (settings page, `cfg/modules/websearch.ini`; keys travel with each request and are not stored on the host) → search sites in a browser window of the host (`browser_search` in the plugin config) → Wikipedia.

## Tools

- `POST /websearch/search` `{q, lang?, limit?}` → `provider`, `results[{title,url,snippet}]`, `provider_errors`.
- `POST /websearch/open` `{url, find?, offset?, links?}` → text by parts of 5000 characters (`next_offset`); `find` opens a long page at the closest part.

## Safety rules

- A query with contacts, card numbers or keys (`DataClass::detect`) is refused.
- A model may open only an address the user wrote, one returned by search, or a link of an opened page (`base_web_pages`): a made-up address could carry data out. `AssistantHarness::turn()` gives the text of the user.
- Page text is returned with a warning that it is data. Pages are the owner's, live 7 days (`websearch.purge`) and never enter personal memory.
- `WebSearch::call()` is the way for other modules (`factcheck`); `WebSearch::remember()` makes their addresses openable.
