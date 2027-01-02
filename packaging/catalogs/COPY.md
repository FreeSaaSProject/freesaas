# Catalog listing copy

The owner submits these forms. Checked 2026-12-19 after the owner submissions.

GitHub: https://github.com/FreeSaaSProject/freesaas

Staff MCP docs: https://github.com/FreeSaaSProject/freesaas/blob/main/modules/llm/docs/connect-mcp.md

License: AGPL-3.0-or-later

Public site if a catalog rejects a bare GitHub URL: https://freesaas.ru

## selfh.st

Form: https://selfh.st/submit

- Name: FreeSaaS
- URL: https://github.com/FreeSaaSProject/freesaas
- License: AGPL-3.0-or-later
- Short description: Self-hosted modular business OS for CRM, booking, staff scheduling, warehouse, finance, and operations. PHP and MySQL, no separate application framework. Staff and agents operate the same instance through the UI, CLI, and an optional OAuth MCP endpoint.
- Longer description: FreeSaaS is a self-hosted business system. An instance starts with a core for auth, users, and settings, then enables product modules such as clients, CRM, booking, calendar, catalog, stock, and ledger. The admin UI is server-rendered PHP. Operators and coding agents can install, enable modules, and check health with `php bin/freesaas.php` or the token-protected `/agent/*` HTTP API. When the `llm` and `assistant` modules are on, staff tools are available at `/llm/mcp` over Streamable HTTP with OAuth. A public storefront is optional and separate from the staff admin.
- AI note for the owner to edit: the product includes optional LLM, assistant, and MCP modules. They are off until an operator enables them. Agents can operate an instance the owner already runs. It is not a hosted AI service.

## LibHunt

LibHunt adds a missing project by suggesting it as an alternative to an existing one. FreeSaaS is already listed:

https://www.libhunt.com/r/FreeSaaSProject/freesaas

If a later submit still asks for “Suggest an alternative to”, use Dolibarr:

https://www.libhunt.com/Dolibarr/dolibarr

Then paste:

```text
https://github.com/FreeSaaSProject/freesaas
```

## SaaSHub

Form: https://www.saashub.com/services/submit

SaaSHub asks the human operator to submit the product. Suggested fields:

- Name: FreeSaaS
- Website URL: https://freesaas.ru
- Repository, if asked: https://github.com/FreeSaaSProject/freesaas
- Categories: self-hosted, CRM, ERP, business software
- Competitors, if asked: look at the categories already used by self-hosted CRM and ERP products on SaaSHub
- Pricing: free to self-host under AGPL-3.0-or-later; optional commercial license
- Description: FreeSaaS is a self-hosted modular business OS. One instance can run CRM, booking, staff scheduling, warehouse, and finance modules. It is installed on the operator's own host with PHP and MySQL. Staff use the web admin. Agents can use the CLI, the `/agent/*` API, and an optional OAuth MCP endpoint at `/llm/mcp`.

SaaSHub rejects products that are not in English and products that are not released yet. Verification with an email on the product domain raises priority.
