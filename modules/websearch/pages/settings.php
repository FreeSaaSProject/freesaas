<?php
declare(strict_types=1);

$message = '';
$error = '';
$test = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        Config::set('websearch', 'yandex_folder', trim((string)($_POST['yandex_folder'] ?? Config::get('websearch', 'yandex_folder', ''))));
        foreach (['yandex', 'brave'] as $p) {
            $key = trim((string)($_POST[$p . '_key'] ?? ''));
            if (!empty($_POST['clear_' . $p])) {
                Config::set('websearch', $p . '_key', '');
            } elseif ($key !== '') {
                Config::set('websearch', $p . '_key', $key);
            }
        }
        $message = t('core.common.saved');
        if (!empty($_POST['test'])) {
            $test = WebSearch::search(t('websearch.settings.test_query'), '', 3);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$host = WebSearch::host();
$state = [
    'worker' => $host !== null ? (string)$host['NAME'] : '',
    'sites' => $host !== null ? WebSearch::sites($host) : [],
    'yandex_folder' => (string)Config::get('websearch', 'yandex_folder', ''),
    'yandex_key_set' => trim((string)Config::get('websearch', 'yandex_key', '')) !== '',
    'brave_key_set' => trim((string)Config::get('websearch', 'brave_key', '')) !== '',
];
if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit(['ok' => true] + $state + ($test !== null ? ['test' => $test] : []));

    return;
}
View::render('settings', $state + [
    'title' => t('websearch.settings.title'),
    'message' => $message,
    'error' => $error,
    'test' => $test,
], 'layout', 'websearch');
