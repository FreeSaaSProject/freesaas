<?php
declare(strict_types=1);

$path = '/security/patterns';
$testResult = null;
$testText = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $err = '';
    $done = '';
    if ($action === 'test') {
        // Dry run on a sample: nothing is stored or logged.
        $testText = function_exists('mb_substr') ? mb_substr((string)($_POST['text'] ?? ''), 0, 20000, 'UTF-8') : substr((string)($_POST['text'] ?? ''), 0, 20000);
        $found = DataClass::detect($testText);
        $masked = DataClass::mask($testText);
        $testResult = ['classes' => $found, 'masked' => $masked['text'], 'masked_counts' => $masked['counts']];
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'classes' => $found, 'masked_preview' => $masked['text']]);

            return;
        }
    } elseif ($action === 'save_rule') {
        $kind = (string)($_POST['kind'] ?? 'regex');
        $def = [
            'id' => trim((string)($_POST['id'] ?? '')),
            'class' => (string)($_POST['class'] ?? ''),
            'flags' => (string)($_POST['flags'] ?? ''),
            'mask' => trim((string)($_POST['mask'] ?? '')),
        ];
        if ($kind === 'terms') {
            $words = (string)($_POST['words'] ?? '');
            $def['words'] = preg_split('/\R/u', $words) ?: [];
        } else {
            $def['regex'] = (string)($_POST['regex'] ?? '');
            $def['validator'] = (string)($_POST['validator'] ?? '');
            $def['weight'] = (string)($_POST['weight'] ?? 'strong');
        }
        $err = DataPatterns::saveCustomRule($def);
        $done = t('security.patterns.saved');
    } elseif ($action === 'delete_rule') {
        $err = DataPatterns::deleteCustomRule(trim((string)($_POST['id'] ?? '')));
        $done = t('security.patterns.deleted');
    } elseif ($action === 'toggle_pack') {
        $packId = strtolower(trim((string)($_POST['pack'] ?? '')));
        $known = array_column(DataPatterns::packs(), 'id');
        if (!in_array($packId, $known, true)) {
            $err = t('security.patterns.err.unknown_pack');
        } else {
            $off = DataPatterns::disabledPacks();
            $off = in_array($packId, $off, true) ? array_values(array_diff($off, [$packId])) : array_merge($off, [$packId]);
            Config::set('security', 'packs_disabled', implode(',', $off));
            DataPatterns::reset();
            $done = t('security.patterns.pack_toggled');
        }
    } elseif ($action !== '') {
        $err = 'Unknown action';
    }

    if ($action !== 'test') {
        if (AgentHttp::wantsJson()) {
            if ($err !== '') {
                AgentHttp::error($err, 400);

                return;
            }
            AgentHttp::emit(['ok' => true, 'message' => $done]);

            return;
        }
        flash_set($err === '' ? 'ok' : 'error', $err === '' ? $done : $err);
        redirect($path);
    }
}

$packs = DataPatterns::packs();
$errors = DataPatterns::errors();
$custom = DataPatterns::readCustom();
$classes = array_values(array_diff(DataClass::ALL, [DataClass::PUBLIC]));

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'packs' => $packs,
        'errors' => $errors,
        'custom_rules' => ['patterns' => $custom['patterns'], 'terms' => $custom['terms']],
        'classes' => $classes,
    ]);

    return;
}

View::render('patterns', [
    'title' => t('security.patterns.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('security.menu.events'), 'href' => '/security'],
        ['label' => t('security.patterns.title'), 'current' => true],
    ]),
    'packs' => $packs,
    'errors' => $errors,
    'custom' => $custom,
    'classes' => $classes,
    'testResult' => $testResult,
    'testText' => $testText,
], 'layout', 'security');
