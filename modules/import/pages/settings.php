<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'enter') {
            $r = ImportModeOps::enter();
            if (empty($r['ok'])) {
                throw new RuntimeException((string)($r['message'] ?? 'refused'));
            }
            if ($wantsJson) {
                AgentHttp::emit($r);
                return;
            }
            $message = t('import.mode.flash.entered');
        } elseif ($action === 'rotate_key') {
            $r = ImportModeOps::rotateKey();
            if (empty($r['ok'])) {
                throw new RuntimeException((string)($r['error'] ?? 'refused'));
            }
            if ($wantsJson) {
                AgentHttp::emit($r);
                return;
            }
            $message = t('import.mode.flash.rotated');
        } elseif ($action === 'save_settings') {
            $r = ImportModeOps::saveSettings([
                'keep_staff_names' => !empty($_POST['keep_staff_names']) ? '1' : '0',
                'purge_extra_tables' => (string)($_POST['purge_extra_tables'] ?? ''),
            ]);
            if ($wantsJson) {
                AgentHttp::emit($r);
                return;
            }
            $message = t('import.mode.flash.saved');
        } else {
            throw new RuntimeException('Unknown action');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 409);
            return;
        }
    }
}

if ($wantsJson) {
    AgentHttp::emit(ImportModeOps::status());
    return;
}

View::render('settings', [
    'title' => t('import.mode.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('import.menu.list'), 'href' => '/import'],
        ['label' => t('import.mode.title'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'st' => ImportModeOps::status(),
    'purge_extra' => implode(',', array_map(static fn (array $p): string => $p[0] . ':' . $p[1], ImportPseudoExit::extraTables())),
], 'layout', 'import');
