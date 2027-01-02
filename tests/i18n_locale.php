<?php
declare(strict_types=1);

require_once __DIR__ . '/assert.php';

return [
    'ru plural one/few/many' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('ru');
        unit_eq(I18n::pluralCategory(1), 'one');
        unit_eq(I18n::pluralCategory(2), 'few');
        unit_eq(I18n::pluralCategory(5), 'many');
        unit_eq(I18n::pluralCategory(21), 'one');
        unit_eq(I18n::pluralCategory(11), 'many');
        unit_eq(I18n::pluralCategory(1.5), 'other');
        I18n::setLocale($prev);
    },
    'en plural one/other' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('en');
        unit_eq(I18n::pluralCategory(1), 'one');
        unit_eq(I18n::pluralCategory(2), 'other');
        unit_eq(I18n::pluralCategory(0), 'other');
        I18n::setLocale($prev);
    },
    'zh plural other' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('zh');
        unit_eq(I18n::pluralCategory(1), 'other');
        unit_eq(I18n::pluralCategory(5), 'other');
        I18n::setLocale($prev);
    },
    'choice uses catalog forms' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('ru');
        $one = I18n::choice('updates.advisor.stale.title', 1);
        $few = I18n::choice('updates.advisor.stale.title', 3);
        $many = I18n::choice('updates.advisor.stale.title', 5);
        unit_true(str_contains($one, '1 день'), $one);
        unit_true(str_contains($few, '3 дня'), $few);
        unit_true(str_contains($many, '5 дней'), $many);
        I18n::setLocale('en');
        unit_true(str_contains(I18n::choice('updates.advisor.stale.title', 1), '1 day'));
        unit_true(str_contains(I18n::choice('updates.advisor.stale.title', 2), '2 days'));
        I18n::setLocale($prev);
    },
    'ru number uses comma decimal' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('ru');
        unit_eq(I18n::number(1234.5, 1), '1 234,5');
        unit_eq(I18n::number(-12.3, 1), '-12,3');
        I18n::setLocale($prev);
    },
    'en number uses comma thousands' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('en');
        unit_eq(I18n::number(1234.5, 1), '1,234.5');
        I18n::setLocale($prev);
    },
    'money appends currency symbol' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('ru');
        $s = I18n::money(10, 2);
        unit_true(str_starts_with($s, '10,00 '), $s);
        unit_true(str_contains($s, I18n::currencySymbol()), $s);
        I18n::setLocale($prev);
    },
    'money_signed_html uses locale number' => static function (): void {
        $prev = I18n::locale();
        I18n::setLocale('ru');
        $html = money_signed_html(1234.5, 1, false);
        unit_true(str_contains($html, '1 234,50'), $html);
        I18n::setLocale($prev);
    },
];
