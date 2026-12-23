<?php
declare(strict_types=1);

/**
 * Two-layer staff activity collector:
 *  - Layer 1: modules report their own actions through EventBus `activity.record`
 *  - Layer 2: generic Router fallback for mutations + session-deduplicated GET card views
 *
 * Buffers inside the current request/invoke frame and writes a single batch INSERT on completion.
 */
final class ActivityCollector
{
    private const SESSION_SEEN_KEY = '_activity_seen';
    private const SESSION_SEEN_MAX = 64;

    /** @var bool */
    private static $shutdownRegistered = false;

    /**
     * Stack of active dispatch frames (HTTP dispatch at index 0; nested Router::invokeHandler above).
     * @var list<array{
     *   pattern:?string,
     *   path:string,
     *   method:string,
     *   module:string,
     *   params:array<string,string>,
     *   in_process:bool,
     *   redirect_url:string,
     *   agent_ok:?bool,
     *   agent_id:int,
     *   events:list<array{user_id:int,ts:int,module:string,entity:string,op:int,entity_id:int,cnt:int,channel:int}>
     * }>
     */
    private static $frames = [];

    /**
     * Standalone events emitted outside any Router frame (e.g. bot handler or custom script).
     * @var list<array{user_id:int,ts:int,module:string,entity:string,op:int,entity_id:int,cnt:int,channel:int}>
     */
    private static $orphanEvents = [];

    public static function register(): void
    {
        EventBus::on('router.matched', [self::class, 'onRouterMatched']);
        EventBus::on('router.invoke_after', [self::class, 'onRouterInvokeAfter']);
        EventBus::on('router.redirect', [self::class, 'onRouterRedirect']);
        EventBus::on('agent_http.emit', [self::class, 'onAgentHttpEmit']);

        // Modules report their own card actions. Security does not subscribe to product events.
        EventBus::on('activity.record', [self::class, 'onCustomRecord']);

        // Shared delete & bulk hooks. The owning module maps list_id → module/entity.
        EventBus::on('core.entity.deleted', [self::class, 'onEntityDeleted']);
        EventBus::on('core.bulk.executed', [self::class, 'onBulkExecuted']);
    }

    /** @param mixed $payload @return mixed */
    public static function onRouterMatched($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        self::ensureShutdownRegistered();
        $route = is_array($payload['route'] ?? null) ? $payload['route'] : [];
        $paramsRaw = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $params = [];
        foreach ($paramsRaw as $k => $v) {
            if (is_scalar($v)) {
                $params[(string)$k] = (string)$v;
            }
        }
        self::$frames[] = [
            'pattern' => isset($payload['pattern']) && is_string($payload['pattern']) ? $payload['pattern'] : null,
            'path' => (string)($payload['path'] ?? request_path()),
            'method' => strtoupper((string)($payload['method'] ?? 'GET')),
            'module' => (string)($route['module'] ?? ''),
            'params' => $params,
            'in_process' => !empty($payload['in_process']),
            'redirect_url' => '',
            'agent_ok' => null,
            'agent_id' => 0,
            'events' => [],
        ];
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onRouterInvokeAfter($payload)
    {
        if (self::$frames !== []) {
            $top = self::$frames[count(self::$frames) - 1];
            if (!empty($top['in_process'])) {
                $frame = array_pop(self::$frames);
                if (is_array($frame)) {
                    self::finalizeFrame($frame);
                }
            }
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onRouterRedirect($payload)
    {
        if (is_array($payload) && self::$frames !== []) {
            $idx = count(self::$frames) - 1;
            self::$frames[$idx]['redirect_url'] = (string)($payload['url'] ?? '');
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onAgentHttpEmit($payload)
    {
        if (is_array($payload) && self::$frames !== []) {
            $idx = count(self::$frames) - 1;
            self::$frames[$idx]['agent_ok'] = !empty($payload['ok']);
            $id = (int)($payload['id'] ?? 0);
            if ($id > 0) {
                self::$frames[$idx]['agent_id'] = $id;
            }
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onCustomRecord($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $mod = trim((string)($payload['module'] ?? ''));
        $ent = trim((string)($payload['entity'] ?? 'record'));
        if ($mod === '') {
            return $payload;
        }
        $opRaw = $payload['op'] ?? ActivityTargets::OP_UPDATE;
        $op = is_int($opRaw) ? $opRaw : ActivityTargets::opFromString((string)$opRaw);
        $eid = max(0, (int)($payload['entity_id'] ?? $payload['id'] ?? 0));
        $cnt = max(1, (int)($payload['cnt'] ?? 1));
        $uid = (int)($payload['user_id'] ?? 0);
        $ch = (int)($payload['channel'] ?? 0);
        self::pushDomain($mod, $ent, $op, $eid, $cnt, $uid, $ch);
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onEntityDeleted($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        [$mod, $ent] = self::mapListId((string)($payload['list_id'] ?? ''));
        self::pushDomain($mod, $ent, ActivityTargets::OP_DELETE, (int)($payload['id'] ?? 0));
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onBulkExecuted($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $done = (int)($payload['done'] ?? 0);
        if ($done < 1) {
            return $payload;
        }
        [$mod, $ent] = self::mapListId((string)($payload['list_id'] ?? ''));
        $action = strtolower((string)($payload['action'] ?? ''));
        $ids = is_array($payload['ids'] ?? null) ? $payload['ids'] : [];
        $singleId = count($ids) === 1 ? (int)reset($ids) : 0;
        $op = $action === 'delete' ? ActivityTargets::OP_DELETE : ActivityTargets::OP_BULK;
        self::pushDomain($mod, $ent, $op, $singleId, $done);
        return $payload;
    }

    public static function flushAll(): void
    {
        while (self::$frames !== []) {
            $frame = array_pop(self::$frames);
            if (is_array($frame)) {
                self::finalizeFrame($frame);
            }
        }
        if (self::$orphanEvents !== []) {
            $rows = self::$orphanEvents;
            self::$orphanEvents = [];
            self::persistRows($rows);
        }
    }

    private static function ensureShutdownRegistered(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function([self::class, 'flushAll']);
    }

    private static function currentStaffUserId(): int
    {
        if (!class_exists('Auth', false)) {
            return 0;
        }
        return (int)Auth::userId();
    }

    private static function detectChannel(bool $inProcess = false): int
    {
        if ($inProcess || (class_exists('AgentHttp', false) && AgentHttp::wantsJson())) {
            return ActivityTargets::CHANNEL_AGENT;
        }
        return ActivityTargets::CHANNEL_UI;
    }

    private static function pushDomain(
        string $module,
        string $entity,
        int $op,
        int $entityId = 0,
        int $cnt = 1,
        int $explicitUserId = 0,
        int $explicitChannel = 0
    ): void {
        if (class_exists('AppRuntime', false) && AppRuntime::isStorefront() && $explicitUserId < 1) {
            return;
        }
        $uid = $explicitUserId > 0 ? $explicitUserId : self::currentStaffUserId();
        if ($uid < 1) {
            return;
        }
        self::ensureShutdownRegistered();

        $inProc = self::$frames !== [] && !empty(self::$frames[count(self::$frames) - 1]['in_process']);
        $ch = $explicitChannel > 0 ? $explicitChannel : self::detectChannel($inProc);
        $ev = [
            'user_id' => $uid,
            'ts' => time(),
            'module' => $module,
            'entity' => $entity,
            'op' => $op,
            'entity_id' => max(0, $entityId),
            'cnt' => max(1, min(65535, $cnt)),
            'channel' => $ch,
        ];

        if (self::$frames !== []) {
            $idx = count(self::$frames) - 1;
            self::$frames[$idx]['events'][] = $ev;
        } else {
            self::$orphanEvents[] = $ev;
        }
    }

    /**
     * @param array{
     *   pattern:?string,path:string,method:string,module:string,
     *   params:array<string,string>,in_process:bool,redirect_url:string,
     *   agent_ok:?bool,agent_id:int,
     *   events:list<array{user_id:int,ts:int,module:string,entity:string,op:int,entity_id:int,cnt:int,channel:int}>
     * } $frame
     */
    private static function finalizeFrame(array $frame): void
    {
        if (class_exists('AppRuntime', false) && AppRuntime::isStorefront()) {
            return;
        }
        if (class_exists('DemoMode', false) && DemoMode::readonly()) {
            return;
        }

        $events = $frame['events'];
        if ($events !== []) {
            // Apply view-dedup to any companion OP_VIEW events (e.g. client card touched via call/event)
            $filtered = [];
            $deduped = self::dedupFrameEvents($events);
            foreach ($deduped as $ev) {
                if ($ev['op'] === ActivityTargets::OP_VIEW) {
                    if (!ActivityConfig::trackViews()) {
                        continue;
                    }
                    if (!self::shouldRecordView($ev['module'], $ev['entity'], $ev['entity_id'])) {
                        continue;
                    }
                }
                $filtered[] = $ev;
            }
            if ($filtered !== []) {
                self::persistRows($filtered);
            }
            return;
        }

        // Layer 2: Router fallback when no explicit EventBus domain hook fired
        $uid = self::currentStaffUserId();
        if ($uid < 1) {
            return;
        }
        $path = $frame['path'];
        $pattern = $frame['pattern'] ?? $path;
        $module = $frame['module'];
        $method = $frame['method'];

        if (self::isIgnoredRoute($module, $pattern, $path)) {
            return;
        }

        if ($method === 'GET') {
            if (!ActivityConfig::trackViews() || $frame['in_process']) {
                return;
            }
            if (class_exists('AgentHttp', false) && AgentHttp::wantsJson()) {
                return;
            }
            $code = http_response_code();
            if (is_int($code) && $code >= 400) {
                return;
            }
            $id = (int)($frame['params']['id'] ?? 0);
            if ($id < 1 || strpos($pattern, '{id}') === false) {
                return;
            }
            [$mod, $ent] = self::inferTargetFromPattern($module, $pattern);
            if ($mod === '' || !self::shouldRecordView($mod, $ent, $id)) {
                return;
            }
            self::persistRows([[
                'user_id' => $uid,
                'ts' => time(),
                'module' => $mod,
                'entity' => $ent,
                'op' => ActivityTargets::OP_VIEW,
                'entity_id' => $id,
                'cnt' => 1,
                'channel' => ActivityTargets::CHANNEL_UI,
            ]]);
            return;
        }

        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            if (!self::wasMutationSuccessful($frame)) {
                return;
            }
            [$mod, $ent] = self::inferTargetFromPattern($module, $pattern);
            if ($mod === '') {
                return;
            }
            $id = (int)($frame['params']['id'] ?? 0);
            if ($id < 1 && $frame['agent_id'] > 0) {
                $id = $frame['agent_id'];
            }
            if ($id < 1 && $frame['redirect_url'] !== '') {
                $id = self::extractIdFromUrl($frame['redirect_url']);
            }
            $postAction = strtolower(trim((string)($_POST['action'] ?? '')));
            if ($method === 'DELETE' || $postAction === 'delete') {
                $op = ActivityTargets::OP_DELETE;
            } elseif (preg_match('#/new$#', $pattern) || $postAction === 'create') {
                $op = ActivityTargets::OP_CREATE;
            } else {
                $op = ActivityTargets::OP_UPDATE;
            }
            self::persistRows([[
                'user_id' => $uid,
                'ts' => time(),
                'module' => $mod,
                'entity' => $ent,
                'op' => $op,
                'entity_id' => max(0, $id),
                'cnt' => 1,
                'channel' => self::detectChannel($frame['in_process']),
            ]]);
        }
    }

    /**
     * Coalesce duplicate events on the same (module, entity, entity_id) within a single request,
     * keeping the primary mutation (e.g. create > delete > call > status_change > update > view).
     *
     * @param list<array{user_id:int,ts:int,module:string,entity:string,op:int,entity_id:int,cnt:int,channel:int}> $events
     * @return list<array{user_id:int,ts:int,module:string,entity:string,op:int,entity_id:int,cnt:int,channel:int}>
     */
    private static function dedupFrameEvents(array $events): array
    {
        $rank = [
            ActivityTargets::OP_VIEW => 1,
            ActivityTargets::OP_UPDATE => 2,
            ActivityTargets::OP_COMMENT => 3,
            ActivityTargets::OP_STATUS_CHANGE => 4,
            ActivityTargets::OP_BULK => 5,
            ActivityTargets::OP_CALL_IN => 6,
            ActivityTargets::OP_CALL_OUT => 6,
            ActivityTargets::OP_CREATE => 7,
            ActivityTargets::OP_DELETE => 8,
        ];
        $byKey = [];
        foreach ($events as $ev) {
            $k = $ev['user_id'] . ':' . $ev['module'] . ':' . $ev['entity'] . ':' . $ev['entity_id'];
            if (!isset($byKey[$k])) {
                $byKey[$k] = $ev;
                continue;
            }
            $prevRank = $rank[$byKey[$k]['op']] ?? 2;
            $newRank = $rank[$ev['op']] ?? 2;
            if ($newRank > $prevRank) {
                $byKey[$k] = $ev;
            }
        }
        return array_values($byKey);
    }

    /**
     * Session-backed LRU check so opening/refreshing a card within view_dedup_sec does 0 SQL reads.
     */
    private static function shouldRecordView(string $module, string $entity, int $entityId): bool
    {
        if ($entityId < 1) {
            return false;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return true;
        }
        $now = time();
        $ttl = ActivityConfig::viewDedupSec();
        $key = $module . ':' . $entity . ':' . $entityId;
        $seen = isset($_SESSION[self::SESSION_SEEN_KEY]) && is_array($_SESSION[self::SESSION_SEEN_KEY])
            ? $_SESSION[self::SESSION_SEEN_KEY]
            : [];
        if (isset($seen[$key]) && ($now - (int)$seen[$key]) < $ttl) {
            return false;
        }
        // Refresh LRU tail
        unset($seen[$key]);
        $seen[$key] = $now;
        if (count($seen) > self::SESSION_SEEN_MAX) {
            $seen = array_slice($seen, -self::SESSION_SEEN_MAX, null, true);
        }
        $_SESSION[self::SESSION_SEEN_KEY] = $seen;
        return true;
    }

    /**
     * @param array{redirect_url:string,agent_ok:?bool} $frame
     */
    private static function wasMutationSuccessful(array $frame): bool
    {
        if ($frame['agent_ok'] !== null) {
            return $frame['agent_ok'] === true;
        }
        if ($frame['redirect_url'] === '') {
            return false;
        }
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['freesaas_flash']) && is_array($_SESSION['freesaas_flash'])) {
            $ft = (string)($_SESSION['freesaas_flash']['type'] ?? '');
            if ($ft === 'error' || $ft === 'warn') {
                return false;
            }
        }
        return true;
    }

    private static function isIgnoredRoute(string $module, string $pattern, string $path): bool
    {
        if ($module === 'security') {
            return true;
        }
        if (strpos($path, '/agent/') === 0 || strpos($path, '/cron') === 0 || strpos($path, '/mcp') === 0) {
            return true;
        }
        $skipExact = [
            '/login' => true,
            '/logout' => true,
            '/splash/ack' => true,
            '/likes/mark-viewed' => true,
            '/dashboard' => true,
        ];
        if (isset($skipExact[$pattern]) || isset($skipExact[$path])) {
            return true;
        }
        if ($module === 'core' && strpos($pattern, '/modules') === 0) {
            return true;
        }
        // Skip LongJob / polling endpoints
        $postAction = strtolower(trim((string)($_POST['action'] ?? $_GET['action'] ?? '')));
        if (in_array($postAction, ['tick', 'job_tick', 'status', 'poll'], true)) {
            return true;
        }
        if (preg_match('#/(tick|poll|status|minical|day-stats)$#', $pattern)) {
            return true;
        }
        return false;
    }

    /** @return array{0:string,1:string} */
    private static function inferTargetFromPattern(string $module, string $pattern): array
    {
        $mod = $module !== '' ? $module : 'core';
        $trimmed = trim($pattern, '/');
        $segs = $trimmed !== '' ? explode('/', $trimmed) : [];
        // Remove placeholders & action suffixes (edit, new, view, print)
        $words = [];
        foreach ($segs as $s) {
            if ($s === '' || $s[0] === '{') {
                continue;
            }
            if (in_array($s, ['edit', 'new', 'view', 'print', 'quick'], true)) {
                continue;
            }
            $words[] = str_replace('-', '_', $s);
        }
        $rawEnt = count($words) >= 2 ? $words[1] : ($words[0] ?? $mod);
        $ent = self::singularize($rawEnt);
        $mod = ActivityTargets::normalizeToken($mod, 'core');
        $ent = ActivityTargets::normalizeToken($ent, 'record');
        $asked = EventBus::emit('activity.infer_target', [
            'module' => $mod,
            'pattern' => $pattern,
            'entity' => $ent,
        ]);
        if (is_array($asked) && isset($asked['entity']) && is_string($asked['entity']) && $asked['entity'] !== '') {
            $ent = ActivityTargets::normalizeToken($asked['entity'], $ent);
        }
        if (is_array($asked) && isset($asked['module']) && is_string($asked['module']) && $asked['module'] !== '') {
            $mod = ActivityTargets::normalizeToken($asked['module'], $mod);
        }

        return [$mod, $ent];
    }

    /** @return array{0:string,1:string} */
    private static function mapListId(string $listId): array
    {
        $asked = EventBus::emit('activity.list_target', [
            'list_id' => $listId,
            'module' => '',
            'entity' => '',
        ]);
        if (is_array($asked)) {
            $mod = trim((string)($asked['module'] ?? ''));
            $ent = trim((string)($asked['entity'] ?? ''));
            if ($mod !== '' && $ent !== '') {
                return [
                    ActivityTargets::normalizeToken($mod, 'core'),
                    ActivityTargets::normalizeToken($ent, 'record'),
                ];
            }
        }
        $parts = explode('_', str_replace('.', '_', $listId), 2);
        $mod = ActivityTargets::normalizeToken($parts[0] ?? 'core', 'core');
        $ent = self::singularize($parts[1] ?? $parts[0] ?? 'record');
        return [$mod, ActivityTargets::normalizeToken($ent, 'record')];
    }

    private static function singularize(string $word): string
    {
        if (strlen($word) > 4 && substr($word, -3) === 'ies') {
            return substr($word, 0, -3) . 'y';
        }
        if (strlen($word) > 3 && substr($word, -1) === 's' && substr($word, -2) !== 'ss') {
            return substr($word, 0, -1);
        }
        return $word;
    }

    private static function extractIdFromUrl(string $url): int
    {
        $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
        if ($path !== '' && preg_match('#/(\d+)(?:/edit|/view)?$#', $path, $m)) {
            return (int)$m[1];
        }
        return 0;
    }

    /**
     * @param list<array{user_id:int,ts:int,module:string,entity:string,op:int,entity_id:int,cnt:int,channel:int}> $rows
     */
    private static function persistRows(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        try {
            if (!JournalStore::ready() || !ActivityTargets::tableReady()) {
                return;
            }
            foreach ($rows as $r) {
                $tid = ActivityTargets::resolveId($r['module'], $r['entity']);
                if ($tid < 1 || $r['user_id'] < 1) {
                    continue;
                }
                $channel = (int)$r['channel'];
                JournalStore::insert([
                    'created_at' => date('Y-m-d H:i:s', (int)$r['ts']),
                    'stream' => 'activity',
                    'actor' => $channel === ActivityTargets::CHANNEL_AGENT ? 'agent' : 'human',
                    'user_id' => (int)$r['user_id'],
                    'type' => 'activity.' . ActivityTargets::opCode((int)$r['op']),
                    'severity' => 'info',
                    'ok' => 1,
                ], [
                    'target_id' => $tid,
                    'op' => (int)$r['op'],
                    'entity_id' => (int)$r['entity_id'],
                    'cnt' => max(1, (int)$r['cnt']),
                    'channel' => $channel,
                ]);
            }
        } catch (Throwable $e) {
            // Never disrupt user workflows if activity logging fails.
        }
    }
}
