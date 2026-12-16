<?php
declare(strict_types=1);

return [
    'agentlog.module.name' => 'Журнал вызовов агентов',
    'agentlog.module.description' => 'Журнал вызовов инструментов внешними ИИ-агентами, MCP и ассистентом',
    'agentlog.module.summary' => 'Включайте, чтобы видеть, что ИИ-агенты делали в системе: кто вызвал какой инструмент, когда, только читал или менял данные и чем закончилось. Данные поступают из диспетчера инструментов ассистента и MCP (мягкая зависимость от llm и assistant); хранятся только имена аргументов, без значений.',

    'agentlog.perm.view' => 'Журнал вызовов агентов: просмотр',

    'agentlog.menu.group' => 'Аудит агентов',
    'agentlog.menu.list' => 'Вызовы агентов',
    'agentlog.title' => 'Журнал вызовов агентов',
    'agentlog.not_ready' => 'Таблица журнала ещё не создана. Выполните миграции модуля agentlog.',

    'agentlog.filter.date_from' => 'С даты',
    'agentlog.filter.date_to' => 'По дату',
    'agentlog.filter.user' => 'Сотрудник',
    'agentlog.filter.all_users' => 'Все сотрудники',
    'agentlog.filter.agent' => 'Агент',
    'agentlog.filter.all_agents' => 'Все агенты',
    'agentlog.filter.side_effect' => 'Чтение / запись',
    'agentlog.filter.all_effects' => 'Чтение и запись',

    'agentlog.side.read' => 'Чтение',
    'agentlog.side.write' => 'Запись',
    'agentlog.result.ok' => 'ОК',
    'agentlog.result.error' => 'Ошибка',
    'agentlog.unit.ms' => 'мс',

    'agentlog.summary.title' => 'Сводка по сотрудникам',
    'agentlog.summary.col.staff' => 'Сотрудник',
    'agentlog.summary.col.calls' => 'Вызовов',
    'agentlog.summary.col.reads' => 'Чтений',
    'agentlog.summary.col.writes' => 'Записей',
    'agentlog.summary.col.errors' => 'Ошибок',
    'agentlog.summary.col.last' => 'Последний вызов',

    'agentlog.journal.title' => 'Журнал',
    'agentlog.col.when' => 'Когда',
    'agentlog.col.staff' => 'Сотрудник',
    'agentlog.col.agent' => 'Агент',
    'agentlog.col.op' => 'Операция',
    'agentlog.col.effect' => 'Эффект',
    'agentlog.col.result' => 'Результат',
    'agentlog.col.duration' => 'Длительность',
    'agentlog.empty' => 'Нет вызовов агентов по выбранным фильтрам.',
];
