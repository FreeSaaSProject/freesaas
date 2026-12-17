<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Оформление «Liquid Glass»: режим (выключено / образец / для всех) и подключение файлов.
 * Ядро FreeSaaS не правится — стили ложатся поверх core.css через Assets.
 */
final class GlassTheme
{
    public const COOKIE = 'fs_glass';
    public const MODES = ['off', 'preview', 'on'];

    /** off — выключено; preview — только у тех, кто включил образец; on — у всех. */
    public static function mode(): string
    {
        $m = (string)Config::get('glass', 'mode', 'preview');
        return in_array($m, self::MODES, true) ? $m : 'preview';
    }

    public static function setMode(string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('mode');
        }
        Config::set('glass', 'mode', $mode);
    }

    public static function previewOn(): bool
    {
        return ($_COOKIE[self::COOKIE] ?? '') === '1';
    }

    public static function setPreview(bool $on): void
    {
        setcookie(self::COOKIE, $on ? '1' : '', [
            'expires' => $on ? time() + 365 * 86400 : time() - 3600,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $on ? '1' : '';
    }

    /** «Ночная» OLED-тема выбрана в этом браузере (cookie ставит glass.js по кнопке в переключателе темы). */
    public static function nightOn(): bool
    {
        return ($_COOKIE['fs_glass_night'] ?? '') === '1';
    }

    public static function active(): bool
    {
        $m = self::mode();
        return $m === 'on' || ($m === 'preview' && self::previewOn());
    }

    public static function url(string $file): string
    {
        $file = ltrim($file, '/');
        return '/modules/glass/assets/' . $file . '?v=' . (int)@filemtime(base_path('modules/glass/assets/' . $file));
    }

    /** Теги для отдельного окна звонка чата (страница без оформления FreeSaaS). */
    public static function callHead(): string
    {
        if (!self::active()) {
            return '';
        }
        return '  <link rel="stylesheet" href="' . e(self::url('css/glass-call.css')) . '">' . "\n"
            . (self::nightOn() ? '  <link rel="stylesheet" href="' . e(self::url('css/glass-night.css')) . '">' . "\n" : '')
            . '  <script src="' . e(self::url('js/glass-icons.js')) . '" defer></script>' . "\n"
            . '  <script src="' . e(self::url('js/glass.js')) . '" defer></script>';
    }

    /** Безопасный адрес возврата: только путь на этом же сайте. */
    public static function backPath(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) || $raw === '' || $raw[0] !== '/' || strpos($raw, '//') === 0 || strpos($raw, '\\') !== false) {
            return '/';
        }
        return $raw;
    }
}
