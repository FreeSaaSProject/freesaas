<?php
declare(strict_types=1);

// Storage, import and recall of personal chats. The screen belongs to the assistant module (/assistant).
require_once __DIR__ . '/lib/MemScope.php';
require_once __DIR__ . '/lib/MemText.php';
require_once __DIR__ . '/lib/MemFiles.php';
require_once __DIR__ . '/lib/MemStore.php';
require_once __DIR__ . '/lib/MemEmbed.php';
require_once __DIR__ . '/lib/MemSearch.php';
require_once __DIR__ . '/lib/MemArchive.php';
require_once __DIR__ . '/lib/MemCitations.php';
require_once __DIR__ . '/lib/MemSync.php';
require_once __DIR__ . '/lib/MemImporter.php';
require_once __DIR__ . '/lib/MemImportRuns.php';
require_once __DIR__ . '/lib/MemImportJob.php';
require_once __DIR__ . '/lib/MemFacts.php';
require_once __DIR__ . '/lib/MemFactsJob.php';
require_once __DIR__ . '/lib/MemOverview.php';
require_once __DIR__ . '/lib/MemRefresh.php';
require_once __DIR__ . '/lib/MemContext.php';
require_once __DIR__ . '/lib/MemPdf.php';
require_once __DIR__ . '/lib/MemFileReader.php';

MemFiles::register();
MemImportJob::register();
MemRefresh::register();
MemFileReader::register();

foreach (['/memory/history' => ['GET', 'POST'], '/memory/history/news' => ['GET']] as $path => $methods) {
    ModuleManager::registerRoute($path, [
        'module' => 'memory',
        'methods' => $methods,
        'permission' => 'memory.use',
        'handler' => static function (): void {
            require base_path('modules/memory/pages/history.php');
        },
    ]);
}
ModuleManager::registerRoute('/memory/facts', [
    'module' => 'memory',
    'methods' => ['POST'],
    'permission' => 'memory.use',
    'handler' => static function (): void {
        require base_path('modules/memory/pages/fact.php');
    },
]);
ModuleManager::registerRoute('/memory/files', [
    'module' => 'memory',
    'methods' => ['GET'],
    'permission' => 'memory.use',
    'handler' => static function (): void {
        require base_path('modules/memory/pages/file.php');
    },
]);
EventBus::on('assistant.write.preview', static function ($payload) {
    if (is_array($payload) && ($payload['op_id'] ?? '') === 'memory.fact.save') {
        $project = trim((string)($payload['args']['project'] ?? ''));
        $payload['headline'] = t('memory.preview.fact');
        $payload['lines'] = [(string)($payload['args']['statement'] ?? ''), $project !== '' ? t('memory.preview.project', ['name' => $project]) : t('memory.preview.general')];
        $payload['handled'] = true;
    }

    return $payload;
});
// Saving a conversation is for assistants outside; the own one already writes its chats here.
EventBus::on('assistant.tools.model', static function ($payload) {
    if (is_array($payload) && is_array($payload['ops'] ?? null)) {
        $payload['ops'] = array_values(array_filter($payload['ops'], static fn ($op): bool => !is_array($op) || strpos((string)($op['id'] ?? ''), 'memory.history.') !== 0));
    }

    return $payload;
});

EdgeHosts::registerService(MemEmbed::SERVICE, ['module' => 'memory', 'label' => 'memory.edge.service', 'max_inflight' => 4]);
Cron::register('memory.vectors', [
    'module' => 'memory',
    'label' => 'memory.cron.vectors',
    'every' => 5,
    'handler' => static fn(): array => MemEmbed::catchUp(),
]);
