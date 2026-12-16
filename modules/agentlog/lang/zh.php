<?php
declare(strict_types=1);

return [
    'agentlog.module.name' => '智能体调用日志',
    'agentlog.module.description' => '外部 AI 智能体、MCP 与助手的工具调用日志',
    'agentlog.module.summary' => '启用后可审计 AI 智能体在系统中的操作：谁在何时调用了哪个工具、仅读取还是修改了数据、是否成功。数据来自助手与 MCP 的工具分发（对 llm 与 assistant 为软依赖）；只记录参数名，不记录参数值。',

    'agentlog.perm.view' => '智能体调用日志：查看',

    'agentlog.menu.group' => '智能体审计',
    'agentlog.menu.list' => '智能体调用',
    'agentlog.title' => '智能体调用日志',
    'agentlog.not_ready' => '日志表尚未创建，请运行 agentlog 模块的迁移。',

    'agentlog.filter.date_from' => '起始日期',
    'agentlog.filter.date_to' => '截止日期',
    'agentlog.filter.user' => '员工',
    'agentlog.filter.all_users' => '全部员工',
    'agentlog.filter.agent' => '智能体',
    'agentlog.filter.all_agents' => '全部智能体',
    'agentlog.filter.side_effect' => '读取 / 写入',
    'agentlog.filter.all_effects' => '读取与写入',

    'agentlog.side.read' => '读取',
    'agentlog.side.write' => '写入',
    'agentlog.result.ok' => '成功',
    'agentlog.result.error' => '错误',
    'agentlog.unit.ms' => '毫秒',

    'agentlog.summary.title' => '员工汇总',
    'agentlog.summary.col.staff' => '员工',
    'agentlog.summary.col.calls' => '调用数',
    'agentlog.summary.col.reads' => '读取',
    'agentlog.summary.col.writes' => '写入',
    'agentlog.summary.col.errors' => '错误',
    'agentlog.summary.col.last' => '最近调用',

    'agentlog.journal.title' => '日志',
    'agentlog.col.when' => '时间',
    'agentlog.col.staff' => '员工',
    'agentlog.col.agent' => '智能体',
    'agentlog.col.op' => '操作',
    'agentlog.col.effect' => '影响',
    'agentlog.col.result' => '结果',
    'agentlog.col.duration' => '耗时',
    'agentlog.empty' => '所选筛选条件下没有智能体调用。',
];
