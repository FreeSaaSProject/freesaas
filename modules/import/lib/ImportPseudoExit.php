<?php
declare(strict_types=1);

require_once __DIR__ . '/ImportExtensions.php';

/**
 * Leaving the `pseudonymized` data mode: purge the analytics-only rows, verify a clean state, then flip the mode.
 *
 * Pseudonymized data cannot become real data (no reverse map exists) and a re-import from the MIS would double
 * every visit (plain external ids vs. tokens), so the only way back is to delete what the mode created and load
 * again in `identified` mode. The MIS stays the source of truth: nothing is lost.
 *
 * What is purged (children first, `order` ascending):
 * - rows of the ordinary tables that ImportApply created in the mode (id map `PSEUDO=1`: procedures, ledger moves,
 *   staff, clients) and their dependants (restores, splits, revisions);
 * - client-keyed tables that other modules declare through EventBus `import.pseudo.purge.targets`
 *   (`where` selects rows that belong to pseudonymized clients; `clients_sql` is provided in the payload);
 * - tables named in `[import] purge_extra_tables = table:column,…` (the director's own list);
 * - the import journal of pseudonymized batches and their id-map rows (services keep theirs: catalogue data).
 * A table whose rows are ALL garbage is TRUNCATEd (clean table, AUTO_INCREMENT reset); otherwise rows are deleted in
 * chunks. Tables with a `client_id`-style column that nobody declared and that still hold rows block the exit.
 */
final class ImportPseudoExit
{
    public const JOB_TYPE = 'import.pseudo_exit';
    private const CHUNK = 5000;

    public static function clientsSql(): string
    {
        return "SELECT id FROM base_clients WHERE tel LIKE '" . Pseudonymizer::PREFIX . "%'";
    }

    /**
     * @return list<array{table:string,where:string,label:string,order:int,truncate:bool}>
     */
    public static function targets(): array
    {
        $map = static function (array $entities): string {
            return "SELECT LOCAL_ID FROM base_import_id_map WHERE PSEUDO = 1 AND ENTITY IN ('" . implode("','", $entities) . "')";
        };
        $t = static fn (string $table, string $where, int $order, bool $truncate = true): array => [
            'table' => $table, 'where' => $where, 'label' => $table, 'order' => $order, 'truncate' => $truncate,
        ];
        $list = [
            $t('base_procedure_restores', 'ID_PROCEDURE IN (' . $map(['procedure']) . ')', 40),
            $t('base_procedures', 'ID IN (' . $map(['procedure']) . ')', 50),
            $t('base_account_move_splits', 'ID_MOVE IN (' . $map(['cash_move', 'refund']) . ')', 40),
            $t('base_ledger_move_revisions', 'ID_MOVE IN (' . $map(['cash_move', 'refund']) . ')', 40),
            $t('base_account_moves', 'ID IN (' . $map(['cash_move', 'refund']) . ')', 50),
            $t('base_users', 'id IN (' . $map(['staff']) . ')', 50, false),
            $t('base_clients', "tel LIKE '" . Pseudonymizer::PREFIX . "%'", 90),
            $t('base_import_batch_items', 'ID_BATCH IN (SELECT ID FROM base_import_batches WHERE PSEUDO = 1)', 95),
            $t('base_import_batches', 'PSEUDO = 1', 96),
            $t('base_import_id_map', 'PSEUDO = 1', 99),
        ];

        $ext = [];
        foreach (ImportExtensions::purgeTargets($map) as [$table, $where, $order]) {
            $ext[$table] = count($list);
            $list[] = $t($table, $where, $order);
        }

        $payload = EventBus::emit('import.pseudo.purge.targets', ['clients_sql' => self::clientsSql(), 'targets' => []]);
        foreach (is_array($payload['targets'] ?? null) ? $payload['targets'] : [] as $x) {
            if (!is_array($x) || !preg_match('/^base_[a-z0-9_]+$/', (string)($x['table'] ?? '')) || trim((string)($x['where'] ?? '')) === '') {
                continue;
            }
            $table = (string)$x['table'];
            if (isset($ext[$table])) {
                $i = $ext[$table];
                $list[$i]['where'] = '(' . $list[$i]['where'] . ') OR (' . (string)$x['where'] . ')';
                $list[$i]['order'] = min($list[$i]['order'], (int)($x['order'] ?? 60));
                $list[$i]['truncate'] = $list[$i]['truncate'] && ($x['truncate'] ?? true) !== false;
                continue;
            }
            $list[] = $t($table, (string)$x['where'], (int)($x['order'] ?? 60), ($x['truncate'] ?? true) !== false);
        }
        foreach (self::extraTables() as [$table, $col]) {
            $list[] = $t($table, '`' . $col . '` IN (' . self::clientsSql() . ')', 60);
        }

        usort($list, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return $list;
    }

    /** @return list<array{0:string,1:string}> table, column from `[import] purge_extra_tables` */
    public static function extraTables(): array
    {
        $out = [];
        foreach (explode(',', (string)Config::get('import', 'purge_extra_tables', '')) as $pair) {
            $bits = explode(':', trim($pair));
            if (count($bits) === 2 && preg_match('/^base_[a-z0-9_]+$/', $bits[0]) && preg_match('/^[A-Za-z0-9_]+$/', $bits[1])) {
                $out[] = [$bits[0], $bits[1]];
            }
        }
        return $out;
    }

    /**
     * Tables with a `client_id`-style column that nobody declared and that hold rows referencing pseudonymized clients.
     *
     * @param list<array{table:string}> $targets
     * @return list<array{table:string,column:string,rows:int}>
     */
    public static function unregistered(array $targets): array
    {
        $known = [];
        foreach ($targets as $x) {
            $known[$x['table']] = true;
        }
        $pdo = Database::pdo();
        $st = $pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'base\\_%'
               AND LOWER(COLUMN_NAME) IN ('client_id','id_client')"
        );
        $out = [];
        foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $r) {
            $table = (string)$r['TABLE_NAME'];
            $col = (string)$r['COLUMN_NAME'];
            if (isset($known[$table]) || str_starts_with($table, 'base_import_') || !preg_match('/^base_[a-z0-9_]+$/i', $table)) {
                continue;
            }
            $n = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}` WHERE `{$col}` IN (" . self::clientsSql() . ')')->fetchColumn();
            if ($n > 0) {
                $out[] = ['table' => $table, 'column' => $col, 'rows' => $n];
            }
        }
        return $out;
    }

    /**
     * Read-only preview of the purge.
     *
     * @return array{mode:string,tables:list<array<string,mixed>>,unregistered:list<array<string,mixed>>,garbage_rows:int,can_exit:bool,blockers:list<string>}
     */
    public static function plan(): array
    {
        $pdo = Database::pdo();
        $tables = [];
        $garbage = 0;
        $targets = self::targets();
        foreach ($targets as $x) {
            if (!Database::tableExists($x['table'])) {
                continue;
            }
            $all = (int)$pdo->query("SELECT COUNT(*) FROM `{$x['table']}`")->fetchColumn();
            $bad = (int)$pdo->query("SELECT COUNT(*) FROM `{$x['table']}` WHERE {$x['where']}")->fetchColumn();
            if ($bad === 0) {
                continue;
            }
            $garbage += $bad;
            $tables[] = [
                'table' => $x['table'],
                'rows' => $bad,
                'total' => $all,
                'method' => ($x['truncate'] && $bad === $all) ? 'truncate' : 'delete',
            ];
        }
        $unreg = self::unregistered($targets);
        $blockers = [];
        foreach ($unreg as $u) {
            $blockers[] = $u['table'] . '.' . $u['column'] . ' (' . $u['rows'] . ')';
        }
        return [
            'mode' => ImportDataMode::mode(),
            'tables' => $tables,
            'unregistered' => $unreg,
            'garbage_rows' => $garbage,
            'can_exit' => $unreg === [],
            'blockers' => $blockers,
        ];
    }

    /**
     * One crumb of the purge: work until the deadline, resumable through `$state['step']`.
     *
     * @param array{step?:int,purged?:array<string,int>} $state
     * @return array{done:bool,state:array<string,mixed>,error?:string,message:string}
     */
    public static function tick(array $state, float $seconds): array
    {
        if (!ImportDataMode::isPseudonymized() && (int)($state['step'] ?? 0) === 0) {
            return ['done' => true, 'state' => $state, 'message' => 'already identified'];
        }
        $deadline = microtime(true) + max(2.0, $seconds);
        $pdo = Database::pdo();
        $targets = self::targets();
        if ((int)($state['step'] ?? 0) === 0) {
            $unreg = self::unregistered($targets);
            if ($unreg !== []) {
                return [
                    'done' => false,
                    'state' => $state,
                    'error' => 'unregistered_client_tables',
                    'message' => implode(', ', array_map(static fn (array $u): string => $u['table'] . '.' . $u['column'], $unreg)),
                ];
            }
        }
        $step = (int)($state['step'] ?? 0);
        $purged = is_array($state['purged'] ?? null) ? $state['purged'] : [];
        while ($step < count($targets)) {
            $x = $targets[$step];
            if (!Database::tableExists($x['table'])) {
                $step++;
                continue;
            }
            $all = (int)$pdo->query("SELECT COUNT(*) FROM `{$x['table']}`")->fetchColumn();
            $bad = (int)$pdo->query("SELECT COUNT(*) FROM `{$x['table']}` WHERE {$x['where']}")->fetchColumn();
            if ($bad === 0) {
                $step++;
                continue;
            }
            if ($x['truncate'] && $bad === $all) {
                try {
                    $pdo->exec("TRUNCATE TABLE `{$x['table']}`");
                    $purged[$x['table']] = ($purged[$x['table']] ?? 0) + $bad;
                    $step++;
                    continue;
                } catch (Throwable $e) {
                    // foreign keys etc.: fall through to chunked DELETE
                }
            }
            do {
                $st = $pdo->prepare("DELETE FROM `{$x['table']}` WHERE {$x['where']} LIMIT " . self::CHUNK);
                $st->execute();
                $n = $st->rowCount();
                $purged[$x['table']] = ($purged[$x['table']] ?? 0) + $n;
            } while ($n > 0 && microtime(true) < $deadline);
            if ($n > 0) {
                return ['done' => false, 'state' => ['step' => $step, 'purged' => $purged], 'message' => 'purging ' . $x['table']];
            }
            $step++;
            if (microtime(true) >= $deadline) {
                return ['done' => false, 'state' => ['step' => $step, 'purged' => $purged], 'message' => 'purging'];
            }
        }

        // Verify a clean state, then flip.
        $left = ImportDataMode::pseudoClients();
        $leftMap = Database::columnExists('base_import_id_map', 'PSEUDO')
            ? (int)$pdo->query('SELECT COUNT(*) FROM base_import_id_map WHERE PSEUDO = 1')->fetchColumn()
            : 0;
        if ($left > 0 || $leftMap > 0) {
            return [
                'done' => false,
                'state' => ['step' => 0, 'purged' => $purged],
                'error' => 'not_clean',
                'message' => 'clients=' . $left . ' id_map=' . $leftMap,
            ];
        }
        ImportDataMode::markIdentified();
        return ['done' => true, 'state' => ['step' => $step, 'purged' => $purged], 'message' => 'identified'];
    }

    /** Blocking run for CLI / agent / tests. @return array{ok:bool,purged:array<string,int>,error?:string,message?:string} */
    public static function runToEnd(float $tickSeconds = 60.0): array
    {
        $state = ['step' => 0, 'purged' => []];
        for ($i = 0; $i < 10000; $i++) {
            $r = self::tick($state, $tickSeconds);
            if (!empty($r['error'])) {
                return ['ok' => false, 'purged' => (array)($r['state']['purged'] ?? []), 'error' => (string)$r['error'], 'message' => (string)$r['message']];
            }
            $state = $r['state'];
            if ($r['done']) {
                return ['ok' => true, 'purged' => (array)($state['purged'] ?? [])];
            }
        }
        return ['ok' => false, 'purged' => (array)($state['purged'] ?? []), 'error' => 'too_many_ticks'];
    }
}
