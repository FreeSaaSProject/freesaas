<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AgentlogRepository.php';

Assets::register('agentlog', [
    'css' => ['agentlog.css'],
]);

// Menu lives under llm.menu.group (Assistant), next to prefs — no own rail section.

ModuleManager::registerRoute('/agentlog', [
    'module' => 'agentlog',
    'methods' => ['GET'],
    'permission' => 'agentlog.view',
    'handler' => static function (): void {
        require base_path('modules/agentlog/pages/list.php');
    },
]);

// Emitted by assistant (AssistantTools::invokeOpMeta) after every in-process tool call:
// covers assistant chat, assistant groups and MCP tools/call. Absent when assistant is off.
EventBus::on('agent.tool.executed', [AgentlogRepository::class, 'onToolExecuted']);
