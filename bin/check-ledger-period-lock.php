#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * RM-11: period lock requires zero recon delta; locked period blocks DPS write/transfer;
 * unlock allows revision restore.
 * Exit: 0 ok, 1 fail; SKIP if ledger off / schema not migrated / no superadmin.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('ledger')
    || !class_exists('PeriodLockGuard', false)
    || !Database::tableExists('base_account_reconciliations')
    || !Database::columnExists('base_account_reconciliations', 'PERIOD_LOCKED')
    || !Database::tableExists('base_ledger_move_revisions')
) {
    echo "SKIP ledger disabled or period-lock schema not migrated\n";
    exit(0);
}

$pdo = Database::pdo();
$uid = (int)$pdo->query(
    "SELECT u.id FROM base_users u JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
     WHERE s.SUPERADMIN_ACCESS > 0 AND u.enabled = '1' ORDER BY u.id LIMIT 1"
)->fetchColumn();
if ($uid < 1) {
    echo "SKIP no enabled superadmin\n";
    exit(0);
}

$created = [
    'accounts' => [],
    'types' => [],
    'moves' => [],
    'recons' => [],
];
$cleanup = static function () use (&$created, $pdo): void {
    try {
        if ($created['recons'] !== []) {
            $ph = implode(',', array_fill(0, count($created['recons']), '?'));
            $pdo->prepare("DELETE FROM base_account_reconciliations WHERE ID IN ($ph)")
                ->execute($created['recons']);
        }
    } catch (Throwable $e) {
        echo 'WARN cleanup recons: ' . $e->getMessage() . "\n";
    }
    try {
        if ($created['moves'] !== []) {
            $ph = implode(',', array_fill(0, count($created['moves']), '?'));
            $pdo->prepare("DELETE FROM base_ledger_move_revisions WHERE ID_MOVE IN ($ph)")
                ->execute($created['moves']);
            $pdo->prepare("DELETE FROM base_account_moves WHERE ID IN ($ph)")
                ->execute($created['moves']);
        }
    } catch (Throwable $e) {
        echo 'WARN cleanup moves: ' . $e->getMessage() . "\n";
    }
    try {
        AccountMoveTypesRepository::deleteByIds($created['types']);
    } catch (Throwable $e) {
        echo 'WARN cleanup types: ' . $e->getMessage() . "\n";
    }
    try {
        foreach ($created['accounts'] as $aid) {
            if (Database::tableExists('base_account_user_acl')) {
                $pdo->prepare('DELETE FROM base_account_user_acl WHERE ID_ACCOUNT = ?')->execute([(int)$aid]);
            }
        }
        LedgerAccountsRepository::deleteByIds($created['accounts']);
    } catch (Throwable $e) {
        echo 'WARN cleanup accounts: ' . $e->getMessage() . "\n";
    }
};

try {
    Auth::runAs($uid, static function () use ($assert, &$created, $pdo): void {
        $accountA = LedgerAccountsRepository::create(LedgerAccountsRepository::dataFromPost([
            'name' => 'zz plock A', 'enabled' => 1,
        ]));
        $accountB = LedgerAccountsRepository::create(LedgerAccountsRepository::dataFromPost([
            'name' => 'zz plock B', 'enabled' => 1,
        ]));
        $created['accounts'][] = $accountA;
        $created['accounts'][] = $accountB;

        $folder = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz plock folder', 'direction' => 0, 'odds_type' => 1, 'enabled' => 1,
        ]));
        $created['types'][] = $folder;
        $typeIn = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz plock in', 'direction' => 1, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
        ]));
        $typeXfer = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz plock xfer', 'direction' => -1, 'odds_type' => 1, 'enabled' => 1,
            'linked_enabled' => 1,
        ]));
        $created['types'][] = $typeIn;
        $created['types'][] = $typeXfer;

        $pastDt = (mktime(12, 0, 0) ?: time()) - 86400 * 3;
        $moveId = LedgerMovesRepository::create([
            'account_id' => $accountA,
            'type_id' => $typeIn,
            'direction' => 1,
            'summ' => 100.0,
            'descr' => 'zz plock seed',
            'dt' => $pastDt,
            'dt_create' => time(),
            'user_create' => Auth::userId(),
            'unconfirmed' => 0,
            'payment_id' => 0,
            'supplier_id' => 0,
            'user_payment' => 0,
            'fund_movement_id' => 0,
            'linked_id' => 0,
            'account_to' => 0,
        ]);
        $created['moves'][] = $moveId;

        $sysBal = LedgerMovesRepository::accountBalance($accountA);
        $reconBad = LedgerReconciliationsRepository::create(
            $accountA,
            $sysBal + 50.0,
            Auth::userId(),
            $pastDt,
            $sysBal
        );
        $created['recons'][] = $reconBad;

        $refused = false;
        try {
            LedgerReconciliationsRepository::setPeriodLocked($reconBad, true, Auth::userId());
        } catch (InvalidArgumentException $e) {
            $refused = true;
            $assert(
                str_contains($e->getMessage(), t('ledger.period_lock.err.delta'))
                    || str_contains($e->getMessage(), 'delta')
                    || str_contains($e->getMessage(), 'нулев')
                    || str_contains($e->getMessage(), 'zero'),
                'lock refused when delta≠0'
            );
        }
        if (!$refused) {
            $assert(false, 'lock refused when delta≠0');
        }

        LedgerReconciliationsRepository::updateBank($reconBad, $accountA, $sysBal, false);
        // updateBank may refresh system on today only; force balances equal via SQL for past recon
        $pdo->prepare(
            'UPDATE base_account_reconciliations SET BANK_BALANCE = ?, SYSTEM_BALANCE = ? WHERE ID = ?'
        )->execute([$sysBal, $sysBal, $reconBad]);

        LedgerReconciliationsRepository::setPeriodLocked($reconBad, true, Auth::userId());
        $row = LedgerReconciliationsRepository::find($reconBad);
        $assert(!empty($row['period_locked']), 'lock ok when delta=0');

        $writeBlocked = false;
        try {
            LedgerMovesRepository::create([
                'account_id' => $accountA,
                'type_id' => $typeIn,
                'direction' => 1,
                'summ' => 10.0,
                'descr' => 'zz plock blocked',
                'dt' => $pastDt,
                'dt_create' => time(),
                'user_create' => Auth::userId(),
                'unconfirmed' => 0,
                'payment_id' => 0,
                'supplier_id' => 0,
                'user_payment' => 0,
                'fund_movement_id' => 0,
                'linked_id' => 0,
                'account_to' => 0,
            ]);
        } catch (InvalidArgumentException $e) {
            $writeBlocked = true;
        }
        $assert($writeBlocked, 'create DPS in locked period refused');

        $bypassId = 0;
        try {
            $bypassId = (int)PeriodLockGuard::runBypass(static function () use ($accountA, $typeIn, $pastDt): int {
                return LedgerMovesRepository::create([
                    'account_id' => $accountA,
                    'type_id' => $typeIn,
                    'direction' => 1,
                    'summ' => 11.0,
                    'descr' => 'zz plock bank bypass',
                    'dt' => $pastDt,
                    'dt_create' => time(),
                    'user_create' => Auth::userId(),
                    'unconfirmed' => 0,
                    'payment_id' => 0,
                    'supplier_id' => 0,
                    'user_payment' => 0,
                    'fund_movement_id' => 0,
                    'linked_id' => 0,
                    'account_to' => 0,
                ]);
            });
        } catch (Throwable $e) {
            $bypassId = 0;
        }
        if ($bypassId > 0) {
            $created['moves'][] = $bypassId;
        }
        $assert($bypassId > 0, 'bank bypass can create DPS in locked period');

        $xferBlocked = false;
        try {
            $pair = LedgerMovesRepository::createTransfer(
                $typeXfer,
                $accountA,
                $accountB,
                5.0,
                $pastDt,
                'zz plock xfer'
            );
            $created['moves'][] = (int)$pair['from_id'];
            $created['moves'][] = (int)$pair['to_id'];
        } catch (InvalidArgumentException $e) {
            $xferBlocked = true;
        }
        $assert($xferBlocked, 'transfer with locked side refused');

        // Update existing move while locked → refuse; first unlock for revision test
        $updateBlocked = false;
        try {
            $cur = LedgerMovesRepository::find($moveId);
            $assert($cur !== null, 'seed move exists');
            LedgerMovesRepository::update($moveId, array_merge($cur ?? [], [
                'descr' => 'zz plock try update',
                'summ' => 100.0,
                'account_id' => $accountA,
                'type_id' => $typeIn,
                'direction' => 1,
                'dt' => $pastDt,
                'unconfirmed' => 0,
                'payment_id' => 0,
                'supplier_id' => 0,
                'user_payment' => 0,
                'fund_movement_id' => 0,
            ]));
        } catch (InvalidArgumentException $e) {
            $updateBlocked = true;
        }
        $assert($updateBlocked, 'update DPS in locked period refused');

        LedgerReconciliationsRepository::setPeriodLocked($reconBad, false, Auth::userId());
        $row = LedgerReconciliationsRepository::find($reconBad);
        $assert(empty($row['period_locked']), 'unlock ok');

        $before = LedgerMovesRepository::find($moveId);
        LedgerMovesRepository::update($moveId, array_merge($before ?? [], [
            'descr' => 'zz plock changed',
            'summ' => 100.0,
            'account_id' => $accountA,
            'type_id' => $typeIn,
            'direction' => 1,
            'dt' => $pastDt,
            'unconfirmed' => 0,
            'payment_id' => 0,
            'supplier_id' => 0,
            'user_payment' => 0,
            'fund_movement_id' => 0,
            'splits' => [],
        ]));
        $revs = LedgerMoveRevisionsRepository::listForMove($moveId, 5);
        $assert($revs !== [], 'revision recorded on update');
        $revId = (int)($revs[0]['id'] ?? 0);
        $assert($revId > 0, 'revision id');

        LedgerMoveRevisionsRepository::restore($revId);
        $after = LedgerMovesRepository::find($moveId);
        $assert(
            $after !== null && (string)($after['descr'] ?? '') === 'zz plock seed',
            'rollback revision restores snapshot descr'
        );

        // Non-superadmin without account ACL: direct create refused, system auto-DPS allowed (open period).
        $staffUid = (int)$pdo->query(
            "SELECT u.id FROM base_users u LEFT JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
             WHERE (s.SUPERADMIN_ACCESS IS NULL OR s.SUPERADMIN_ACCESS = 0) AND u.enabled = '1'
             ORDER BY u.id LIMIT 1"
        )->fetchColumn();
        if ($staffUid > 0) {
            Auth::runAs($staffUid, static function () use ($assert, &$created, $accountA, $typeIn, $pastDt): void {
                $directRefused = false;
                try {
                    LedgerMovesRepository::create([
                        'account_id' => $accountA,
                        'type_id' => $typeIn,
                        'direction' => 1,
                        'summ' => 15.0,
                        'descr' => 'zz acl direct',
                        'dt' => $pastDt,
                        'dt_create' => time(),
                        'user_create' => Auth::userId(),
                        'unconfirmed' => 0,
                        'payment_id' => 0,
                        'supplier_id' => 0,
                        'user_payment' => 0,
                        'fund_movement_id' => 0,
                        'linked_id' => 0,
                        'account_to' => 0,
                    ]);
                } catch (InvalidArgumentException $e) {
                    $directRefused = true;
                }
                $assert($directRefused, 'non-ACL staff direct create refused');

                $sysId = LedgerAccountAcl::runSystem(static function () use ($accountA, $typeIn, $pastDt): int {
                    return LedgerMovesRepository::create([
                        'account_id' => $accountA,
                        'type_id' => $typeIn,
                        'direction' => 1,
                        'summ' => 15.0,
                        'descr' => 'zz acl system auto-dps',
                        'dt' => $pastDt,
                        'dt_create' => time(),
                        'user_create' => Auth::userId(),
                        'unconfirmed' => 0,
                        'payment_id' => 0,
                        'supplier_id' => 0,
                        'user_payment' => 0,
                        'fund_movement_id' => 0,
                        'linked_id' => 0,
                        'account_to' => 0,
                    ]);
                });
                $created['moves'][] = $sysId;
                $assert($sysId > 0, 'non-ACL staff system auto-DPS allowed in open period');

                $listed = LedgerMovesRepository::list(['account_id' => $accountA, 'limit' => 20]);
                $leaked = false;
                foreach ($listed['items'] as $it) {
                    if ((int)($it['account_id'] ?? 0) === $accountA) {
                        $leaked = true;
                        break;
                    }
                }
                $assert(!$leaked && (int)$listed['total'] === 0, 'non-ACL staff list hides other-account DPS');
            });
        }
    });
} catch (Throwable $e) {
    echo 'FAIL exception: ' . $e->getMessage() . "\n";
    $failed++;
} finally {
    $cleanup();
}

exit($failed > 0 ? 1 : 0);
