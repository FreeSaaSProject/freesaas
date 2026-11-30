<?php
declare(strict_types=1);

return [
    'bitrix.module.name' => 'Bitrix24 CRM',
    'bitrix.module.description' => '双向桥接：Bitrix 联系人/公司/交易/线索 ↔ FreeSaaS 客户 + 销售 CRM。',
    'bitrix.module.summary' => '需要 clients + crm。配置传入 webhook 的 REST URL、webhook_token 和 worker_token。双轨运行，配合 outbox 推送。',

    'bitrix.perm.view' => '查看 Bitrix 桥接',
    'bitrix.perm.import' => '运行 Bitrix 导入',

    'bitrix.menu.group' => 'Bitrix24',
    'bitrix.menu.status' => 'Bitrix 状态',
    'bitrix.menu.import' => '导入',
    'bitrix.menu.settings' => '设置',

    'bitrix.cron.import_contacts' => 'Bitrix 拉取变更（公司、联系人、线索、交易）',
    'bitrix.pipeline.leads' => '线索（Bitrix24）',
    'bitrix.pipeline.deals_default' => '交易（Bitrix24）',
    'bitrix.pipeline.deals_n' => 'Bitrix24 销售漏斗 #{id}',
    'bitrix.cron.outbox' => 'Bitrix outbox 推送',

    'bitrix.status.api' => 'REST 已配置',
    'bitrix.status.outbox' => 'Outbox 待处理',
    'bitrix.action.ping' => '测试 Bitrix 连接',
    'bitrix.warn.api' => '请先在设置中配置 rest_url',
    'bitrix.import.dry_run' => '试运行（不写入）',
    'bitrix.import.run' => '拉取',
    'bitrix.import.hint' => '建议先试运行。线索映射到管道 kind=lead；交易映射到 kind=sale。',
    'bitrix.import.done' => '导入完成。',
    'bitrix.import.failed' => '导入失败。',
    'bitrix.status.pull_off' => '设置中已禁用拉取',
    'bitrix.longjob.start' => '正在导入 {entity}…',
    'bitrix.longjob.page' => '{entity}：第 {page} 页，已获取 {fetched}',
    'bitrix.longjob.done' => '{entity} 导入完成（{n} 行）。',
    'bitrix.col.pull' => '启用拉取',
    'bitrix.col.push' => '启用推送',
    'bitrix.col.portal' => '门户主机',
    'bitrix.col.rest_url' => 'REST webhook URL',
    'bitrix.col.webhook_token' => '入站 webhook 令牌',
    'bitrix.col.worker_token' => 'Worker 令牌（任务）',
    'bitrix.col.timeout' => '超时（秒）',
    'bitrix.col.page_size' => '每页条数',
    'bitrix.secret.keep' => '留空则保持不变',
    'bitrix.flash.saved' => '已保存',
    'bitrix.flash.ping_ok' => '连接正常',
    'bitrix.flash.ping_fail' => '连接失败',

    'bitrix.setup.step.config' => '配置 Bitrix REST',
    'bitrix.setup.step.config_help' => '复制 config.example.ini，并设置 rest_url 和令牌。',
    'bitrix.setup.ask.config' => '打开设置？',
    'bitrix.setup.choice.open' => '打开设置',
];
