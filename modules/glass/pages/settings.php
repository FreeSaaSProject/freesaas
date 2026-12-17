<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// «Оформление» (/glass): режим Liquid Glass для всей компании. Только директор (маршрут — SUPERADMIN_ACCESS).
// JSON для агентов — те же адреса: ?format=json или Accept: application/json (docs/agents/glass.md).
$wantsJson = AgentHttp::wantsJson();

$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Действия: set_mode (режим оформления; у первой формы поля action нет — по умолчанию set_mode)
    // и set_ny (новогодняя тема компании и дата автоотключения).
    $action = (string)($_POST['action'] ?? 'set_mode');
    $mode = (string)($_POST['mode'] ?? '');
    try {
        if ($action === 'set_mode') {
            GlassTheme::setMode($mode);
        } elseif ($action === 'set_ny') {
            GlassNewYear::setCompany(
                (string)($_POST['ny'] ?? ''),
                trim((string)($_POST['ny_until'] ?? GlassNewYear::until()))
            );
        } else {
            throw new InvalidArgumentException('action');
        }
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $error = $msg === 'mode' ? 'mode: off | preview | on'
            : ($msg === 'ny' ? 'ny: off | ' . implode(' | ', array_keys(GlassNewYear::THEMES))
            : ($msg === 'ny_until' ? 'ny_until: ГГГГ-ММ-ДД' : $msg));
    }
    if ($wantsJson) {
        if ($error !== '') {
            AgentHttp::error($error, 400);
        }
        AgentHttp::emit($action === 'set_ny'
            ? ['ok' => true, 'ny' => GlassNewYear::company(), 'ny_until' => GlassNewYear::until(), 'ny_active' => GlassNewYear::companyActive()]
            : ['ok' => true, 'mode' => GlassTheme::mode()]);
    }
    if ($error === '') {
        if ($action === 'set_mode' && $mode !== 'off') {
            // Директор сразу видит то, что выбрал.
            GlassTheme::setPreview(true);
        }
        header('Location: /glass?saved=1' . ($action === 'set_ny' ? '#ny' : ''), true, 303);
        exit;
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'mode' => GlassTheme::mode(),
        'modes' => GlassTheme::MODES,
        // Состояние в браузере того, кто спрашивает (cookie), а не у всей компании.
        'preview' => GlassTheme::previewOn(),
        'active' => GlassTheme::active(),
        'night' => GlassTheme::nightOn(),
        // Новогоднее оформление: выбор компании и тема в браузере вызывающего.
        'ny' => GlassNewYear::company(),
        'ny_until' => GlassNewYear::until(),
        'ny_active' => GlassNewYear::companyActive(),
        'ny_themes' => GlassNewYear::THEMES,
        'ny_current' => GlassNewYear::current(),
    ]);
}

// «Посмотреть у себя» новогоднюю тему (только этот браузер, до его закрытия): ?ny_try=<тема> | off.
if (isset($_GET['ny_try']) && !$wantsJson) {
    GlassNewYear::setTry((string)$_GET['ny_try']);
    header('Location: /glass#ny', true, 303);
    exit;
}

if (!empty($_GET['saved'])) {
    $message = t('glass.set.saved');
}

View::render('settings', [
    'title' => t('glass.set.title'),
    'message' => $message,
    'error' => $error,
    'mode' => GlassTheme::mode(),
    'preview' => GlassTheme::previewOn(),
    'ny' => GlassNewYear::company(),
    'nyUntil' => GlassNewYear::until(),
    'nyExpired' => GlassNewYear::expired(),
    'nyActive' => GlassNewYear::companyActive(),
    'nyTry' => GlassNewYear::tryTheme(),
], 'layout', 'glass');
