<?php
declare(strict_types=1);

return [
    'docs_tochka.module.name' => 'Docs → Tochka (invoices)',
    'docs_tochka.module.description' => 'Push FreeSaaS docs invoices to Tochka Bank via Invoice API (ManageInvoiceData). Not EDO roaming.',
    'docs_tochka.module.summary' => 'Requires docs and banks_tochka. “Push to Tochka” on invoice cards. JWT from Tochka OAuth or a dedicated invoice_jwt. EDO/Diadoc only in the bank UI.',

    'docs_tochka.menu.group' => 'Tochka · invoices',
    'docs_tochka.menu.status' => 'Bridge status',
    'docs_tochka.menu.settings' => 'Tochka settings',

    'docs_tochka.perm.view' => 'View Tochka invoice status',
    'docs_tochka.perm.push' => 'Push invoices to Tochka',
    'docs_tochka.perm.manage' => 'Manage docs ↔ Tochka bridge settings',

    'docs_tochka.setup.config' => 'Set Tochka customerCode and accountId (and optionally a JWT with ManageInvoiceData)',

    'docs_tochka.action.push' => 'Push to Tochka',
    'docs_tochka.action.push_confirm' => 'Create an invoice in Tochka Bank? If one already exists, it will be deleted and recreated.',
    'docs_tochka.action.refresh' => 'Refresh payment status',

    'docs_tochka.section.title' => 'Tochka Bank',
    'docs_tochka.section.document_id' => 'documentId',
    'docs_tochka.section.status' => 'Status',
    'docs_tochka.section.amount' => 'Amount',
    'docs_tochka.section.nds' => 'VAT',
    'docs_tochka.section.updated' => 'Updated: {date}',

    'docs_tochka.push.ok' => 'Invoice created in Tochka',
    'docs_tochka.refresh.ok' => 'Payment status refreshed',
    'docs_tochka.warn.nds_20' => 'Org rate nds_20 was mapped to nds_22 (Tochka Create Invoice no longer accepts 20%).',

    'docs_tochka.err.instance' => 'Document not found',
    'docs_tochka.err.kind' => 'Only invoice-kind documents can be pushed to Tochka',
    'docs_tochka.err.void' => 'Void documents cannot be pushed',
    'docs_tochka.err.config' => 'Set customerCode and accountId in docs_tochka settings',
    'docs_tochka.err.items' => 'Invoice has no line items (items field)',
    'docs_tochka.err.buyer' => 'Buyer with INN is required (CRM company on the document)',
    'docs_tochka.err.api' => 'Tochka API error',
    'docs_tochka.err.no_document_id' => 'Tochka did not return documentId',
    'docs_tochka.err.no_link' => 'Invoice has not been pushed to Tochka yet',
    'docs_tochka.err.banks' => 'banks module unavailable',
    'docs_tochka.err.connection' => 'No active Tochka bank connection and no invoice_jwt',

    'docs_tochka.settings.sec_api' => 'Tochka Invoice API',
    'docs_tochka.settings.hint' => 'Does not bloat banks_tochka: OAuth/statements stay there. Here: customerCode/accountId and optional JWT with ManageInvoiceData.',
    'docs_tochka.settings.customer_code' => 'customerCode (Business)',
    'docs_tochka.settings.account_id' => 'Settlement accountId',
    'docs_tochka.settings.connection_id' => 'banks connection id (0 = first active tochka)',
    'docs_tochka.settings.connection_hint' => 'Used when invoice_jwt is empty.',
    'docs_tochka.settings.invoice_jwt' => 'Dedicated JWT (ManageInvoiceData)',
    'docs_tochka.settings.jwt_hint' => 'If the Open Banking JWT lacks invoice rights, paste a JWT from the internet bank / app with ManageInvoiceData.',
    'docs_tochka.settings.jwt_set' => 'JWT is set — enter a new one to replace',
    'docs_tochka.settings.jwt_empty' => 'Not set',
    'docs_tochka.settings.jwt_clear' => 'Clear JWT',

    'docs_tochka.status.ready' => 'Bridge is ready to push invoices',
    'docs_tochka.status.not_ready' => 'Bridge is not ready',
    'docs_tochka.status.auth' => 'Token available',
    'docs_tochka.status.table' => 'Journal table',
    'docs_tochka.status.yes' => 'yes',
    'docs_tochka.status.no' => 'no',
    'docs_tochka.status.notes' => 'Limits',
    'docs_tochka.status.note_mcp' => 'Tochka MCP (6 tools) is not wider than REST and has no invoices — product path is Invoice REST only.',
    'docs_tochka.status.note_edo' => 'EDO / Diadoc roaming is not in the API: sign and send only in the bank UI “Document flow”.',
    'docs_tochka.status.note_scope' => 'The Tochka app needs ManageInvoiceData; Open Banking statement scopes are not enough.',
    'docs_tochka.status.issue_customer' => 'customer_code is empty',
    'docs_tochka.status.issue_account' => 'account_id is empty',
    'docs_tochka.status.issue_table' => 'Migration base_docs_tochka_invoices not applied',
    'docs_tochka.status.issue_docs' => 'docs module is disabled',
    'docs_tochka.status.issue_banks_tochka' => 'banks_tochka module is disabled',
];
