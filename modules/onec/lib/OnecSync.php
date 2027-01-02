<?php
declare(strict_types=1);

require_once __DIR__ . '/OnecLookups.php';
require_once __DIR__ . '/OnecODataTransport.php';
require_once __DIR__ . '/OnecWriteTransport.php';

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
    public const SINK_ORDER = [
        'branch', 'unit', 'procedure_type', 'category', 'cabinet', 'stock', 'promo_source',
        'staff', 'service', 'price', 'norm', 'client', 'shift', 'procedure', 'appointment',
        'certificate', 'accrual', 'call', 'ins_agree', 'ins_kind', 'ins_policy', 'ins_visit',
        'cash_move', 'refund',
    ];

    /** How long an optional entity that 1C refused is left alone. */
    private const RETRY_UNAVAILABLE = 6 * 3600;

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
            60,
            (string)($conn['http_base'] ?? ''),
            OnecConnectionsRepository::plainHttpAllowed((string)$conn['base_url'])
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
        $out = ['ok' => false, 'error' => '', 'sets' => 0, 'detected' => [], 'missing' => [], 'optional_missing' => [], 'draft' => false];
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
            $def = $defs[$entity];
            if (!in_array($def['set'], $r['sets'], true)) {
                $out[empty($def['optional']) ? 'missing' : 'optional_missing'][$entity] = (string)$def['set'];
            }
            foreach (OnecLookups::active($def, false) as $name => $l) {
                if (!in_array($l['set'], $r['sets'], true)) {
                    $out['optional_missing'][$entity . '.' . $name] = (string)$l['set'];
                }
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

        if ($since !== '' && !$dry) {
            // Reset every cursor now: entities this bounded step does not reach must start from `since` too.
            $defs = OnecConfigurations::entityDefs($cfg);
            foreach ($entities as $entity) {
                $prev = OnecStateRepository::get($connectionId, $entity);
                $cursor = self::sinceCursor((array)$defs[$entity]['cursor'], $since);
                $prevStats = (array)($prev['stats'] ?? []);
                unset($prevStats['unavailable_at'], $prevStats['pass_done']);
                OnecStateRepository::save($connectionId, $entity, $cursor, $mode, false, (string)($prev['last_error'] ?? ''), $prevStats);
            }
        }

        OnecLookups::reset(self::horizon($connectionId, $since));
        $pass = !$dry && $only === '' && count($entities) > 8;
        $done = [];
        $res['run_id'] = OnecStateRepository::startRun($connectionId, $kind, $by, $dry, $mode);
        $res['done'] = true;
        $failed = 0;
        foreach ($entities as $entity) {
            if ($pass && $since === '' && !empty(OnecStateRepository::get($connectionId, $entity)['stats']['pass_done'])) {
                $done[] = $entity;
                continue;
            }
            if ($budget < 1) {
                $res['done'] = false;
                break;
            }
            $r = self::syncEntity($conn, $cfg, $entity, $transport, $dry, $since, $pseudo, $mode, $budget);
            if ($r['complete']) {
                $done[] = $entity;
            }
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
        if ($pass) {
            $pending = false;
            foreach ($res['entities'] as $x) {
                $pending = $pending || (!$x['complete'] && $x['error'] === '');
            }
            $pending = $pending || count($res['entities']) + count(array_diff($done, array_keys($res['entities']))) < count($entities);
            self::markPass($connectionId, $entities, $pending ? $done : []);
        }
        OnecLookups::reset();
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
     * @param array<string,mixed> $cursorDef
     * @return array<string,mixed>
     */
    private static function sinceCursor(array $cursorDef, string $since): array
    {
        if (($cursorDef['type'] ?? '') !== 'datetime') {
            return ['skip' => 0, 'max' => '', 'forced' => 1];
        }
        if (!empty($cursorDef['full_history'])) {
            return ['after' => '', 'skip' => 0, 'max' => '', 'forced' => 1];
        }
        $back = max(0, (int)($cursorDef['lookback_days'] ?? 0));
        $after = $back > 0 ? date('Y-m-d', (int)strtotime($since . ' 12:00:00 -' . $back . ' days')) : $since;
        $c = ['after' => $after . 'T00:00:00', 'skip' => 0, 'max' => '', 'since' => $since];
        return $c;
    }

    /** The `since` date other entities of this connection were loaded from (for an entity enabled later). */
    private static function connectionSince(int $cid): string
    {
        $best = '';
        foreach (OnecStateRepository::all($cid) as $st) {
            $s = (string)($st['cursor']['since'] ?? '');
            if ($s !== '' && ($best === '' || $s < $best)) {
                $best = $s;
            }
        }
        return $best;
    }

    /** The newest data point of a connection: `since` of this run, else the newest cursor, else the stored since. */
    private static function horizon(int $cid, string $since): string
    {
        if ($since !== '') {
            return $since;
        }
        $best = '';
        foreach (OnecStateRepository::all($cid) as $st) {
            $c = (array)$st['cursor'];
            $v = substr((string)($c['after'] ?? ''), 0, 10) ?: (string)($c['since'] ?? '');
            if ($v > $best) {
                $best = $v;
            }
        }
        return $best;
    }

    /**
     * Remember which entities a bounded pass already finished, so the next step continues with the rest.
     *
     * @param list<string> $entities
     * @param list<string> $done
     */
    private static function markPass(int $cid, array $entities, array $done): void
    {
        foreach (OnecStateRepository::all($cid) as $st) {
            $e = (string)$st['entity'];
            if (!in_array($e, $entities, true)) {
                continue;
            }
            $stats = (array)$st['stats'];
            $want = in_array($e, $done, true);
            if ($want === !empty($stats['pass_done'])) {
                continue;
            }
            if ($want) {
                $stats['pass_done'] = 1;
            } else {
                unset($stats['pass_done']);
            }
            OnecStateRepository::saveStats($cid, $e, $stats);
        }
    }

    /** @param array<string,mixed> $def */
    private static function gate(array $def, bool $pseudo): string
    {
        $sink = (string)$def['sink'];
        if (!empty($def['pseudo_only']) && !$pseudo) {
            return 'pseudo_only';
        }
        if (!empty($def['identified_only']) && $pseudo) {
            return 'identified_only';
        }
        if (ImportExtensions::has($sink) && !ImportExtensions::available($sink)) {
            return 'module_off';
        }
        foreach ((array)($def['requires_module'] ?? []) as $m) {
            if (!Config::moduleEnabled((string)$m)) {
                return 'module_off';
            }
        }
        return '';
    }

    private static function mappedId(string $sink, string $ext, string $tenant, bool $pseudo): int
    {
        $entity = $sink === 'refund' ? 'cash_move' : ImportExtensions::mapEntity($sink);
        $id = $pseudo ? (string)(ImportMinimizer::row($entity, ['external_id' => $ext], 'onec', $tenant)['external_id'] ?? '') : $ext;
        return (int)ImportIdMapRepository::findLocalId('onec', $tenant, $sink === 'refund' ? 'refund' : $entity, $id);
    }

    /**
     * @param array<string,mixed> $conn
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $r
     */
    private static function sinkRows(array $conn, string $entity, string $sink, array $rows, bool $dry, array &$r): void
    {
        $payload = [
            'source' => 'onec',
            'tenant' => (string)$conn['code'],
            'external_batch_id' => 'onec-' . $conn['code'] . '-' . $entity . '-' . bin2hex(random_bytes(6)),
            'dry_run' => $dry,
            'meta' => ['connection' => (string)$conn['code'], 'entity' => $entity],
        ];
        if (isset(self::SECTION[$sink])) {
            $payload[self::SECTION[$sink]] = $rows;
        } else {
            $payload['extensions'] = [$sink => $rows];
        }
        OnecSyncContext::begin('onec');
        try {
            $apply = ImportApply::apply($payload);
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

    /**
     * Create the clients a page refers to but that were never imported (appointments, certificates, calls).
     * Uses the client entity of the same plugin, with its own lookups and mapping.
     *
     * @param array<string,mixed> $conn
     * @param array<string,array<string,mixed>> $defs
     * @param array<string,mixed> $spec ['entity' => client entity id, 'field' => canonical client field]
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $r
     */
    private static function ensureClients(array $conn, OnecConfiguration $cfg, array $defs, array $spec, array $rows, OnecTransport $transport, bool $dry, bool $pseudo, array &$r): string
    {
        $name = (string)($spec['entity'] ?? '');
        $cdef = $defs[$name] ?? null;
        if ($cdef === null || ($cdef['sink'] ?? '') !== 'client' || self::gate($cdef, $pseudo) !== ''
            || !in_array($name, self::enabledEntities($conn, $cfg), true)) {
            return '';
        }
        $field = (string)($spec['field'] ?? 'client');
        $tenant = (string)$conn['code'];
        $want = [];
        foreach ($rows as $row) {
            $ext = (string)($row['client_external_id'] ?? '');
            if ($ext === '' || isset($want[$ext]) || self::mappedId('client', $ext, $tenant, $pseudo) > 0) {
                continue;
            }
            $want[$ext] = ['external_id' => $ext, $field => $ext, '_ensure' => 1] + (array)($row['_client'] ?? []);
        }
        if ($want === []) {
            return '';
        }
        $full = OnecLookups::full($transport, $cdef, $pseudo);
        if (!$full['ok']) {
            return in_array($full['error'], OnecLookups::UNAVAILABLE, true) ? '' : $full['error'];
        }
        $scoped = OnecLookups::scoped($transport, $cdef, array_values($want), $pseudo);
        if (!$scoped['ok']) {
            return in_array($scoped['error'], OnecLookups::UNAVAILABLE, true) ? '' : $scoped['error'];
        }
        $lookups = $full['data'] + $scoped['data'];
        $clients = [];
        foreach ($want as $rec) {
            $rec['_lookups'] = $lookups;
            if (!$pseudo) {
                $rec['_identified'] = 1;
            }
            try {
                $c = $cfg->map($name, $rec);
            } catch (Throwable $e) {
                $r['errors']++;
                continue;
            }
            if ($c !== null && trim((string)($c['external_id'] ?? '')) !== '') {
                $clients[] = $c;
            }
        }
        if ($clients !== []) {
            self::sinkRows($conn, $name, 'client', $clients, $dry, $r);
        }
        return '';
    }

    /**
     * Fetch a page; when 1C refuses an optional field, retry once without the optional fields.
     *
     * @param array<string,mixed> $q
     * @param array<string,mixed> $def
     * @param array{map:array<string,string>,select:list<string>} $plan
     * @return array{ok:bool,rows:list<array<string,mixed>>,error:string}
     */
    private static function fetchPage(OnecTransport $transport, array $q, array $def, array &$plan, bool $pseudo): array
    {
        $page = $transport->fetch($q);
        if ($page['ok'] || $page['error'] !== 'http_400') {
            return $page;
        }
        $reduced = $def;
        foreach ((array)$def['fields'] as $k => $f) {
            if (!empty($f['optional'])) {
                unset($reduced['fields'][$k]);
            }
        }
        if (count($reduced['fields']) === count($def['fields'])) {
            return $page;
        }
        $alt = OnecProjector::plan($reduced, $pseudo, ImportDataMode::keepStaffNames());
        if ($alt['select'] === $plan['select']) {
            return $page;
        }
        $q['select'] = array_values(array_unique(array_merge($alt['select'], (array)($q['order'] ?? []))));
        $retry = $transport->fetch($q);
        if ($retry['ok']) {
            $plan = $alt;
            return $retry;
        }
        return $page;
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
        $tenant = (string)$conn['code'];
        $cursorDef = (array)$def['cursor'];
        $datetime = ($cursorDef['type'] ?? '') === 'datetime';
        $ledger = $def['ledger'] ?? null;
        $accountId = (int)$conn['ledger_account_id'];
        if ($ledger === 'out' && (int)($conn['ledger_account_out_id'] ?? 0) > 0) {
            $accountId = (int)$conn['ledger_account_out_id'];
        }
        $typeId = $ledger === 'in' ? (int)$conn['ledger_type_in'] : ($ledger === 'out' ? (int)$conn['ledger_type_out'] : ($ledger === 'refund' ? (int)$conn['ledger_type_refund'] : 0));
        if ($ledger !== null && ($accountId < 1 || $typeId < 1)) {
            $r['note'] = 'ledger_not_configured';

            return $r;
        }

        $gate = self::gate($def, $pseudo);
        if ($gate !== '') {
            $r['note'] = $gate;

            return $r;
        }

        $state = OnecStateRepository::get($cid, $entity);
        $cursor = is_array($state['cursor'] ?? null) ? $state['cursor'] : [];
        $stats = is_array($state['stats'] ?? null) ? $state['stats'] : [];
        unset($stats['pass_done']);
        $optional = !empty($def['optional']);
        if ($optional && !$dry && $since === '' && (int)($stats['unavailable_at'] ?? 0) > time() - self::RETRY_UNAVAILABLE) {
            $r['note'] = 'unavailable';

            return $r;
        }
        unset($stats['unavailable_at']);
        $forced = !empty($cursor['forced']); // a restarted cursor must not wait for the refresh window of a full-list entity
        $floor = (string)($cursor['since'] ?? '');
        if ($state !== null && $state['data_mode'] !== '' && $state['data_mode'] !== $mode) {
            $cursor = $floor !== '' ? self::sinceCursor($cursorDef, $floor) : [];
            $forced = true;
            $r['note'] = 'cursor_reset_mode';
        } elseif ($state !== null && (int)($stats['total'] ?? 0) > 0 && (int)(ImportIdMapRepository::countsByEntity('onec', $tenant)[ImportExtensions::mapEntity($sink)] ?? 0) === 0) {
            $cursor = $floor !== '' ? self::sinceCursor($cursorDef, $floor) : [];
            $forced = true;
            $stats['total'] = 0;
            $r['note'] = 'cursor_reset_purged';
        } elseif ($state === null && $datetime && $since === '' && empty($cursorDef['full_history'])) {
            $inherit = self::connectionSince($cid);
            if ($inherit !== '') {
                $cursor = self::sinceCursor($cursorDef, $inherit);
            }
        }
        if ($since !== '' && !$dry) {
            $cursor = self::sinceCursor($cursorDef, $since);
            $forced = true;
        }
        $floor = (string)($cursor['since'] ?? '');
        if (!$datetime && !$forced && !$dry && (int)($cursor['skip'] ?? 0) === 0 && $state !== null && (int)$state['last_ok_at'] > 0
            && (int)$state['last_ok_at'] > time() - max(1, (int)($cursorDef['refresh_hours'] ?? 24)) * 3600) {
            $r['note'] = 'not_due';

            return $r;
        }

        $anchor = (string)($cursor['after'] ?? '');
        $skip = max(0, (int)($cursor['skip'] ?? 0));
        $max = (string)($cursor['max'] ?? '');
        $refreshed = (int)($cursor['refreshed'] ?? 0);
        $window = (int)($cursorDef['refresh_days'] ?? 0);
        if ($datetime && $window > 0 && $skip === 0 && $anchor !== '' && !$dry) {
            $every = max(5, (int)($cursorDef['refresh_minutes'] ?? 360)) * 60;
            if ($refreshed === 0 || $since !== '') {
                $refreshed = time();
            } elseif ($refreshed < time() - $every) {
                $base = min(time(), (int)strtotime($anchor));
                $from = date('Y-m-d', $base - $window * 86400) . 'T00:00:00';
                if ($floor !== '' && $from < $floor . 'T00:00:00') {
                    $from = $floor . 'T00:00:00';
                }
                $anchor = min($anchor, $from);
                $refreshed = time();
            }
        }
        $keep = static function (array $c) use ($floor, $refreshed): array {
            if ($floor !== '') {
                $c['since'] = $floor;
            }
            if ($refreshed > 0) {
                $c['refreshed'] = $refreshed;
            }
            return $c;
        };
        $unavailable = static function (string $code) use (&$r, &$stats, $cid, $entity, $cursor, $mode, $dry): array {
            $r['note'] = 'unavailable';
            $r['complete'] = true;
            $r['error'] = '';
            if (!$dry) {
                $stats['unavailable_at'] = time();
                $stats['unavailable'] = $code;
                OnecStateRepository::save($cid, $entity, $cursor, $mode, false, '', $stats);
            }
            return $r;
        };
        unset($stats['unavailable']);

        $full = OnecLookups::full($transport, $def, $pseudo);
        if (!$full['ok']) {
            if ($optional && in_array($full['error'], OnecLookups::UNAVAILABLE, true)) {
                return $unavailable($full['error']);
            }
            $r['error'] = $full['error'];
            $r['complete'] = false;
            if (!$dry) {
                OnecStateRepository::save($cid, $entity, $cursor, $mode, false, $r['error'], array_merge($stats, ['last' => self::counts($r)]));
            }
            return $r;
        }
        $filters = OnecLookups::filters($def, $full['data']);
        if ($filters === null) {
            return $unavailable('no_filter_value');
        }

        $plan = OnecProjector::plan($def, $pseudo, ImportDataMode::keepStaffNames());
        $top = max(10, min(1000, (int)$conn['page_size']));
        if (isset($def['page_size'])) {
            $top = max(10, min($top, (int)$def['page_size']));
        }
        $totalBefore = (int)($stats['total'] ?? 0);
        $hasScoped = false;
        foreach (OnecLookups::active($def, $pseudo) as $l) {
            $hasScoped = $hasScoped || isset($l['match']);
        }
        $createOnly = !empty($def['create_only']);
        $idField = (string)($def['id_field'] ?? 'external_id');
        $sinceTs = $floor !== '' ? (int)strtotime($floor . ' 00:00:00') : 0;

        while ($budget > 0) {
            $q = [
                'set' => (string)$def['set'], 'select' => $plan['select'], 'key' => (string)$def['key'],
                'cursor_field' => $datetime ? (string)$cursorDef['field'] : '', 'after' => $anchor, 'top' => $top, 'skip' => $skip,
            ];
            if ($filters !== []) {
                $q['filter'] = $filters;
            }
            if (!empty($def['order'])) {
                $q['order'] = array_map('strval', (array)$def['order']);
                $q['select'] = array_values(array_unique(array_merge($q['select'], $q['order'])));
            }
            if (!empty($def['allowed_only'])) {
                $q['allowed_only'] = true;
            }
            $page = self::fetchPage($transport, $q, $def, $plan, $pseudo);
            $budget--;
            $r['pages']++;
            if (!$page['ok']) {
                if ($optional && in_array($page['error'], OnecLookups::UNAVAILABLE, true)) {
                    return $unavailable($page['error']);
                }
                $r['error'] = $page['error'];
                $r['complete'] = false;
                break;
            }
            $rows = $page['rows'];
            $r['fetched'] += count($rows);
            $projected = [];
            $seen = [];
            foreach ($rows as $record) {
                if ($datetime) {
                    $v = substr((string)($record[(string)$cursorDef['field']] ?? ''), 0, 19);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $v) === 1 && $v > $max) {
                        $max = $v;
                    }
                }
                $p = OnecProjector::project($plan, $record, $def);
                if ($hasScoped && $createOnly && isset($def['id_field'])) {
                    $ext = (string)($p[$idField] ?? '');
                    if ($ext !== '') {
                        $seen[$ext] ??= self::mappedId($sink, $ext, $tenant, $pseudo) > 0;
                        if ($seen[$ext]) {
                            $r['skipped']++;
                            continue;
                        }
                    }
                }
                $projected[] = $p;
            }
            $lookups = $full['data'];
            if ($hasScoped) {
                $scoped = OnecLookups::scoped($transport, $def, $projected, $pseudo);
                if (!$scoped['ok']) {
                    if ($optional && in_array($scoped['error'], OnecLookups::UNAVAILABLE, true)) {
                        return $unavailable($scoped['error']);
                    }
                    $r['error'] = $scoped['error'];
                    $r['complete'] = false;
                    break;
                }
                $lookups += $scoped['data'];
            }
            $mapped = [];
            foreach ($projected as $p) {
                if ($lookups !== []) {
                    $p['_lookups'] = $lookups;
                }
                if ($sinceTs > 0) {
                    $p['_since'] = $sinceTs;
                }
                if (!$pseudo) {
                    $p['_identified'] = 1;
                }
                try {
                    $out = $cfg->map($entity, $p);
                } catch (Throwable $e) {
                    $r['errors']++;
                    continue;
                }
                $list = $out !== null && isset($out['_rows']) ? (array)$out['_rows'] : [$out];
                if ($list === []) {
                    $r['skipped']++;
                }
                foreach ($list as $row) {
                    if (!is_array($row) || trim((string)($row['external_id'] ?? '')) === '') {
                        $r['skipped']++;
                        continue;
                    }
                    if ($ledger !== null) {
                        $row['account_id'] = $accountId;
                        $row['type_id'] = $typeId;
                        $row['direction'] = $ledger === 'in' ? 1 : -1;
                        foreach (['pay_cash', 'pay_card', 'pay_certificate', 'pay_company', 'pay_other'] as $kind) {
                            if (isset($row[$kind])) {
                                $r[$kind] = round((float)($r[$kind] ?? 0) + (float)$row[$kind], 2);
                            }
                        }
                    }
                    if ($createOnly) {
                        $ext = (string)$row['external_id'];
                        if (isset($mapped[$ext]) || self::mappedId($sink, $ext, $tenant, $pseudo) > 0) {
                            $r['skipped']++;
                            continue;
                        }
                        $mapped[$ext] = $row;
                        continue;
                    }
                    $mapped[] = $row;
                }
            }
            $mapped = array_values($mapped);
            if ($mapped !== [] && is_array($def['ensure_client'] ?? null)) {
                $err = self::ensureClients($conn, $cfg, $defs, $def['ensure_client'], $mapped, $transport, $dry, $pseudo, $r);
                if ($err !== '') {
                    $r['error'] = $err;
                    $r['complete'] = false;
                    break;
                }
            }
            foreach ($mapped as $i => $row) {
                unset($mapped[$i]['_client']);
            }
            if ($mapped !== []) {
                self::sinkRows($conn, $entity, $sink, $mapped, $dry, $r);
            }
            $last = count($rows) < $top;
            if ($dry) {
                $r['complete'] = true; // a dry run is a sample: the first page of every entity
                break;
            }
            $skip += count($rows);
            if ($last) {
                $cursor = $keep($datetime ? ['after' => $max !== '' ? $max : $anchor, 'skip' => 0, 'max' => ''] : ['skip' => 0, 'max' => '']);
                $r['complete'] = true;
            } else {
                $cursor = $keep($datetime ? ['after' => $anchor, 'skip' => $skip, 'max' => $max] : ['skip' => $skip, 'max' => '']);
                $r['complete'] = false;
            }
            $stats['total'] = $totalBefore + $r['created'] + $r['updated'];
            OnecStateRepository::save($cid, $entity, $cursor, $mode, $r['error'] === '', $r['error'], array_merge($stats, ['last' => self::counts($r)]));
            if ($last) {
                break;
            }
        }
        if ($r['error'] !== '' && !$dry) {
            $keepCursor = $cursor !== [] ? $cursor : $keep($datetime ? ['after' => $anchor, 'skip' => $skip, 'max' => $max] : ['skip' => $skip, 'max' => '']);
            OnecStateRepository::save($cid, $entity, $keepCursor, $mode, false, $r['error'], array_merge($stats, ['last' => self::counts($r)]));
        }

        return $r;
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,int|float>
     */
    private static function counts(array $r): array
    {
        $out = ['fetched' => (int)$r['fetched'], 'created' => (int)$r['created'], 'updated' => (int)$r['updated'], 'skipped' => (int)$r['skipped'], 'errors' => (int)$r['errors']];
        foreach (['pay_cash', 'pay_card', 'pay_certificate', 'pay_company', 'pay_other'] as $kind) {
            if (isset($r[$kind])) {
                $out[$kind] = round((float)$r[$kind], 2);
            }
        }

        return $out;
    }
}
