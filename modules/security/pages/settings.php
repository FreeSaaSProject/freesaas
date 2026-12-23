<?php
declare(strict_types=1);

$message = '';
$error = '';
$maintResult = null;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($isPost) {
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'rollup') {
            $days = max(1, min(365, (int)($_POST['days'] ?? 30)));
            $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
            $to = date('Y-m-d');
            $maintResult = ActivityRollup::rebuildRange($from, $to);
            $message = t('activity.settings.rollup_ok', ['days' => (int)$maintResult['days_rebuilt']]);
        } elseif ($action === 'prune') {
            $deleted = ActivityRollup::pruneExpired();
            $maintResult = ['deleted' => $deleted];
            $message = t('activity.settings.prune_ok', ['deleted' => $deleted]);
        } else {
            ActivityConfig::saveFromPost($_POST);
            if (array_key_exists('retention_days', $_POST)) {
                $ret = (int)$_POST['retention_days'];
                if ($ret < 1 || $ret > 3650) {
                    throw new InvalidArgumentException(t('security.settings.err.retention'));
                }
                Config::set('security', 'retention_days', (string)$ret);
            }
            if (array_key_exists('agentlog_retention_days', $_POST)) {
                $aret = (int)$_POST['agentlog_retention_days'];
                if ($aret < 7 || $aret > 365) {
                    throw new InvalidArgumentException(t('security.settings.err.agent_retention'));
                }
                Config::set('security', 'agentlog_retention_days', (string)$aret);
            }
            $message = t('activity.settings.saved');
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        $error = $e->getMessage();
    }
}

$values = ActivityConfig::formValues();
$values['retention_days'] = SecurityEventsRepository::retentionDays();
$values['agentlog_retention_days'] = AgentJournal::retentionDays();
$storage = ActivityConfig::tableStats();

if (AgentHttp::wantsJson()) {
    if ($isPost && $error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'message' => $message,
        'settings' => $values,
        'storage' => $storage,
        'maintenance' => $maintResult,
    ]);
}

View::render('settings', [
    'title' => t('activity.settings.title'),
    'message' => $message,
    'error' => $error,
    'values' => $values,
    'storage' => $storage,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('activity.menu.summary'), 'href' => '/security/workday'],
        ['label' => t('activity.menu.settings'), 'current' => true],
    ]),
], 'layout', 'security');
