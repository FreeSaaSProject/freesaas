<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require_once __DIR__ . '/lib/GlassTheme.php';
require_once __DIR__ . '/lib/GlassNewYear.php';

// Стили и иконки поверх core.css. Подключаются на всех страницах админки (и на входе), когда оформление включено.
// Регистрация только при включённом оформлении: иначе View::render(..., 'glass') подтянул бы их на странице настроек.
if (GlassTheme::active()) {
    // Новогодняя тема (lib/GlassNewYear.php) — до «Ночной», чтобы в «Ночной» фон оставался чёрным.
    // «Ночная» (OLED) — отдельный файл поверх тёмной темы, если выбрана в этом браузере.
    $glassCss = array_merge(['glass.css'], GlassNewYear::cssFiles());
    if (GlassTheme::nightOn()) {
        $glassCss[] = 'glass-night.css';
    }
    Assets::register('glass', [
        'css' => $glassCss,
        'js' => array_merge(['glass-icons.js', 'glass.js'], GlassNewYear::jsFiles()),
    ]);
    Assets::need('glass');
}
GlassNewYear::boot();

// В режиме «образец» — плашка внизу: включить / выключить у себя.
EventBus::on('core.layout.gate', static function ($payload) {
    if (!is_array($payload) || !Auth::check() || GlassTheme::mode() !== 'preview') {
        return $payload;
    }
    $back = rawurlencode(GlassTheme::backPath((string)($_SERVER['REQUEST_URI'] ?? '/')));
    if (GlassTheme::previewOn()) {
        $html = '<div class="lg-preview-chip" role="status">' . te('glass.chip.on')
            . ' <a href="/glass/preview?off=1&amp;back=' . $back . '">' . te('glass.chip.turn_off') . '</a></div>';
    } elseif (Auth::isSuperAdmin()) {
        $html = '<div class="lg-preview-chip" role="status" style="position:fixed;left:50%;bottom:14px;transform:translateX(-50%);z-index:80;'
            . 'padding:8px 14px;border-radius:999px;background:#111827;color:#fff;font:600 13px/1.3 system-ui,sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.25)">'
            . te('glass.chip.offer')
            . ' <a style="color:#93c5fd" href="/glass/preview?on=1&amp;back=' . $back . '">' . te('glass.chip.turn_on') . '</a></div>';
    } else {
        return $payload;
    }
    $payload['floating'] = (string)($payload['floating'] ?? '') . $html;
    return $payload;
});

// Включить / выключить образец у себя (cookie в этом браузере).
ModuleManager::registerRoute('/glass/preview', [
    'module' => 'glass',
    'methods' => ['GET'],
    'handler' => static function (): void {
        GlassTheme::setPreview(!empty($_GET['on']));
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'preview' => GlassTheme::previewOn(), 'active' => GlassTheme::active()]);
        }
        header('Location: ' . GlassTheme::backPath((string)($_GET['back'] ?? '/')), true, 302);
        exit;
    },
]);

// Страница «Оформление» — только директор.
ModuleManager::registerRoute('/glass', [
    'module' => 'glass',
    'methods' => ['GET', 'POST'],
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/glass/pages/settings.php');
    },
]);
