<?php
declare(strict_types=1);

return [
    'acquiring.module.name' => '在线收单',
    'acquiring.module.description' => '店面订单的多服务商在线支付（独立数据表；通过 EventBus 标记已支付）。',
    'acquiring.module.summary' => '启用后可接收在线银行卡支付。在设置中配置一个或多个服务商。可选依赖：orders、client_mcp。不替代员工结算模块 payments。',

    'acquiring.perm.view' => '查看收单支付',
    'acquiring.perm.manage' => '管理收单设置',
    'acquiring.menu.payments' => '在线支付',
    'acquiring.menu.settings' => '收单设置',

    'acquiring.setup.step.provider' => '连接服务商',
    'acquiring.setup.step.provider_help' => '启用 YooKassa 和/或 T-Bank，并粘贴商户凭据。',
    'acquiring.setup.ask.provider' => '打开收单设置？',
    'acquiring.setup.choice.open' => '打开设置',

    'acquiring.settings.title' => '收单设置',
    'acquiring.settings.saved' => '设置已保存',
    'acquiring.settings.default' => '默认服务商',
    'acquiring.settings.allow_choice' => '允许客户在结账时选择服务商',
    'acquiring.settings.enabled' => '已启用',
    'acquiring.settings.save' => '保存',
    'acquiring.settings.yookassa' => 'YooKassa',
    'acquiring.settings.tbank' => 'T-Bank',
    'acquiring.settings.shop_id' => 'Shop ID',
    'acquiring.settings.secret' => '密钥',
    'acquiring.settings.terminal_key' => 'Terminal key',
    'acquiring.settings.password' => '密码',
    'acquiring.settings.stub_hint' => '仅在 app.demo_readonly=1 时允许 stub（?stub=1）和空凭据。',
    'acquiring.settings.ledger' => '支付成功后写入账本流水',
    'acquiring.settings.ledger_account' => '账本账户（ID）',
    'acquiring.settings.ledger_type' => '流水类型（ID）',
    'acquiring.settings.ledger_hint' => '0 = 不创建流水。否则记入指定账户/类型的流入。',
    'acquiring.ledger.descr' => '订单 #{order} 在线支付（{provider} {ref}）',
    'acquiring.err.stub_denied' => '非 demo_readonly 禁止 stub 支付',
    'acquiring.err.no_credentials' => '缺少服务商凭据（仅 demo 可用 stub）',

    'acquiring.payments.title' => '在线支付',
    'acquiring.payments.empty' => '暂无支付记录。',
    'acquiring.payments.col_id' => 'ID',
    'acquiring.payments.col_order' => '订单',
    'acquiring.payments.col_provider' => '服务商',
    'acquiring.payments.col_amount' => '金额',
    'acquiring.payments.col_status' => '状态',
    'acquiring.payments.col_dt' => '创建时间',

    'acquiring.status.title' => '收单状态',
    'acquiring.err.no_provider' => '未启用任何收单服务商',
    'acquiring.err.order' => '未找到订单',
    'acquiring.err.create' => '无法创建支付',
    'acquiring.checkout.ok' => '支付已创建',

    'acquiring.module.recommend_reason' => '已启用店面：可接收订单和预约的在线支付。',
    'acquiring.module.offer' => '在线支付',
    'acquiring.module.pitch' => '直接在网站上刷卡支付',
];
