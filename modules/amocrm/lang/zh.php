<?php
declare(strict_types=1);

return [
    'amocrm.module.name' => 'amoCRM',
    'amocrm.module.description' => '双向桥接：amo/Kommo 联系人、公司、线索 ↔ FreeSaaS 客户 + 销售 CRM。',
    'amocrm.module.summary' => '需要 clients + crm。设置 base_url + access_token。amo 线索映射为 CRM 交易（销售管道）。',

    'amocrm.perm.view' => '查看 amoCRM 桥接',
    'amocrm.perm.import' => '运行 amoCRM 导入',

    'amocrm.menu.group' => 'amoCRM',
    'amocrm.menu.status' => 'amoCRM 状态',
    'amocrm.menu.import' => '导入',
    'amocrm.menu.settings' => '设置',

    'amocrm.cron.import_contacts' => 'amoCRM 拉取联系人',
    'amocrm.cron.outbox' => 'amoCRM outbox 推送',

    'amocrm.status.api' => 'API 已配置',
    'amocrm.status.outbox' => 'Outbox 待处理',
    'amocrm.action.ping' => '测试 amoCRM 连接',
    'amocrm.warn.api' => '请先配置 base_url 和 access_token',
    'amocrm.import.dry_run' => '试运行（不写入）',
    'amocrm.import.run' => '拉取',
    'amocrm.import.hint' => '建议先试运行。线索会同步到销售管道。',
    'amocrm.import.done' => '导入完成。',
    'amocrm.import.failed' => '导入失败。',
    'amocrm.status.pull_off' => '设置中已禁用拉取',
    'amocrm.longjob.start' => '正在导入 {entity}…',
    'amocrm.longjob.page' => '{entity}：第 {page} 页，已获取 {fetched}',
    'amocrm.longjob.done' => '{entity} 导入完成（{n} 行）。',
    'amocrm.col.pull' => '启用拉取',
    'amocrm.col.push' => '启用推送',
    'amocrm.col.base_url' => '账户基础 URL',
    'amocrm.col.access_token' => '访问令牌',
    'amocrm.col.webhook_token' => '入站 webhook 令牌',
    'amocrm.col.worker_token' => 'Worker 令牌（任务）',
    'amocrm.col.timeout' => '超时（秒）',
    'amocrm.col.page_size' => '每页条数',
    'amocrm.secret.keep' => '留空则保持不变',
    'amocrm.flash.saved' => '已保存',
    'amocrm.flash.ping_ok' => '连接正常',
    'amocrm.flash.ping_fail' => '连接失败',

    'amocrm.setup.step.config' => '配置 amoCRM API',
    'amocrm.setup.step.config_help' => '复制 config.example.ini，并设置 base_url + access_token。',
    'amocrm.setup.ask.config' => '打开设置？',
    'amocrm.setup.choice.open' => '打开设置',
    'amocrm.module.offer' => 'amoCRM',
    'amocrm.module.pitch' => '迁移期间双向同步商机和联系人',
];
