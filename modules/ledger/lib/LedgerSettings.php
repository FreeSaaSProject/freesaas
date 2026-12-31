<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Optional blocks on the move card. Both stay on until a director turns them off. */
final class LedgerSettings
{
    public static function splitsEnabled(): bool
    {
        return (string)Config::get('ledger', 'splits_enabled', '1') !== '0';
    }

    public static function accrualEnabled(): bool
    {
        return (string)Config::get('ledger', 'accrual_enabled', '1') !== '0';
    }

    public static function directionsEnabled(): bool
    {
        return (string)Config::get('ledger', 'directions_enabled', '1') !== '0';
    }

    /** @return array{splits_enabled:int,accrual_enabled:int,directions_enabled:int} */
    public static function values(): array
    {
        return [
            'splits_enabled' => self::splitsEnabled() ? 1 : 0,
            'accrual_enabled' => self::accrualEnabled() ? 1 : 0,
            'directions_enabled' => self::directionsEnabled() ? 1 : 0,
        ];
    }

    /**
     * Live moves that still carry split lines, a multi-month accrual, or a P&L direction.
     *
     * @return array{splits:int,accrual:int,directions:int}
     */
    public static function usage(): array
    {
        $splits = 0;
        $accrual = 0;
        $directions = 0;
        if (Database::tableExists('base_account_moves')) {
            if (Database::columnExists('base_account_moves', 'IS_SPLIT')) {
                $splits = (int)Database::pdo()->query(
                    'SELECT COUNT(*) FROM base_account_moves WHERE DELETED = 0 AND IS_SPLIT = 1'
                )->fetchColumn();
            }
            if (Database::columnExists('base_account_moves', 'ACCRUAL_MONTHS')) {
                $accrual = (int)Database::pdo()->query(
                    'SELECT COUNT(*) FROM base_account_moves WHERE DELETED = 0 AND ACCRUAL_MONTHS > 1'
                )->fetchColumn();
            }
            if (Database::columnExists('base_account_moves', 'ID_PROCEDURE_TYPE')) {
                $directions = (int)Database::pdo()->query(
                    'SELECT COUNT(*) FROM base_account_moves WHERE DELETED = 0 AND ID_PROCEDURE_TYPE > 0'
                )->fetchColumn();
            }
        }
        return ['splits' => $splits, 'accrual' => $accrual, 'directions' => $directions];
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        $usage = self::usage();
        $wantSplits = array_key_exists('splits_enabled', $in)
            ? (!empty($in['splits_enabled']) && (string)$in['splits_enabled'] !== '0')
            : self::splitsEnabled();
        $wantAccrual = array_key_exists('accrual_enabled', $in)
            ? (!empty($in['accrual_enabled']) && (string)$in['accrual_enabled'] !== '0')
            : self::accrualEnabled();
        $wantDirections = array_key_exists('directions_enabled', $in)
            ? (!empty($in['directions_enabled']) && (string)$in['directions_enabled'] !== '0')
            : self::directionsEnabled();
        if (!$wantSplits && $usage['splits'] > 0) {
            throw new InvalidArgumentException(t('ledger.settings.err.splits_in_use', ['n' => $usage['splits']]));
        }
        if (!$wantAccrual && $usage['accrual'] > 0) {
            throw new InvalidArgumentException(t('ledger.settings.err.accrual_in_use', ['n' => $usage['accrual']]));
        }
        if (array_key_exists('splits_enabled', $in)) {
            Config::set('ledger', 'splits_enabled', $wantSplits ? '1' : '0');
        }
        if (array_key_exists('accrual_enabled', $in)) {
            Config::set('ledger', 'accrual_enabled', $wantAccrual ? '1' : '0');
        }
        if (array_key_exists('directions_enabled', $in)) {
            Config::set('ledger', 'directions_enabled', $wantDirections ? '1' : '0');
        }
    }
}
