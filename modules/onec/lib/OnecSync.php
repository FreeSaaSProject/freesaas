<?php
declare(strict_types=1);

/**
 * The 1C sync pipeline: Extract (transport) → Project (allowlist) → Map (plugin) → Sink (`ImportApply`).
 *
 * - Pull is read-only. Only fields the plugin lists (and the data mode allows) are requested and read.
 * - Push is a separate outbox path and stays off until the connection enables it.
 * - The sink is the import hub, so the pseudonymized data mode, the id map (SOURCE=`onec`, TENANT=connection code),
 *   the batch journal and rollback behave exactly as for every other source.
 * - A run is a bounded step (`max_pages` pages across all entities). Cursors are saved after every page, so the
 *   next call (cron tick, LongJob tick, CLI) continues where this one stopped.
 * - Errors are codes and counts. A record value never reaches the journal, the cursor row or a flash message.
 */
final class OnecSync
{
    /** Dependency order of the sinks: references are resolved through the id map, so parents go first. */
    public const SINK_ORDER = ['staff', 'service', 'client', 'procedure', 'cash_move', 'refund'];

    private const SECTION = [
        'client' => 'clients', 'staff' => 'staff', 'service' => 'services',
        'procedure' => 'procedures', 'cash_move' => 'cash_moves', 'refund' => 'refunds',
    ];

    /** @var OnecTransport|null */
    private static $override = null;

    /** Inject a transport (tests, demos). `null` restores the connection's own. */
    public static function useTransport(?OnecTransport $t): void
    {
        self::$override = $t;
    }

    public static function lanAllowed(array $conn): bool
    {
        return !empty($conn['allow_private']) && Config::get('app', 'outbound_allow_private', null) !== '0';
    }

    public static function transportFor(array $conn, OnecConfiguration $cfg): OnecTransport
    {
        if (self::$override !== null) {
            return self::$override;
        }
        if (($conn['transport'] ?? '') === 'mock') {
            return new OnecMockTransport($cfg->fixtures());
        }

        return new OnecODataTransport(
            (string)$conn['base_url'],
            (string)$conn['username'],
            OnecConnectionsRepository::password((int)$conn['id']),
            self::lanAllowed($conn),
            30,
            (string)($conn['http_base'] ?? '')
        );
    }

    public static function writeTransportFor(array $conn, OnecConfiguration $cfg): OnecWriteTransport
    {
        $t = self::transportFor($conn, $cfg);
        if ($t instanceof OnecWriteTransport) {
            return $t;
        }

        return new OnecMockTransport($cfg->fixtures());
    }

    /**
     * Entities of the connection in dependency order (the connection's own list, else the plugin defaults).
     *
     * @return list<string>
     */
    public static function enabledEntities(array $conn, OnecConfiguration $cfg): array
    {
        $defs = OnecConfigurations::entityDefs($cfg);
        $want = is_array($conn['entities'] ?? null)
            ? array_values(array_intersect($conn['entities'], array_keys($defs)))
            : array_keys(array_filter($defs, static fn (array $d): bool => ($d['default'] ?? true) !== false));
        usort($want, static function (string $a, string $b) use ($defs): int {
            return array_search($defs[$a]['sink'], self::SINK_ORDER, true) <=> array_search($defs[$b]['sink'], self::SINK_ORDER, true);
        });

        return $want;
    }

    /**
     * Reach the base and compare it with the plugin. No record is read.
     *
     * @return array{ok:bool,error:string,sets:int,detected:list<string>,missing:array<string,string>,draft:bool}
     */
    public static function test(int $connectionId): array
    {
        $out = ['ok' => false, 'error' => '', 'sets' => 0, 'detected' => [], 'missing' => [], 'draft' => false];
        $conn = OnecConnectionsRepository::find($connectionId);
        if ($conn === null) {
            $out['error'] = 'not_found';

            return $out;
        }
        $cfg = OnecConfigurations::get((string)$conn['config_id']);
        if ($cfg === null) {
            $out['error'] = 'no_config';

            return $out;
        }
        $out['draft'] = $cfg->draft();
        $r = self::transportFor($conn, $cfg)->entitySets();
        if (!$r['ok']) {
            $out['error'] = $r['error'];

            return $out;
        }
        $out['sets'] = count($r['sets']);
        $out['detected'] = OnecConfigurations::detect($r['sets']);
        $defs = OnecConfigurations::entityDefs($cfg);
        foreach (self::enabledEntities($conn, $cfg) as $entity) {
            if (!in_array($defs[$entity]['set'], $r['sets'], true)) {
                $out['missing'][$entity] = (string)$defs[$entity]['set'];
            }
        }
        $out['ok'] = $out['missing'] === [];

        return $out;
    }

    /**
     * One bounded step of a sync.
     *
     * @param array{dry_run?:bool,max_pages?:int,by?:string,since?:string,entity?:string} $opts
     *   `since` (YYYY-MM-DD) restarts the cursors from that date (reload of a period); `entity` limits the run
     * @return array{ok:bool,done:bool,error:string,run_id:int,fetched:int,created:int,updated:int,skipped:int,errors:int,entities:array<string,array<string,mixed>>}
     */
    public static function run(int $connectionId, array $opts = []): array
    {
        $res = ['ok' => false, 'done' => false, 'error' => '', 'run_id' => 0, 'fetched' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'entities' => []];
        $conn = OnecConnectionsRepository::find($connectionId);
        if ($conn === null) {
            $res['error'] = 'not_found';

            return $res;
        }
        if (empty($conn['enabled'])) {
            $res['error'] = 'disabled';

            return $res;
        }
        if (array_key_exists('pull_enabled', $conn) && empty($conn['pull_enabled'])) {
            $res['ok'] = true;
            $res['done'] = true;
            $res['error'] = 'pull_disabled';

            return $res;
        }
        $cfg = OnecConfigurations::get((string)$conn['config_id']);
        if ($cfg === null) {
            $res['error'] = 'no_config';

            return $res;
        }
        if (OnecConfigurations::validate($cfg) !== []) {
            $res['error'] = 'invalid_config';

            return $res;
        }
        if (!class_exists('ImportApply', false) || !class_exists('ImportDataMode', false)) {
            $res['error'] = 'import_required';

            return $res;
        }

        $dry = !empty($opts['dry_run']);
        $since = trim((string)($opts['since'] ?? ''));
        if ($since !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            $res['error'] = 'bad_since';

            return $res;
        }
        $only = trim((string)($opts['entity'] ?? ''));
        $pseudo = ImportDataMode::isPseudonymized();
        $mode = $pseudo ? ImportDataMode::PSEUDONYMIZED : ImportDataMode::IDENTIFIED;
        $kind = $dry ? 'dry_run' : ($since !== '' ? 'reload' : 'incremental');
        $by = substr((string)($opts['by'] ?? 'cli'), 0, 12);
        $entities = self::enabledEntities($conn, $cfg);
        if ($only !== '') {
            $entities = array_values(array_intersect($entities, [$only]));
        }
        $budget = $dry ? max(1, count($entities)) : max(1, min(200, (int)($opts['max_pages'] ?? 10)));
        $transport = self::transportFor($conn, $cfg);

        $res['run_id'] = OnecStateRepository::startRun($connectionId, $kind, $by, $dry, $mode);
        $res['done'] = true;
        $failed = 0;
        foreach ($entities as $entity) {
            if ($budget < 1) {
                $res['done'] = false;
                break;
            }
            $r = self::syncEntity($conn, $cfg, $entity, $transport, $dry, $since, $pseudo, $mode, $budget);
            $res['entities'][$entity] = $r;
            foreach (['fetched', 'created', 'updated', 'skipped', 'errors'] as $k) {
                $res[$k] += (int)$r[$k];
            }
            if ($r['error'] !== '') {
                $failed++;
            }
            if (!$r['complete']) {
                $res['done'] = false; // a failing entity does not stop the others: the loop moves on to the next one
            }
        }
        $res['ok'] = $failed === 0 && $res['errors'] === 0;
        if ($failed > 0 && !$dry) {
            $res['error'] = 'entity_errors';
        }
        $status = $failed === 0 && $res['errors'] === 0 ? 'ok' : ($res['created'] + $res['updated'] > 0 ? 'partial' : 'error');

        // A datetime cursor is inclusive (`ge`), so the newest record is fetched again every time: "nothing new"
        // means nothing written, not nothing fetched.
        $idle = !$dry && $kind === 'incremental' && $status === 'ok' && $res['created'] + $res['updated'] === 0;
        if ($idle && $res['run_id'] > 0) {
            Database::pdo()->prepare('DELETE FROM base_onec_runs WHERE ID = ?')->execute([$res['run_id']]);
        } else {
            OnecStateRepository::finishRun($res['run_id'], $status, $res['fetched'], $res['created'], $res['updated'], $res['skipped'], $res['errors'], ['entities' => $res['entities'], 'max_pages' => $budget]);
        }
        OnecConnectionsRepository::touchRun($connectionId);

        if (!$dry && !$idle) {
            EventBus::emit('security.event', [
                'type' => $status === 'ok' ? 'onec.sync' : 'onec.sync_failed',
                'severity' => $status === 'ok' ? 'info' : 'warn',
                'data' => [
                    'connection' => (string)$conn['code'], 'mode' => $mode, 'kind' => $kind,
                    'fetched' => $res['fetched'], 'created' => $res['created'], 'updated' => $res['updated'], 'errors' => $res['errors'],
                ],
            ]);
            EventBus::emit('onec.batch.synced', ['connection' => (string)$conn['code'], 'status' => $status, 'created' => $res['created'], 'updated' => $res['updated'], 'errors' => $res['errors']]);
        }

        return $res;
    }

    /**
     * @param array<string,mixed> $conn
     * @return array{fetched:int,created:int,updated:int,skipped:int,errors:int,pages:int,complete:bool,error:string,note:string}
     */
    private static function syncEntity(array $conn, OnecConfiguration $cfg, string $entity, OnecTransport $transport, bool $dry, string $since, bool $pseudo, string $mode, int &$budget): array
    {
        $r = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'pages' => 0, 'complete' => true, 'error' => '', 'note' => ''];
        $defs = OnecConfigurations::entityDefs($cfg);
        $def = $defs[$entity];
        $sink = (string)$def['sink'];
        $cid = (int)$conn['id'];
        $cursorDef = (array)$def['cursor'];
        $datetime = ($cursorDef['type'] ?? '') === 'datetime';
        $ledger = $def['ledger'] ?? null;
        $accountId = (int)$conn['ledger_account_id'];
        $typeId = $ledger === 'in' ? (int)$conn['ledger_type_in'] : ($ledger === 'out' ? (int)$conn['ledger_type_out'] : ($ledger === 'refund' ? (int)$conn['ledger_type_refund'] : 0));
        if ($ledger !== null && ($accountId < 1 || $typeId < 1)) {
            $r['note'] = 'ledger_not_configured';

            return $r;
        }

        $state = OnecStateRepository::get($cid, $entity);
        $cursor = is_array($state['cursor'] ?? null) ? $state['cursor'] : [];
        $stats = is_array($state['stats'] ?? null) ? $state['stats'] : [];
        $forced = false; // a restarted cursor must not wait for the refresh window of a full-list entity
        if ($state !== null && $state['data_mode'] !== '' && $state['data_mode'] !== $mode) {
            $cursor = [];
            $forced = true;
            $r['note'] = 'cursor_reset_mode';
        } elseif ($state !== null && (int)($stats['total'] ?? 0) > 0 && (int)(ImportIdMapRepository::countsByEntity('onec', (string)$conn['code'])[$sink] ?? 0) === 0) {
            $cursor = [];
            $forced = true;
            $stats['total'] = 0;
            $r['note'] = 'cursor_reset_purged';
        }
        if ($since !== '' && !$dry) {
            $cursor = $datetime ? ['after' => $since . 'T00:00:00', 'skip' => 0, 'max' => ''] : ['skip' => 0, 'max' => ''];
            $forced = true;
        }
        if (!$datetime && !$forced && !$dry && (int)($cursor['skip'] ?? 0) === 0 && $state !== null && (int)$state['last_ok_at'] > 0
            && (int)$state['last_ok_at'] > time() - max(1, (int)($cursorDef['refresh_hours'] ?? 24)) * 3600) {
            $r['note'] = 'not_due';

            return $r;
        }

        $plan = OnecProjector::plan($def, $pseudo, ImportDataMode::keepStaffNames());
        $anchor = (string)($cursor['after'] ?? '');
        $skip = max(0, (int)($cursor['skip'] ?? 0));
        $max = (string)($cursor['max'] ?? '');
        $top = max(10, min(1000, (int)$conn['page_size']));
        $totalBefore = (int)($stats['total'] ?? 0);

        while ($budget > 0) {
            $q = [
                'set' => (string)$def['set'], 'select' => $plan['select'], 'key' => (string)$def['key'],
                'cursor_field' => $datetime ? (string)$cursorDef['field'] : '', 'after' => $anchor, 'top' => $top, 'skip' => $skip,
            ];
            $page = $transport->fetch($q);
            $budget--;
            $r['pages']++;
            if (!$page['ok']) {
                $r['error'] = $page['error'];
                $r['complete'] = false;
                break;
            }
            $rows = $page['rows'];
            $r['fetched'] += count($rows);
            $mapped = [];
            foreach ($rows as $record) {
                if ($datetime) {
                    $v = substr((string)($record[(string)$cursorDef['field']] ?? ''), 0, 19);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $v) === 1 && $v > $max) {
                        $max = $v;
                    }
                }
                try {
                    $row = $cfg->map($entity, OnecProjector::project($plan, $record, $def));
                } catch (Throwable $e) {
                    $r['errors']++;
                    continue;
                }
                if ($row === null || trim((string)($row['external_id'] ?? '')) === '') {
                    $r['skipped']++;
                    continue;
                }
                if ($ledger !== null) {
                    $row['account_id'] = $accountId;
                    $row['type_id'] = $typeId;
                    $row['direction'] = $ledger === 'in' ? 1 : -1;
                }
                $mapped[] = $row;
            }
            if ($mapped !== []) {
                OnecSyncContext::begin('onec');
                try {
                    $apply = ImportApply::apply([
                        'source' => 'onec',
                        'tenant' => (string)$conn['code'],
                        'external_batch_id' => 'onec-' . $conn['code'] . '-' . $entity . '-' . bin2hex(random_bytes(6)),
                        'dry_run' => $dry,
                        self::SECTION[$sink] => $mapped,
                        'meta' => ['connection' => (string)$conn['code'], 'entity' => $entity],
                    ]);
                } finally {
                    OnecSyncContext::end();
                }
                $r['created'] += (int)($apply['created'] ?? 0);
                $r['updated'] += (int)($apply['updated'] ?? 0);
                $r['skipped'] += (int)($apply['skipped'] ?? 0);
                $r['errors'] += (int)($apply['errors'] ?? 0);
                if (empty($apply['ok']) && $r['error'] === '') {
                    $r['error'] = 'apply_failed';
                }
            }
            $last = count($rows) < $top;
            if ($dry) {
                $r['complete'] = true; // a dry run is a sample: the first page of every entity
                break;
            }
            $skip += count($rows);
            if ($last) {
                $cursor = $datetime ? ['after' => $max !== '' ? $max : $anchor, 'skip' => 0, 'max' => ''] : ['skip' => 0, 'max' => ''];
                $r['complete'] = true;
            } else {
                $cursor = $datetime ? ['after' => $anchor, 'skip' => $skip, 'max' => $max] : ['skip' => $skip, 'max' => ''];
                $r['complete'] = false;
            }
            $stats['total'] = $totalBefore + $r['created'] + $r['updated'];
            OnecStateRepository::save($cid, $entity, $cursor, $mode, $r['error'] === '', $r['error'], array_merge($stats, ['last' => self::counts($r)]));
            if ($last) {
                break;
            }
        }
        if ($r['error'] !== '' && !$dry) {
            $keep = $cursor !== [] ? $cursor : ($datetime ? ['after' => $anchor, 'skip' => $skip, 'max' => $max] : ['skip' => $skip, 'max' => '']);
            OnecStateRepository::save($cid, $entity, $keep, $mode, false, $r['error'], array_merge($stats, ['last' => self::counts($r)]));
        }

        return $r;
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,int>
     */
    private static function counts(array $r): array
    {
        return ['fetched' => (int)$r['fetched'], 'created' => (int)$r['created'], 'updated' => (int)$r['updated'], 'skipped' => (int)$r['skipped'], 'errors' => (int)$r['errors']];
    }
}
