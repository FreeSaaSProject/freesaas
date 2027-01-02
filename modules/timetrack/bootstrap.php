<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/TimetrackConfig.php';
require_once __DIR__ . '/lib/TimetrackDeviceAuth.php';
require_once __DIR__ . '/lib/TimetrackClassifier.php';
require_once __DIR__ . '/lib/TimetrackCalculator.php';
require_once __DIR__ . '/lib/TimetrackIngest.php';
require_once __DIR__ . '/lib/TimetrackRepository.php';
require_once __DIR__ . '/lib/TimetrackDailyChart.php';
require_once __DIR__ . '/lib/TimetrackAgentOps.php';

TimetrackAgentOps::register();

Assets::register('timetrack', [
    'css' => ['timetrack.css'],
    'js' => ['timetrack-charts.js'],
]);

Cron::register('timetrack.prune_raw', [
    'module' => 'timetrack',
    'label' => 'timetrack.cron.prune',
    'daily_at' => '03:30',
    'handler' => static function (): array {
        $pruned = TimetrackRepository::pruneOldRawEvents();
        return ['ok' => true, 'processed' => $pruned];
    },
]);

EventBus::on('projects.list.enhance', static function ($payload) {
    if (!is_array($payload) || !Auth::can('timetrack.view_own')) {
        return $payload;
    }
    $viewerId = (int)($payload['viewer_id'] ?? Auth::userId());
    $query = is_array($payload['query'] ?? null) ? $payload['query'] : [];
    $period = strtolower(trim((string)($query['tt_period'] ?? 'all')));
    if ($period !== 'month') {
        $period = 'all';
    }

    $selectHtml = '<select name="tt_period" onchange="this.form.submit()">'
        . '<option value="all"' . ($period === 'all' ? ' selected' : '') . '>' . te('timetrack.period.all') . '</option>'
        . '<option value="month"' . ($period === 'month' ? ' selected' : '') . '>' . te('timetrack.period.month') . '</option>'
        . '</select>';
    $payload['filters_html'][] = $selectHtml;

    $dateFrom = null;
    $dateTo = null;
    if ($period === 'month') {
        try {
            $tz = new DateTimeZone(TimetrackConfig::timezone());
            $now = new DateTimeImmutable('now', $tz);
        } catch (Throwable $e) {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
        $dateFrom = $now->format('Y-m-01');
        $dateTo = $now->format('Y-m-t');
    }

    $projectIds = is_array($payload['project_ids'] ?? null) ? $payload['project_ids'] : [];

    // Rolling 30-day chart above the list: sums of the projects shown on the page; last bar = today.
    $chartHtml = TimetrackDailyChart::renderForProjects($projectIds, $viewerId);
    if ($chartHtml !== '') {
        $payload['top_html'][] = $chartHtml;
    }

    $totals = TimetrackRepository::totalsByProjects($projectIds, $viewerId, $dateFrom, $dateTo);

    $cells = [];
    $hUnit = t('timetrack.hours_short');
    $aiShort = t('timetrack.ai_short');
    foreach ($projectIds as $pid) {
        $pid = (int)$pid;
        $row = $totals[$pid] ?? null;
        if ($row === null) {
            $cells[$pid] = '<span class="muted">—</span>';
            continue;
        }
        $hSec = (int)$row['human_sec'];
        $aSec = (int)$row['agent_sec'];
        $sSec = (int)$row['subagent_sec'];
        $aiSec = $aSec + $sSec;
        if ($hSec <= 0 && $aiSec <= 0) {
            $cells[$pid] = '<span class="muted">—</span>';
            continue;
        }
        $href = '/timetrack/project/' . $pid;
        if ($dateFrom !== null && $dateTo !== null) {
            $href .= '?date_from=' . rawurlencode($dateFrom) . '&date_to=' . rawurlencode($dateTo);
        }
        $tip = t('timetrack.actor.human') . ': ' . TimetrackRepository::formatHours($hSec) . ' ' . $hUnit
            . ' · ' . t('timetrack.actor.agent') . ': ' . TimetrackRepository::formatHours($aSec) . ' ' . $hUnit
            . ' · ' . t('timetrack.actor.subagent') . ': ' . TimetrackRepository::formatHours($sSec) . ' ' . $hUnit;
        $parts = [];
        if ($hSec > 0) {
            $parts[] = '<strong>' . e(TimetrackRepository::formatHours($hSec) . ' ' . $hUnit) . '</strong>';
        }
        if ($aiSec > 0) {
            $parts[] = '<span class="muted">' . e($aiShort . ' ' . TimetrackRepository::formatHours($aiSec) . ' ' . $hUnit) . '</span>';
        }
        $cells[$pid] = '<a href="' . e($href) . '" title="' . e($tip) . '">' . implode(' · ', $parts) . '</a>';
    }

    $payload['columns'][] = [
        'key' => 'timetrack',
        'label' => t('timetrack.col.time'),
        'cells' => $cells,
    ];
    return $payload;
});

EventBus::on('projects.card.sections', static function ($payload) {
    if (!is_array($payload) || !isset($payload['project']) || !Auth::can('timetrack.view_own')) {
        return $payload;
    }
    $project = $payload['project'];
    $pid = (int)($project['ID'] ?? 0);
    if ($pid <= 0) {
        return $payload;
    }
    $viewerId = (int)($payload['viewer_id'] ?? Auth::userId());
    $sum = TimetrackRepository::summary(['project_id' => $pid, 'group_by' => 'project_user'], $viewerId);
    $t = $sum['totals'];

    $staffIds = [];
    foreach ($sum['groups'] as $g) {
        $uid = (int)$g['g2'];
        if ($uid > 0) {
            $staffIds[] = $uid;
        }
    }
    $staffNames = UsersRepository::staffNamesIncluding($staffIds);

    ob_start();
    echo '<div class="tt-kpi-grid">';
    echo '<div class="tt-kpi"><div class="tt-kpi-label">' . te('timetrack.field.human_hours') . '</div><div class="tt-kpi-val">' . e(TimetrackRepository::formatHours((int)$t['human_sec'])) . '</div></div>';
    echo '<div class="tt-kpi"><div class="tt-kpi-label">' . te('timetrack.field.agent_hours') . '</div><div class="tt-kpi-val">' . e(TimetrackRepository::formatHours((int)$t['agent_sec'])) . '</div></div>';
    echo '<div class="tt-kpi"><div class="tt-kpi-label">' . te('timetrack.field.subagent_hours') . '</div><div class="tt-kpi-val">' . e(TimetrackRepository::formatHours((int)$t['subagent_sec'])) . '</div></div>';
    echo '<div class="tt-kpi"><div class="tt-kpi-label">' . te('timetrack.field.estimated_share') . '</div><div class="tt-kpi-val">' . e((string)$t['estimated_share']) . '%</div></div>';
    echo '</div>';
    if (!empty($sum['groups'])) {
        echo '<div class="table-wrap"><table class="data"><thead><tr><th>' . te('timetrack.field.user') . '</th><th>' . te('timetrack.field.human_hours') . '</th><th>' . te('timetrack.field.agent_hours') . '</th><th>' . te('timetrack.field.subagent_hours') . '</th></tr></thead><tbody>';
        foreach ($sum['groups'] as $g) {
            $uid = (int)$g['g2'];
            echo '<tr><td>' . e($staffNames[$uid] ?? ('#' . $uid)) . '</td>'
                . '<td>' . e(TimetrackRepository::formatHours((int)$g['human_sec'])) . '</td>'
                . '<td>' . e(TimetrackRepository::formatHours((int)$g['agent_sec'])) . '</td>'
                . '<td>' . e(TimetrackRepository::formatHours((int)$g['subagent_sec'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p style="margin-top:10px"><a class="btn-secondary btn-sm" href="/timetrack/project/' . $pid . '">' . te('timetrack.action.open_report') . '</a></p>';
    $html = (string)ob_get_clean();

    $payload['sections'][] = [
        'id' => 'timetrack',
        'title' => t('timetrack.card.title'),
        'html' => $html,
    ];
    $payload['json_sections']['timetrack'] = $t;
    return $payload;
});

ModuleManager::registerRoute('/agent/timetrack/ingest', [
    'module' => 'timetrack',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/ingest.php');
    },
]);

ModuleManager::registerRoute('/agent/timetrack/status', [
    'module' => 'timetrack',
    'methods' => ['GET'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/status.php');
    },
]);

ModuleManager::registerRoute('/timetrack', [
    'module' => 'timetrack',
    'methods' => ['GET'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/summary.php');
    },
]);

ModuleManager::registerRoute('/timetrack/project/{id}', [
    'module' => 'timetrack',
    'methods' => ['GET'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/project.php');
    },
]);

ModuleManager::registerRoute('/timetrack/user/{id}', [
    'module' => 'timetrack',
    'methods' => ['GET'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/user.php');
    },
]);

ModuleManager::registerRoute('/timetrack/entries', [
    'module' => 'timetrack',
    'methods' => ['GET'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/entries.php');
    },
]);

ModuleManager::registerRoute('/timetrack/entries/new', [
    'module' => 'timetrack',
    'methods' => ['GET', 'POST'],
    'permission' => 'timetrack.log_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/entry_edit.php');
    },
]);

ModuleManager::registerRoute('/timetrack/entries/{id}/edit', [
    'module' => 'timetrack',
    'methods' => ['GET', 'POST'],
    'permission' => 'timetrack.edit_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/entry_edit.php');
    },
]);

ModuleManager::registerRoute('/timetrack/chats', [
    'module' => 'timetrack',
    'methods' => ['GET', 'POST'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/chats.php');
    },
]);

ModuleManager::registerRoute('/timetrack/chats/{id}', [
    'module' => 'timetrack',
    'methods' => ['GET', 'POST'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/chat_view.php');
    },
]);

ModuleManager::registerRoute('/timetrack/inbox', [
    'module' => 'timetrack',
    'methods' => ['GET', 'POST'],
    'permission' => 'timetrack.view_own',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/inbox.php');
    },
]);

BulkActions::register('timetrack_inbox', 'bind', [
    'label' => 'timetrack.bulk.bind',
    'permission' => 'timetrack.edit_own',
    'fields' => [
        [
            'name' => 'project_id',
            'type' => 'select',
            'label' => 'timetrack.field.project',
            'options' => static function (): array {
                $viewerId = Auth::userId();
                $res = ProjectsRepository::listProjects(
                    ['status' => 'active', 'limit' => 300],
                    $viewerId,
                    Auth::can('projects.view_all')
                );
                $out = [];
                foreach ($res['rows'] as $pr) {
                    $out[(int)$pr['ID']] = (string)$pr['NAME'];
                }
                return $out;
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $projectId = max(0, (int)($params['project_id'] ?? 0));
        $viewerId = Auth::userId();
        $canOthers = Auth::can('timetrack.edit_others');
        $done = 0;
        $skipped = [];
        if ($projectId < 1) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('timetrack.err.project_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        foreach ($ids as $id) {
            $id = (int)$id;
            $chat = TimetrackRepository::findChat($id);
            if ($chat === null) {
                $skipped[] = ['id' => $id, 'reason' => t('timetrack.err.not_found')];
                continue;
            }
            if ((int)$chat['USER_ID'] !== $viewerId && !$canOthers) {
                $skipped[] = ['id' => $id, 'reason' => t('timetrack.err.forbidden')];
                continue;
            }
            try {
                TimetrackClassifier::bindChat($id, $projectId, '', 'manual');
                $done++;
            } catch (Throwable $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    },
]);

BulkActions::register('timetrack_inbox', 'exclude', [
    'label' => 'timetrack.bulk.exclude',
    'permission' => 'timetrack.edit_own',
    'run' => static function (array $ids, array $params): array {
        $viewerId = Auth::userId();
        $canOthers = Auth::can('timetrack.edit_others');
        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            $chat = TimetrackRepository::findChat($id);
            if ($chat === null) {
                $skipped[] = ['id' => $id, 'reason' => t('timetrack.err.not_found')];
                continue;
            }
            if ((int)$chat['USER_ID'] !== $viewerId && !$canOthers) {
                $skipped[] = ['id' => $id, 'reason' => t('timetrack.err.forbidden')];
                continue;
            }
            TimetrackRepository::setChatExcluded($id, true);
            $done++;
        }
        return ['done' => $done, 'skipped' => $skipped];
    },
]);

ModuleManager::registerRoute('/timetrack/settings', [
    'module' => 'timetrack',
    'methods' => ['GET', 'POST'],
    'permission' => 'timetrack.manage_settings',
    'handler' => static function (): void {
        require base_path('modules/timetrack/pages/settings.php');
    },
]);
