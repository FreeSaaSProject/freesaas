<?php
declare(strict_types=1);

return [
    'agentlog.module.name' => 'Agent call log',
    'agentlog.module.description' => 'Journal of external AI agent, MCP and assistant tool calls',
    'agentlog.module.summary' => 'Enable to audit what AI agents did in the system: who called which tool, when, whether it only read or changed data, and whether it succeeded. Fed by the assistant and MCP tool dispatch (soft dependency on llm and assistant); stores argument names only, never values.',

    'agentlog.perm.view' => 'Agent call log: view journal',

    'agentlog.menu.group' => 'Agent audit',
    'agentlog.menu.list' => 'Agent calls',
    'agentlog.title' => 'Agent call log',
    'agentlog.not_ready' => 'The journal table is not created yet. Run migrations for the agentlog module.',

    'agentlog.filter.date_from' => 'From date',
    'agentlog.filter.date_to' => 'To date',
    'agentlog.filter.user' => 'Staff user',
    'agentlog.filter.all_users' => 'All staff',
    'agentlog.filter.agent' => 'Agent',
    'agentlog.filter.all_agents' => 'All agents',
    'agentlog.filter.side_effect' => 'Read / write',
    'agentlog.filter.all_effects' => 'Read and write',

    'agentlog.side.read' => 'Read',
    'agentlog.side.write' => 'Write',
    'agentlog.result.ok' => 'OK',
    'agentlog.result.error' => 'Error',
    'agentlog.unit.ms' => 'ms',

    'agentlog.summary.title' => 'Staff summary',
    'agentlog.summary.col.staff' => 'Staff',
    'agentlog.summary.col.calls' => 'Calls',
    'agentlog.summary.col.reads' => 'Reads',
    'agentlog.summary.col.writes' => 'Writes',
    'agentlog.summary.col.errors' => 'Errors',
    'agentlog.summary.col.last' => 'Last call',

    'agentlog.journal.title' => 'Journal',
    'agentlog.col.when' => 'When',
    'agentlog.col.staff' => 'Staff',
    'agentlog.col.agent' => 'Agent',
    'agentlog.col.op' => 'Operation',
    'agentlog.col.effect' => 'Effect',
    'agentlog.col.result' => 'Result',
    'agentlog.col.duration' => 'Duration',
    'agentlog.empty' => 'No agent calls for the selected filters.',
];
