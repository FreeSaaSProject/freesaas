<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require_once __DIR__ . '/lib/CascadeRunner.php';
require_once __DIR__ . '/lib/CascadeProvider.php';

Assets::register('cascades', ['js' => ['steps.js'], 'css' => ['steps.css']]);
ModuleManager::registerRoute('/cascades', [
    'module' => 'cascades',
    'methods' => ['GET', 'POST'],
    'permission' => 'cascades.use',
    'handler' => static function (): void {
        require __DIR__ . '/pages/cascades.php';
    },
]);

Cron::register('cascades.tick', [
    'module' => 'cascades',
    'label' => 'cascades.cas.title',
    'every' => 1,
    'handler' => static function (): array {
        return CascadeProvider::available() ? CascadeRunner::tick() : [];
    },
]);
Cron::register('cascades.cleanup', [
    'module' => 'cascades',
    'label' => 'cascades.cas.log_title',
    'every' => 1440,
    'handler' => static function (): array {
        return ['deleted' => CascadeRunner::cleanup()];
    },
]);
