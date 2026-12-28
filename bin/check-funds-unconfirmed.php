#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Funds ignore unconfirmed DPS (`base_account_moves.UNCONFIRMED = 1`), consistently with `budget`:
 * accrual base (types + all_income modes), auto CAPUSE of a mapped expense DPS, overdraft assessment and
 * the expense backfill do not see them; confirming makes them count.
 * Throwaway fixtures (ledger account, move types, funds, rule, type map), removed even on failure.
 * Exit: 0 ok, 1 fail; SKIP if funds/ledger are off, the schema is not migrated or no superadmin exists.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('funds') || !ModuleManager::isEnabled('ledger')
    || !class_exists('FundAccrualRunner', false) || !class_exists('LedgerMovesRepository', false)
    || !FundRulesRepository::tableReady() || !FundTypeMapRepository::tableReady()
    || !Database::columnExists('base_account_moves', 'UNCONFIRMED')
) {
    echo "SKIP funds/ledger disabled or schema not migrated\n";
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

$created = ['accounts' => [], 'types' => [], 'funds' => [], 'moves' => [], 'rules' => [], 'map' => []];
$cleanup = static function () use (&$created, $pdo): void {
    $steps = [
        static function () use (&$created, $pdo): void {
            foreach ($created['funds'] as $fid) {
                $pdo->prepare('DELETE FROM base_fund_movements WHERE ID_FUND = ?')->execute([(int)$fid]);
            }
        },
        static function () use (&$created, $pdo): void {
            if ($created['moves'] !== []) {
                $ph = implode(',', array_fill(0, count($created['moves']), '?'));
                $pdo->prepare("DELETE FROM base_account_moves WHERE ID IN ($ph)")->execute($created['moves']);
            }
        },
        static function () use (&$created): void {
            FundRulesRepository::deleteByIds($created['rules']);
        },
        static function () use (&$created): void {
            foreach ($created['types'] as $tid) {
                FundTypeMapRepository::delete(0, (int)$tid);
            }
            FundTypeMapRepository::flush();
        },
        static function () use (&$created): void {
            FundsRepository::deleteByIds(array_reverse($created['funds']));
        },
        static function () use (&$created): void {
            AccountMoveTypesRepository::deleteByIds($created['types']);
        },
        static function () use (&$created): void {
            LedgerAccountsRepository::deleteByIds($created['accounts']);
        },
    ];
    foreach ($steps as $step) {
        try {
            $step();
        } catch (Throwable $e) {
            echo 'WARN cleanup: ' . $e->getMessage() . "\n";
        }
    }
};

try {
    Auth::runAs($uid, static function () use ($assert, &$created, $pdo): void {
        $accountId = LedgerAccountsRepository::create(LedgerAccountsRepository::dataFromPost([
            'name' => 'zz unconf chk', 'enabled' => 1,
        ]));
        $created['accounts'][] = $accountId;
        $folder = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz unconf folder', 'direction' => 0, 'odds_type' => 1, 'enabled' => 1,
        ]));
        $created['types'][] = $folder;
        $inType = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz unconf income', 'direction' => 1, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
        ]));
        $outType = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz unconf expense', 'direction' => -1, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
        ]));
        $created['types'][] = $inType;
        $created['types'][] = $outType;
        $group = FundsRepository::create(FundsRepository::dataFromPost(['name' => 'zz unconf group', 'pid' => 0, 'type' => 2]));
        $fund = FundsRepository::create(FundsRepository::dataFromPost(['name' => 'zz unconf fund', 'pid' => $group, 'type' => 2]));
        array_push($created['funds'], $group, $fund);
        $map = FundTypeMapRepository::save($outType, $fund, true);
        $created['map'][] = $map['id'];
        FundTypeMapRepository::flush();

        $weekTs = (int)strtotime('monday this week -14 days 00:00:00');
        $win = ['from' => $weekTs, 'to' => $weekTs + 7 * 86400];
        $dtIn = date('Y-m-d H:i', $weekTs + 2 * 86400 + 12 * 3600);
        $dtOut = date('Y-m-d H:i', $weekTs + 3 * 86400 + 12 * 3600);
        $post = static function (int $typeId, int $dir, string $summ, string $dt, int $unconfirmed) use ($accountId): array {
            $p = [
                'account_id' => $accountId, 'type_id' => $typeId, 'direction' => $dir,
                'summ' => $summ, 'dt' => $dt, 'descr' => 'zz unconf',
            ];
            if ($unconfirmed > 0) {
                $p['unconfirmed'] = 1;
            }
            return $p;
        };
        $mk = static function (array $p) use (&$created): int {
            $id = LedgerMovesRepository::create(LedgerMovesRepository::dataFromPost($p));
            $created['moves'][] = $id;
            return $id;
        };
        /** Confirm through the regular edit path (dataFromPost without the flag + update → ledger.moves.saved). */
        $confirm = static function (int $id, array $p): void {
            unset($p['unconfirmed']);
            LedgerMovesRepository::update($id, LedgerMovesRepository::dataFromPost($p, LedgerMovesRepository::find($id)));
        };
        $rule = static function (string $mode) use ($fund, $inType, &$created): int {
            $in = [
                'fund_id' => $fund, 'name' => 'zz unconf rule ' . $mode, 'kind' => 'percent', 'percent' => 10,
                'period' => 'week', 'base_mode' => $mode, 'enabled' => 1,
            ];
            if ($mode === 'types') {
                $in['base_types'] = [$inType];
            }
            $id = FundRulesRepository::create(FundRulesRepository::dataFromInput($in));
            $created['rules'][] = $id;
            return $id;
        };
        $typesRule = FundRulesRepository::find($rule('types')) ?: [];
        $allRule = FundRulesRepository::find($rule('all_income')) ?: [];
        $base = static function (array $r) use ($weekTs): float {
            return FundAccrualRunner::baseAmount($r, $weekTs, $weekTs + 7 * 86400);
        };
        $allBefore = $base($allRule);

        // ---- accrual base ------------------------------------------------------------------------
        $inConfirmed = $mk($post($inType, 1, '1000', $dtIn, 0));
        $inUnconf = $mk($post($inType, 1, '500', $dtIn, 1));
        $assert(abs($base($typesRule) - 1000.0) < 0.005, 'base types: unconfirmed income (500) is ignored');
        $assert(abs($base($allRule) - $allBefore - 1000.0) < 0.005, 'base all_income: unconfirmed income is ignored');
        $r = FundAccrualRunner::run($win + ['rule_id' => (int)$typesRule['id']]);
        $assert($r['created'] === 1 && abs(FundMovementsRepository::fundBalance($fund) - 100.0) < 0.005,
            'accrual: 10% of confirmed 1000 = 100');
        $confirm($inUnconf, $post($inType, 1, '500', $dtIn, 0));
        $assert(abs($base($typesRule) - 1500.0) < 0.005 && abs($base($allRule) - $allBefore - 1500.0) < 0.005,
            'base: confirmed income counts (types and all_income)');
        $r = FundAccrualRunner::run($win + ['rule_id' => (int)$typesRule['id']]);
        $assert($r['updated'] === 1 && abs(FundMovementsRepository::fundBalance($fund) - 150.0) < 0.005,
            'accrual: re-run after confirm → 150, no duplicate');
        $assert($inConfirmed > 0, 'sanity: confirmed income created');

        // ---- fund-linked expense (auto CAPUSE) ---------------------------------------------------
        $outUnconf = $mk($post($outType, -1, '60', $dtOut, 1));
        $row = LedgerMovesRepository::find($outUnconf) ?: [];
        $assert((int)($row['fund_movement_id'] ?? -1) === 0 && abs(FundMovementsRepository::fundBalance($fund) - 150.0) < 0.005,
            'expense: unconfirmed DPS posts no CAPUSE, balance stays 150');
        $assert(FundsOverdraft::assess([
            'account_id' => $accountId, 'type_id' => $outType, 'direction' => -1, 'summ' => 9999.0, 'dt' => time(), 'unconfirmed' => 1,
        ]) === null, 'overdraft: unconfirmed expense is not assessed');
        $assert(FundsOverdraft::assess([
            'account_id' => $accountId, 'type_id' => $outType, 'direction' => -1, 'summ' => 9999.0, 'dt' => time(),
        ]) !== null, 'overdraft: confirmed expense is assessed');
        $bf = FundExpenseBackfill::run(['dry_run' => true, 'type_id' => $outType]);
        $assert((int)($bf['candidates'] ?? -1) === 0, 'backfill: unconfirmed expense is not a candidate');
        $confirm($outUnconf, $post($outType, -1, '60', $dtOut, 0));
        $row = LedgerMovesRepository::find($outUnconf) ?: [];
        $assert((int)($row['fund_movement_id'] ?? 0) > 0 && abs(FundMovementsRepository::fundBalance($fund) - 90.0) < 0.005,
            'expense: confirming posts the CAPUSE, balance 150 − 60 = 90');

        // Un-confirming through the edit form withdraws the auto CAPUSE again.
        LedgerMovesRepository::update($outUnconf, LedgerMovesRepository::dataFromPost(
            $post($outType, -1, '60', $dtOut, 1),
            LedgerMovesRepository::find($outUnconf)
        ));
        $row = LedgerMovesRepository::find($outUnconf) ?: [];
        $assert((int)($row['fund_movement_id'] ?? -1) === 0 && abs(FundMovementsRepository::fundBalance($fund) - 150.0) < 0.005,
            'expense: back to unconfirmed removes the auto CAPUSE');

        // Bulk confirm emits ledger.moves.saved per changed move → CAPUSE posts without backfill.
        $assert(LedgerMovesRepository::setUnconfirmedByIds([$outUnconf], 0) === 1, 'bulk confirm: one DPS updated');
        $row = LedgerMovesRepository::find($outUnconf) ?: [];
        $assert((int)($row['fund_movement_id'] ?? 0) > 0 && abs(FundMovementsRepository::fundBalance($fund) - 90.0) < 0.005,
            'bulk confirm: CAPUSE posted by the event, balance 90');
        $assert(LedgerMovesRepository::setUnconfirmedByIds([$outUnconf], 0) === 0, 'bulk confirm: already confirmed → no rows, no event');
        $bf = FundExpenseBackfill::run(['dry_run' => true, 'type_id' => $outType]);
        $assert((int)($bf['candidates'] ?? -1) === 0, 'backfill: nothing left to post after bulk confirm');
    });
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
}

echo $failed === 0 ? "check-funds-unconfirmed: OK\n" : "check-funds-unconfirmed: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
