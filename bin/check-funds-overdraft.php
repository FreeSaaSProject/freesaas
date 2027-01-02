#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Fund overdraft policy: `overdraft_mode` allow|warn|block and the `funds.overdraft` event
 * (phases preview / validate / posted), driven through the same ledger paths the UI and bank import use.
 * Creates throwaway fixtures (ledger account, move types, debit fund, type map) and removes them even on failure.
 * Exit: 0 ok, 1 fail; SKIP if funds/ledger are off or no superadmin exists.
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
    || !class_exists('FundsOverdraft', false) || !class_exists('LedgerMovesRepository', false)
) {
    echo "SKIP funds/ledger disabled\n";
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

// In-memory config override (Config::$data) + EventBus listener list; both restored in finally.
$cfgProp = new ReflectionProperty(Config::class, 'data');
$cfgProp->setAccessible(true);
$cfgBackup = $cfgProp->getValue();
$setMode = static function (string $mode) use ($cfgProp): void {
    $data = $cfgProp->getValue();
    $data['funds']['overdraft_mode'] = $mode;
    $cfgProp->setValue(null, $data);
};
$busProp = new ReflectionProperty(EventBus::class, 'listeners');
$busProp->setAccessible(true);
$busBackup = $busProp->getValue();
$iniPath = Config::modulesDir() . '/funds.ini';
$iniBackup = is_file($iniPath) ? (string)file_get_contents($iniPath) : null;

$created = ['accounts' => [], 'types' => [], 'funds' => [], 'moves' => [], 'map' => []];
$leafId = 0;
$cleanup = static function () use (&$created, &$leafId, $pdo, $cfgProp, $cfgBackup, $busProp, $busBackup, $iniPath, $iniBackup): void {
    $steps = [
        static function () use ($busProp, $busBackup): void {
            $busProp->setValue(null, $busBackup);
        },
        static function () use ($cfgProp, $cfgBackup): void {
            $cfgProp->setValue(null, $cfgBackup);
        },
        static function () use ($iniPath, $iniBackup): void {
            if ($iniBackup === null) {
                if (is_file($iniPath)) {
                    @unlink($iniPath);
                }
            } elseif (is_file($iniPath) && (string)file_get_contents($iniPath) !== $iniBackup) {
                file_put_contents($iniPath, $iniBackup);
            }
        },
        static function () use (&$created, $pdo): void {
            if ($created['moves'] !== []) {
                $ph = implode(',', array_fill(0, count($created['moves']), '?'));
                $pdo->prepare("DELETE FROM base_account_moves WHERE ID IN ($ph)")->execute($created['moves']);
            }
        },
        static function () use (&$created, $pdo): void {
            foreach ($created['funds'] as $fid) {
                $pdo->prepare('DELETE FROM base_fund_movements WHERE ID_FUND = ?')->execute([(int)$fid]);
            }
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

/** Records every funds.overdraft payload; optional per-phase reaction. */
$events = [];
$reaction = null;
$listener = static function ($payload) use (&$events, &$reaction) {
    if (!is_array($payload)) {
        return $payload;
    }
    $events[] = $payload;
    if (is_callable($reaction)) {
        $payload = $reaction($payload);
    }
    return $payload;
};
$recorded = [];
$recListener = static function ($payload) use (&$recorded) {
    $recorded[] = $payload;
    return $payload;
};
$phases = static function (string $phase) use (&$events): array {
    return array_values(array_filter($events, static function (array $e) use ($phase): bool {
        return ($e['phase'] ?? '') === $phase;
    }));
};

try {
    $scenario = static function () use (
        $assert, $setMode, $listener, $recListener, &$events, &$reaction, &$recorded, $phases, &$created, &$leafId, $pdo
    ): void {
        $accountId = LedgerAccountsRepository::create(LedgerAccountsRepository::dataFromPost([
            'name' => 'zz ovd chk', 'enabled' => 1,
        ]));
        $created['accounts'][] = $accountId;
        $folder = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz ovd folder', 'direction' => 0, 'odds_type' => 1, 'enabled' => 1,
        ]));
        $created['types'][] = $folder;
        $expType = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz ovd expense', 'direction' => -1, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
        ]));
        $plainType = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz ovd unmapped', 'direction' => -1, 'odds_type' => 1, 'enabled' => 1, 'pid' => $folder,
        ]));
        // fund_enabled: the DPS form accepts a manual fund_movement_id for this type.
        $linkType = AccountMoveTypesRepository::create(AccountMoveTypesRepository::dataFromPost([
            'name' => 'zz ovd linkable', 'direction' => -1, 'odds_type' => 1, 'enabled' => 1, 'fund_enabled' => 1, 'pid' => $folder,
        ]));
        $created['types'][] = $expType;
        $created['types'][] = $plainType;
        $created['types'][] = $linkType;
        $groupId = FundsRepository::create(FundsRepository::dataFromPost(['name' => 'zz ovd group', 'pid' => 0, 'type' => 2]));
        $created['funds'][] = $groupId;
        $leafId = FundsRepository::create(FundsRepository::dataFromPost(['name' => 'zz ovd leaf', 'pid' => $groupId, 'type' => 2]));
        $created['funds'][] = $leafId;
        FundTypeMapRepository::save($expType, $leafId, true);
        FundTypeMapRepository::save($linkType, $leafId, true);
        FundTypeMapRepository::flush();

        $seed = static function (float $amount) use ($leafId): void {
            FundMovementsRepository::quiet(static function () use ($leafId, $amount): void {
                FundMovementsRepository::create([
                    'fund_id' => $leafId, 'type_id' => FundMovementsRepository::TYPE_ACCRUE, 'direction' => 1,
                    'summ' => $amount, 'summ_out_cap' => 0.0, 'summ_out_fund' => 0.0, 'summ_out_infl' => 0.0,
                    'summ_out_destroy' => 0.0, 'name' => 'zz ovd seed', 'descr' => '', 'dt_amort_start' => time() - 3600,
                    'amort_months' => 0, 'dt_create' => time(), 'user_create' => Auth::userId(), 'src' => 0,
                ]);
            });
        };
        /** Wipe DPS + fund movements of the fixture fund and seed a fresh balance. */
        $reset = static function (float $balance) use (&$created, $pdo, $leafId, $seed): void {
            if ($created['moves'] !== []) {
                $ph = implode(',', array_fill(0, count($created['moves']), '?'));
                $pdo->prepare("DELETE FROM base_account_moves WHERE ID IN ($ph)")->execute($created['moves']);
                $created['moves'] = [];
            }
            $pdo->prepare('DELETE FROM base_fund_movements WHERE ID_FUND = ?')->execute([$leafId]);
            $seed($balance);
        };
        $post = static function (float $summ, array $extra = []) use ($accountId, $expType): array {
            return $extra + [
                'account_id' => $accountId, 'type_id' => $expType, 'direction' => -1,
                'summ' => number_format($summ, 2, '.', ''), 'descr' => 'zz ovd dps',
            ];
        };
        /** Form path: dataFromPost (runs ledger.moves.validate) then create. @return int|string id or error text */
        $save = static function (array $p, ?int $editId = null) use (&$created) {
            try {
                if ($editId === null) {
                    $id = LedgerMovesRepository::create(LedgerMovesRepository::dataFromPost($p));
                } else {
                    $row = LedgerMovesRepository::find($editId);
                    LedgerMovesRepository::update($editId, LedgerMovesRepository::dataFromPost($p, $row));
                    $id = $editId;
                }
                if (!in_array($id, $created['moves'], true)) {
                    $created['moves'][] = $id;
                }
                return $id;
            } catch (InvalidArgumentException $e) {
                return $e->getMessage();
            }
        };
        $preview = static function (float $summ, int $moveId = 0) use ($accountId, $expType): array {
            $existing = $moveId > 0 ? LedgerMovesRepository::find($moveId) : null;
            $out = EventBus::emit('ledger.moves.preview', [
                'id' => $moveId, 'existing' => $existing, 'type' => AccountMoveTypesRepository::find($expType),
                'data' => ['account_id' => $accountId, 'type_id' => $expType, 'direction' => -1, 'summ' => $summ, 'dt' => time()],
                'html' => [], 'warnings' => [],
            ]);
            return ['html' => implode('', (array)$out['html']), 'warnings' => (array)$out['warnings']];
        };
        $fundBalance = static function () use ($leafId): float {
            return round(FundMovementsRepository::fundBalance($leafId), 2);
        };

        EventBus::on('funds.overdraft', $listener);
        EventBus::on('funds.movement.recorded', $recListener);

        // ---- setting parsing -------------------------------------------------------------------------
        $setMode('bogus');
        $assert(FundsOverdraft::mode() === 'allow', 'mode: unknown value falls back to allow');
        $setMode('');
        $assert(FundsOverdraft::mode() === 'allow', 'mode: empty value falls back to allow');
        $bad = FundsAgentOps::settingsSave(['overdraft_mode' => 'nope']);
        $assert(empty($bad['ok']) && (int)$bad['http'] === 400, 'settings save: unknown mode → 400');
        $setMode('warn');
        $got = FundsAgentOps::settingsGet();
        $assert(!empty($got['ok']) && ($got['settings']['overdraft_mode'] ?? '') === 'warn', 'settings get reports current mode');

        // ---- allow: no behaviour change -------------------------------------------------------------
        $setMode('allow');
        $reset(100.0);
        $events = [];
        $recorded = [];
        $pv = $preview(500.0);
        $assert($pv['html'] === '' && $pv['warnings'] === [], 'allow: preview adds no lines and no warnings');
        $assert(count($phases('preview')) === 1 && $phases('preview')[0]['mode'] === 'allow'
            && abs($phases('preview')[0]['shortfall'] - 400.0) < 0.001 && abs($phases('preview')[0]['balance'] - 100.0) < 0.001,
            'allow: preview event carries balance 100 / shortfall 400');
        $id = $save($post(500.0));
        $assert(is_int($id), 'allow: overdrawing DPS saves without error');
        $assert($phases('validate') !== [] && $phases('validate')[0]['mode'] === 'allow', 'allow: validate event published, no error');
        $assert(abs($fundBalance() - (-400.0)) < 0.001, 'allow: fund went to -400');
        $posted = $phases('posted');
        $assert(count($posted) === 1, 'allow: posted emitted exactly once (' . count($posted) . ')');
        if (count($posted) === 1) {
            $p = $posted[0];
            $assert(abs($p['shortfall'] - 400.0) < 0.001 && abs($p['balance'] - (-400.0)) < 0.001
                && (int)$p['fund_id'] === $leafId && (int)$p['dps_id'] === (int)$id && !$p['handled'],
                'posted payload: fund, dps_id, shortfall 400, balance -400');
            $assert((int)$p['move']['type_id'] === $expType && (int)$p['move']['direction'] === -1
                && abs($p['move']['summ'] - 500.0) < 0.001 && (int)$p['move']['account_id'] === $accountId,
                'posted payload: move{account,type,direction,summ}');
        }
        $assert(count($recorded) === 1 && (int)$recorded[0]['src'] === FundMovementsRepository::SRC_DPS,
            'allow: funds.movement.recorded still emitted once for the auto CAPUSE');
        // Re-saving the same DPS must not announce an overdraft again.
        $events = [];
        $save($post(500.0, ['descr' => 'zz ovd edited']), (int)$id);
        $assert($phases('posted') === [] && $phases('validate') === [], 'allow: re-save of an unchanged overdrawn DPS emits nothing');

        // ---- covered expense: no validate/posted ----------------------------------------------------
        $reset(1000.0);
        $events = [];
        $id = $save($post(200.0));
        $assert(is_int($id) && $phases('validate') === [] && $phases('posted') === [], 'covered DPS: no validate/posted events');

        // ---- warn -------------------------------------------------------------------------------------
        $setMode('warn');
        $reset(100.0);
        $events = [];
        $pv = $preview(500.0);
        $assert(strpos($pv['html'], 'ledger-preview-line') !== false && strpos($pv['html'], 'zz ovd leaf') !== false
            && strpos($pv['html'], FundMovementsRepository::fmt(100.0)) !== false, 'warn: preview shows the fund balance line');
        $assert(count($pv['warnings']) === 1 && strpos($pv['html'], 'is-blocking') === false, 'warn: shortfall warning, not blocking');
        $pvOk = $preview(50.0);
        $assert(strpos($pvOk['html'], 'zz ovd leaf') !== false && $pvOk['warnings'] === [], 'warn: covered amount shows balance, no warning');
        $id = $save($post(500.0));
        $assert(is_int($id), 'warn: overdrawing DPS still saves');
        $assert(count($phases('posted')) === 1, 'warn: posted emitted once');

        // ---- block ------------------------------------------------------------------------------------
        $setMode('block');
        $reset(100.0);
        $events = [];
        $pv = $preview(500.0);
        $assert(strpos($pv['html'], 'is-blocking') !== false, 'block: preview marks the shortfall as blocking');
        $res = $save($post(500.0));
        $assert(is_string($res) && $res !== '', 'block: overdrawing DPS is rejected with an error');
        $assert($pdo->query("SELECT COUNT(*) FROM base_account_moves WHERE DESCR = 'zz ovd dps' AND DELETED = 0")->fetchColumn() == 0,
            'block: nothing was saved');
        $v = $phases('validate');
        $assert(count($v) === 1 && abs($v[0]['shortfall'] - 400.0) < 0.001 && $v[0]['mode'] === 'block' && (int)$v[0]['dps_id'] === 0,
            'block: validate event published with shortfall 400, dps_id 0');
        $assert($phases('posted') === [] && abs($fundBalance() - 100.0) < 0.001, 'block: no posted, fund untouched');
        $res = $save($post(80.0));
        $assert(is_int($res), 'block: covered DPS saves');

        // Subscriber handles the shortfall → block is lifted.
        $reset(100.0);
        $events = [];
        $reaction = static function (array $p): array {
            if ($p['phase'] === 'validate' || $p['phase'] === 'preview') {
                $p['handled'] = true;
                $p['lines'][] = 'zz donors <b>cover</b> ' . $p['shortfall'];
            }
            return $p;
        };
        $pv = $preview(500.0);
        $assert(strpos($pv['html'], 'is-blocking') === false && strpos($pv['html'], '&lt;b&gt;cover&lt;/b&gt;') !== false,
            'block+handled: preview not blocking, subscriber line escaped and shown');
        $res = $save($post(500.0));
        $assert(is_int($res), 'block+handled: handled=true clears the block');
        $assert(count($phases('posted')) === 1 && abs($phases('posted')[0]['shortfall'] - 400.0) < 0.001, 'block+handled: posted still published');
        $reaction = null;

        // Subscriber veto works in any mode.
        $setMode('allow');
        $reset(100.0);
        $reaction = static function (array $p): array {
            if ($p['phase'] === 'validate') {
                $p['error'] = 'zz veto';
            }
            return $p;
        };
        $res = $save($post(500.0));
        $assert($res === 'zz veto', 'allow + subscriber error: veto rejects the DPS');
        $reaction = null;
        // handled has no effect when the mode does not block.
        $setMode('warn');
        $reaction = static function (array $p): array {
            $p['handled'] = true;
            return $p;
        };
        $res = $save($post(500.0));
        $assert(is_int($res), 'warn + handled: saves');
        $reaction = null;

        // ---- edits in block mode ---------------------------------------------------------------------
        $setMode('allow');
        $reset(100.0);
        $id = $save($post(150.0)); // overdrawn by 50 (allowed)
        $setMode('block');
        $events = [];
        $res = $save($post(150.0, ['descr' => 'zz ovd renamed']), (int)$id);
        $assert($res === $id, 'block: re-saving an already overdrawn DPS without a higher amount is allowed');
        $res = $save($post(120.0), (int)$id);
        $assert($res === $id && $phases('posted') === [], 'block: lowering the amount is allowed, no posted');
        $res = $save($post(300.0), (int)$id);
        $assert(is_string($res), 'block: raising the amount of an overdrawn DPS is rejected');
        $v = $phases('validate');
        $assert($v !== [] && abs(end($v)['shortfall'] - 200.0) < 0.001 && (int)end($v)['dps_id'] === (int)$id,
            'block: edit validate event: shortfall 200 (balance 100 without own CAPUSE), dps_id = edited DPS');

        // ---- bank-import path: repository create bypasses validate -----------------------------------
        $setMode('block');
        $reset(100.0);
        $events = [];
        $recorded = [];
        $dpsId = LedgerMovesRepository::create([
            'account_id' => $accountId, 'type_id' => $expType, 'direction' => -1, 'summ' => 300.0,
            'descr' => 'zz ovd bank', 'dt' => time(), 'dt_create' => time(), 'user_create' => Auth::userId(),
            'unconfirmed' => 0, 'payment_id' => 0, 'supplier_id' => 0, 'user_payment' => 0,
            'fund_movement_id' => 0, 'source_id' => 0, 'linked_id' => 0, 'account_to' => 0,
        ]);
        $created['moves'][] = $dpsId;
        $assert($phases('validate') === [], 'bank path: validate is bypassed, nothing blocked in block mode');
        $posted = $phases('posted');
        $assert(count($posted) === 1 && abs($posted[0]['shortfall'] - 200.0) < 0.001 && abs($posted[0]['balance'] - (-200.0)) < 0.001
            && (int)$posted[0]['dps_id'] === $dpsId && $posted[0]['mode'] === 'block',
            'bank path: posted emitted once with shortfall 200');
        $assert(count($recorded) === 1, 'bank path: funds.movement.recorded unchanged (once)');
        // A fund that is already negative: shortfall is capped at the move amount.
        $events = [];
        $dps2 = LedgerMovesRepository::create([
            'account_id' => $accountId, 'type_id' => $expType, 'direction' => -1, 'summ' => 50.0,
            'descr' => 'zz ovd bank 2', 'dt' => time(), 'dt_create' => time(), 'user_create' => Auth::userId(),
            'unconfirmed' => 0, 'payment_id' => 0, 'supplier_id' => 0, 'user_payment' => 0,
            'fund_movement_id' => 0, 'source_id' => 0, 'linked_id' => 0, 'account_to' => 0,
        ]);
        $created['moves'][] = $dps2;
        $posted = $phases('posted');
        $assert(count($posted) === 1 && abs($posted[0]['shortfall'] - 50.0) < 0.001, 'posted on an already negative fund: shortfall = move amount');

        // Batch writers (backfill) are quiet: no posted.
        $reset(10.0);
        $events = [];
        FundMovementsRepository::quiet(static function () use ($accountId, $expType, &$created): void {
            $created['moves'][] = LedgerMovesRepository::create([
                'account_id' => $accountId, 'type_id' => $expType, 'direction' => -1, 'summ' => 90.0,
                'descr' => 'zz ovd batch', 'dt' => time(), 'dt_create' => time(), 'user_create' => Auth::userId(),
                'unconfirmed' => 0, 'payment_id' => 0, 'supplier_id' => 0, 'user_payment' => 0,
                'fund_movement_id' => 0, 'source_id' => 0, 'linked_id' => 0, 'account_to' => 0,
            ]);
        });
        $assert($phases('posted') === [], 'quiet batch writer: posted is not emitted');

        // ---- out of scope moves ----------------------------------------------------------------------
        $setMode('block');
        $reset(0.0);
        $events = [];
        $res = $save($post(500.0, ['type_id' => $plainType]));
        $assert(is_int($res) && $events === [], 'unmapped type: no events, saves in block mode');
        $res = $save($post(500.0, ['direction' => 1]));
        $assert(is_int($res) && $events === [], 'income DPS: no events');
        $pv = $preview(10.0);
        $assert($pv['html'] !== '', 'sanity: mapped type still previews');
        // Manual fund link wins over the auto CAPUSE → the move is not part of the policy.
        $manualFm = 0;
        FundMovementsRepository::quiet(static function () use (&$manualFm, $leafId): void {
            $manualFm = FundMovementsRepository::create([
                'fund_id' => $leafId, 'type_id' => FundMovementsRepository::TYPE_CAPUSE, 'direction' => -1,
                'summ' => 5.0, 'summ_out_cap' => 5.0, 'summ_out_fund' => 0.0, 'summ_out_infl' => 0.0,
                'summ_out_destroy' => 0.0, 'name' => 'zz ovd manual', 'descr' => '', 'dt_amort_start' => time(),
                'amort_months' => 0, 'dt_create' => time(), 'user_create' => Auth::userId(), 'src' => 0,
            ]);
        });
        $events = [];
        $res = $save($post(900.0, ['type_id' => $linkType, 'fund_movement_id' => $manualFm]));
        $assert(is_int($res) && $events === [], 'manual fund link: no overdraft events, not blocked');
        $assert(is_int($res) && (int)(LedgerMovesRepository::find($res)['fund_movement_id'] ?? 0) === $manualFm,
            'manual fund link: the DPS keeps the manual movement (no auto CAPUSE)');

        // ---- settings persistence (cfg/modules/funds.ini is restored in cleanup) ---------------------
        $r = FundsAgentOps::settingsSave(['overdraft_mode' => 'warn']);
        $assert(!empty($r['ok']) && FundsOverdraft::mode() === 'warn'
            && ($r['settings']['overdraft_mode'] ?? '') === 'warn', 'settings save: warn persisted and applied');
        $assert(is_file(Config::modulesDir() . '/funds.ini')
            && preg_match('/overdraft_mode\s*=\s*"?warn"?/', (string)file_get_contents(Config::modulesDir() . '/funds.ini')) === 1,
            'settings save: written to cfg/modules/funds.ini');
    };
    // funds alone: only the recorders registered above listen; other subscribers' policies (e.g. covering a
    // shortfall from other funds) would change what is asserted.
    EventBus::without(['funds.overdraft', 'funds.movement.recorded'], static function () use ($uid, $scenario): void {
        Auth::runAs($uid, $scenario);
    });
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
}

foreach (['funds'] as $mid) {
    $v = ModuleValidator::validate($mid);
    $assert(empty($v['errors']), "module validate $mid: no errors");
}
$manifest = json_decode((string)file_get_contents(base_path('modules/funds/module.json')), true);
$assert(in_array('funds.overdraft', (array)($manifest['hooks']['publish'] ?? []), true), 'module.json hooks.publish lists funds.overdraft');
$assert(in_array('ledger.moves.preview', (array)($manifest['hooks']['subscribe'] ?? []), true), 'module.json hooks.subscribe lists ledger.moves.preview');

echo $failed === 0 ? "check-funds-overdraft: OK\n" : "check-funds-overdraft: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
