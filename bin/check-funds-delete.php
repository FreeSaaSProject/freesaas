#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Fund deletion events: `funds.delete.check` veto (direct call, core.bulk.check_item bridge used by the edit
 * screen and bulk delete, bulk run) and the `funds.deleted` payload after a delete.
 * Other subscribers of both events are muted for the run (EventBus::without); throwaway funds are removed
 * even on failure.
 * Exit: 0 ok, 1 fail; SKIP if funds is off.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('funds') || !class_exists('FundsRepository', false) || !Database::tableExists('base_funds')) {
    echo "SKIP funds disabled\n";
    exit(0);
}

$pdo = Database::pdo();
$created = [];
$cleanup = static function () use (&$created, $pdo): void {
    try {
        if ($created !== []) {
            $ph = implode(',', array_fill(0, count($created), '?'));
            $pdo->prepare("DELETE FROM base_funds WHERE ID IN ($ph)")->execute(array_values($created));
        }
    } catch (Throwable $e) {
        echo 'WARN cleanup: ' . $e->getMessage() . "\n";
    }
};

try {
    EventBus::without(['funds.delete.check', 'funds.deleted'], static function () use ($assert, &$created): void {
        $veto = '';
        $checked = [];
        $deleted = [];
        EventBus::on('funds.delete.check', static function ($p) use (&$veto, &$checked) {
            $checked[] = $p['ids'] ?? null;
            if ($veto !== '' && is_array($p) && ($p['error'] ?? '') === '') {
                $p['error'] = $veto;
            }
            return $p;
        });
        EventBus::on('funds.deleted', static function ($p) use (&$deleted) {
            $deleted[] = $p;
            return $p;
        });

        $mk = static function (string $name) use (&$created): int {
            $id = FundsRepository::create(FundsRepository::dataFromPost(['name' => $name, 'pid' => 0, 'type' => 2]));
            $created[] = $id;
            return $id;
        };
        $f1 = $mk('zz del chk 1');
        $f2 = $mk('zz del chk 2');
        $f3 = $mk('zz del chk 3');

        // Veto.
        $veto = 'zz blocked by a dependent module';
        $assert(FundsRepository::deleteBlockReason([$f1]) === $veto, 'check: subscriber error is returned');
        $assert($checked[0] === [$f1], 'check: payload ids[]');
        $threw = '';
        try {
            FundsRepository::deleteByIds([$f1, $f2]);
        } catch (RuntimeException $e) {
            $threw = $e->getMessage();
        }
        $assert($threw === $veto, 'deleteByIds: veto throws with the reason');
        $assert(FundsRepository::find($f1) !== null && FundsRepository::find($f2) !== null, 'deleteByIds: vetoed funds stay');
        $assert(BulkActions::checkItem('funds', 'delete', $f1) === $veto, 'core.bulk.check_item: veto reaches edit screen / bulk');
        $def = BulkActions::actionDef('funds', 'delete');
        $assert($def !== null, 'bulk: funds/delete action registered');
        $r = $def !== null ? ($def['run'])([$f1], []) : [];
        $assert((int)($r['done'] ?? -1) === 0 && ($r['error'] ?? '') === $veto, 'bulk run: veto → done 0 + error');
        $assert($deleted === [], 'veto: no funds.deleted');

        // Allowed.
        $veto = '';
        $assert(FundsRepository::deleteBlockReason([$f1]) === '', 'check: no subscriber error → allowed');
        $assert(BulkActions::checkItem('funds', 'delete', $f1) === '', 'core.bulk.check_item: allowed');
        $n = FundsRepository::deleteByIds([$f2, $f1, $f1, 0]);
        $assert($n === 2, 'deleteByIds: deletes unique ids');
        $assert(FundsRepository::find($f1) === null && FundsRepository::find($f2) === null, 'deleteByIds: rows gone');
        $assert(count($deleted) === 1, 'funds.deleted: emitted once per call');
        $ev = $deleted[0] ?? [];
        $ids = (array)($ev['ids'] ?? []);
        sort($ids);
        $exp = [$f1, $f2];
        sort($exp);
        $assert($ids === $exp, 'funds.deleted: ids[]');
        $names = array_map(static fn($row) => (string)($row['name'] ?? ''), (array)($ev['funds'] ?? []));
        sort($names);
        $assert($names === ['zz del chk 1', 'zz del chk 2'], 'funds.deleted: funds[] rows as before the delete');
        $assert(($ev['context'] ?? '') === 'code', 'funds.deleted: context code');

        $r = $def !== null ? ($def['run'])([$f3], []) : [];
        $assert((int)($r['done'] ?? 0) === 1, 'bulk run: allowed → done 1');
        $assert(count($deleted) === 2 && ($deleted[1]['context'] ?? '') === 'ui' && ($deleted[1]['ids'] ?? []) === [$f3], 'funds.deleted: bulk context ui');

        $assert(FundsRepository::deleteByIds([$f3]) === 0 && count($deleted) === 2, 'missing fund: nothing deleted, no event');
    });
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
}

echo $failed === 0 ? "check-funds-delete: OK\n" : "check-funds-delete: FAILED ($failed)\n";
exit($failed === 0 ? 0 : 1);
