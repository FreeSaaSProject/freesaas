<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Новогоднее оформление поверх Liquid Glass (с 05.12.2026).
 *
 * Компания: директор выбирает тему на странице «Оформление» (/glass) — cfg/modules/glass.ini:
 *   ny       = off | frost | …   (тема для всех)
 *   ny_until = 2027-01-15        (после этой даты тема выключается сама)
 * Сотрудник у себя (cookie в этом браузере, кнопка-снежинка внизу меню):
 *   fs_glass_ny   = '' (как у компании) | off | <тема>
 *   fs_glass_snow = 0 — без снега
 * Личный выбор действует, только пока новогоднее оформление включено у компании.
 * Посмотреть тему у себя при выключенной у компании — cookie fs_glass_ny_try (до закрытия браузера),
 * ставится ссылкой /glass?ny_try=<тема>, снимается ?ny_try=off.
 * Файлы: assets/css/glass-ny.css (общее), glass-ny-<тема>.css, assets/js/glass-ny.js, assets/img/ny/<тема>/.
 */
final class GlassNewYear
{
    public const COOKIE = 'fs_glass_ny';
    public const SNOW_COOKIE = 'fs_glass_snow';
    public const TRY_COOKIE = 'fs_glass_ny_try';
    public const DEFAULT_UNTIL = '2027-01-15';

    /** Готовые темы: ключ → название. Новые темы добавлять сюда и файлом glass-ny-<ключ>.css. */
    public const THEMES = [
        'frost' => 'Морозное стекло',
        'classic' => 'Классическое Рождество',
        'gold' => 'Золотая ночь',
    ];

    /** Тема компании (off, если не выбрана или неизвестна). */
    public static function company(): string
    {
        $t = (string)Config::get('glass', 'ny', 'off');
        return isset(self::THEMES[$t]) ? $t : 'off';
    }

    /** Дата автоотключения, ГГГГ-ММ-ДД. */
    public static function until(): string
    {
        $d = (string)Config::get('glass', 'ny_until', self::DEFAULT_UNTIL);
        return self::validDate($d) ? $d : self::DEFAULT_UNTIL;
    }

    public static function expired(): bool
    {
        return date('Y-m-d') > self::until();
    }

    /** Включено ли у компании прямо сейчас (выбрана тема и дата не прошла). */
    public static function companyActive(): bool
    {
        return self::company() !== 'off' && !self::expired();
    }

    public static function setCompany(string $theme, string $until): void
    {
        if ($theme !== 'off' && !isset(self::THEMES[$theme])) {
            throw new InvalidArgumentException('ny');
        }
        if (!self::validDate($until)) {
            throw new InvalidArgumentException('ny_until');
        }
        Config::set('glass', 'ny', $theme);
        Config::set('glass', 'ny_until', $until);
    }

    /** Личный выбор в этом браузере: '' — как у компании, off — выключено у себя, иначе тема. */
    public static function personal(): string
    {
        $v = (string)($_COOKIE[self::COOKIE] ?? '');
        return ($v === 'off' || isset(self::THEMES[$v])) ? $v : '';
    }

    /**
     * Просмотр темы у себя, пока у компании она выключена (кнопка «Посмотреть у себя» на /glass).
     * Cookie fs_glass_ny_try без срока — до закрытия браузера; при включённой у компании теме не действует.
     */
    public static function tryTheme(): string
    {
        $v = (string)($_COOKIE[self::TRY_COOKIE] ?? '');
        return isset(self::THEMES[$v]) ? $v : '';
    }

    public static function setTry(string $theme): void
    {
        $on = isset(self::THEMES[$theme]);
        setcookie(self::TRY_COOKIE, $on ? $theme : '', [
            'expires' => $on ? 0 : time() - 3600,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
            'httponly' => false, // кнопка-снежинка (glass-ny.js) может закончить просмотр сама
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::TRY_COOKIE] = $on ? $theme : '';
    }

    /** Тема для текущего запроса ('' — без новогоднего оформления). */
    public static function current(): string
    {
        if (!GlassTheme::active()) {
            return '';
        }
        if (!self::companyActive()) {
            return self::tryTheme();
        }
        $p = self::personal();
        if ($p === 'off') {
            return '';
        }
        return $p !== '' ? $p : self::company();
    }

    /** Нужны ли скрипт и кнопка-снежинка: тема включена у компании или идёт просмотр у себя. */
    public static function enabled(): bool
    {
        return GlassTheme::active() && (self::companyActive() || self::tryTheme() !== '');
    }

    public static function snowOn(): bool
    {
        return ($_COOKIE[self::SNOW_COOKIE] ?? '') !== '0';
    }

    /** CSS-файлы темы (относительно assets/css) — подключаются до glass-night.css. */
    public static function cssFiles(): array
    {
        $t = self::current();
        return $t === '' ? [] : ['glass-ny.css', 'glass-ny-' . $t . '.css'];
    }

    /**
     * Скрипт glass-ny.js (снег и кнопка-снежинка). Кнопка нужна и тогда, когда сотрудник
     * выключил тему у себя, — иначе её не вернуть. Поэтому скрипт подключается при включённом
     * у компании оформлении, а не только при активной теме.
     */
    public static function jsFiles(): array
    {
        return self::enabled() ? ['glass-ny.js'] : [];
    }

    /** Настройки для glass-ny.js — в разметку страницы (только после входа). Вызывается из bootstrap.php. */
    public static function boot(): void
    {
        EventBus::on('core.layout.gate', static function ($payload) {
            if (!is_array($payload) || !Auth::check() || !self::enabled()) {
                return $payload;
            }
            $cfg = [
                // trying — просмотр у себя при выключенной у компании теме: меню снежинки другое.
                'trying' => !self::companyActive(),
                'company' => self::companyActive() ? self::company() : 'off',
                'mine' => self::personal(),
                'current' => self::current(),
                'snow' => self::snowOn(),
                'until' => self::until(),
                'themes' => self::THEMES,
                'img' => '/modules/glass/assets/img/ny/',
            ];
            $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $payload['floating'] = (string)($payload['floating'] ?? '')
                . '<script type="application/json" id="lg-ny-cfg">' . $json . '</script>';
            return $payload;
        });
    }

    private static function validDate(string $d): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
}
