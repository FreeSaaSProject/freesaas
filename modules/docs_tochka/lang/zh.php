<?php
declare(strict_types=1);

return [
    'docs_tochka.module.name' => '文档 → Tochka（账单）',
    'docs_tochka.module.description' => '通过 Tochka Invoice API（ManageInvoiceData）将 FreeSaaS docs 账单推送到 Tochka 银行。非电子单据漫游。',
    'docs_tochka.module.summary' => '需要 docs 与 banks_tochka。账单卡片上有“推送到 Tochka”。JWT 来自 Tochka OAuth 或专用 invoice_jwt。电子单据/Diadoc 仅在银行界面。',

    'docs_tochka.menu.group' => 'Tochka · 账单',
    'docs_tochka.menu.status' => '桥接状态',
    'docs_tochka.menu.settings' => 'Tochka 设置',

    'docs_tochka.perm.view' => '查看 Tochka 账单状态',
    'docs_tochka.perm.push' => '向 Tochka 推送账单',
    'docs_tochka.perm.manage' => '管理 docs ↔ Tochka 桥接设置',

    'docs_tochka.setup.config' => '填写 Tochka customerCode 与 accountId（可选：带 ManageInvoiceData 的 JWT）',

    'docs_tochka.action.push' => '推送到 Tochka',
    'docs_tochka.action.push_confirm' => '在 Tochka 银行创建账单？若已存在，将删除并重建。',
    'docs_tochka.action.refresh' => '刷新支付状态',

    'docs_tochka.section.title' => 'Tochka 银行',
    'docs_tochka.section.document_id' => 'documentId',
    'docs_tochka.section.status' => '状态',
    'docs_tochka.section.amount' => '金额',
    'docs_tochka.section.nds' => '增值税',
    'docs_tochka.section.updated' => '更新于：{date}',

    'docs_tochka.push.ok' => '已在 Tochka 创建账单',
    'docs_tochka.refresh.ok' => '支付状态已刷新',
    'docs_tochka.warn.nds_20' => '组织税率 nds_20 已映射为 nds_22（Tochka Create Invoice 不再接受 20%）。',

    'docs_tochka.err.instance' => '未找到文档',
    'docs_tochka.err.kind' => '仅 invoice 类型文档可推送到 Tochka',
    'docs_tochka.err.void' => '已作废文档不可推送',
    'docs_tochka.err.config' => '请在 docs_tochka 设置中填写 customerCode 与 accountId',
    'docs_tochka.err.items' => '账单没有行项目（items 字段）',
    'docs_tochka.err.buyer' => '需要带 INN 的买方（文档上的 CRM 公司）',
    'docs_tochka.err.api' => 'Tochka API 错误',
    'docs_tochka.err.no_document_id' => 'Tochka 未返回 documentId',
    'docs_tochka.err.no_link' => '尚未向 Tochka 推送该账单',
    'docs_tochka.err.banks' => 'banks 模块不可用',
    'docs_tochka.err.connection' => '无活动的 Tochka 银行连接且未设置 invoice_jwt',

    'docs_tochka.settings.sec_api' => 'Tochka Invoice API',
    'docs_tochka.settings.hint' => '不膨胀 banks_tochka：OAuth/对账单仍在彼处。此处为 customerCode/accountId 与可选 ManageInvoiceData JWT。',
    'docs_tochka.settings.customer_code' => 'customerCode（Business）',
    'docs_tochka.settings.account_id' => '结算账户 accountId',
    'docs_tochka.settings.connection_id' => 'banks 连接 ID（0 = 第一个活动 tochka）',
    'docs_tochka.settings.connection_hint' => '当 invoice_jwt 为空时使用。',
    'docs_tochka.settings.invoice_jwt' => '专用 JWT（ManageInvoiceData）',
    'docs_tochka.settings.jwt_hint' => '若 Open Banking JWT 无账单权限，请粘贴带 ManageInvoiceData 的网银/应用 JWT。',
    'docs_tochka.settings.jwt_set' => 'JWT 已设置 — 输入新值以替换',
    'docs_tochka.settings.jwt_empty' => '未设置',
    'docs_tochka.settings.jwt_clear' => '清除 JWT',

    'docs_tochka.status.ready' => '桥接已就绪，可推送账单',
    'docs_tochka.status.not_ready' => '桥接未就绪',
    'docs_tochka.status.auth' => '令牌可用',
    'docs_tochka.status.table' => '日志表',
    'docs_tochka.status.yes' => '是',
    'docs_tochka.status.no' => '否',
    'docs_tochka.status.notes' => '限制',
    'docs_tochka.status.note_mcp' => 'Tochka MCP（6 个工具）不比 REST 更广且无账单 — 产品路径仅为 Invoice REST。',
    'docs_tochka.status.note_edo' => '电子单据 / Diadoc 漫游不在 API 中：签署与发送仅在银行界面「文档流转」。',
    'docs_tochka.status.note_scope' => 'Tochka 应用需要 ManageInvoiceData；Open Banking 对账单 scope 不够。',
    'docs_tochka.status.issue_customer' => '未设置 customer_code',
    'docs_tochka.status.issue_account' => '未设置 account_id',
    'docs_tochka.status.issue_table' => '未应用迁移 base_docs_tochka_invoices',
    'docs_tochka.status.issue_docs' => 'docs 模块已禁用',
    'docs_tochka.status.issue_banks_tochka' => 'banks_tochka 模块已禁用',
];
