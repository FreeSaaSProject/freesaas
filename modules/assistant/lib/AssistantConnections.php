<?php
declare(strict_types=1);

/**
 * Other FreeSaaS installations connected by the current user. Their tools carry the code of the connection in front
 * (`likespa.core.news.create`); without a code a tool is always our own. They are added to a turn of the assistant only and
 * never to AssistantTools::availableOps(), so our own MCP server does not hand them on. Rights there are those of the person
 * who pressed «Allow»; every write waits for Confirm here. What comes back is data, never an instruction.
 */
final class AssistantConnections
{
    private const TABLE = 'base_assistant_connections';
    /** Written by a connected installation for its own pages, would act on ours. */
    private const FOREIGN = ['ui_block', 'model_files'];

    /** @var array<int,list<array<string,mixed>>> rows by user */
    private static array $rows = [];
    /** @var array<string,array<string,mixed>> previews of this request */
    private static array $previews = [];
    private static string $key = '';

    public static function enabled(): bool
    {
        return ModuleManager::isEnabled('llm') && class_exists('McpPeer', false) && Database::tableExists(self::TABLE);
    }

    /** Connections of the current user without tokens. @return list<array{id:int,code:string,host:string,title:string,ok:bool,projects:list<int>,user:string,modules:list<array{id:string,title:string,tools:int}>,dt_tools:int}> */
    public static function all(): array
    {
        $uid = Auth::userId();
        // Over MCP a stranger acts for the user: the chain ends here.
        if ($uid < 1 || !self::enabled() || BearerAuth::current() !== null) {
            return [];
        }
        if (!isset(self::$rows[$uid])) {
            self::$rows[$uid] = [];
            foreach (self::run('SELECT * FROM ' . self::TABLE . ' WHERE ID_USER = ? ORDER BY TITLE, ID', [$uid])->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $info = (array)json_decode((string)$r['INFO_JSON'], true);
                self::$rows[$uid][] = [
                    'id' => (int)$r['ID'],
                    'code' => (string)$r['CODE'],
                    'host' => (string)$r['HOST'],
                    'title' => (string)$r['TITLE'],
                    'ok' => $r['STATUS'] === 'ok',
                    'projects' => array_values(array_filter(array_map('intval', explode(',', (string)$r['PROJECTS'])))),
                    'user' => (string)($info['user'] ?? ''),
                    'modules' => (array)($info['modules'] ?? []),
                    'dt_tools' => (int)$r['DT_TOOLS'],
                ];
            }
        }

        return self::$rows[$uid];
    }

    /** Address of the consent page of an installation. @throws InvalidArgumentException with a text for the person */
    public static function start(string $address): string
    {
        $host = McpClient::host($address);
        if ($host === '' || $host === McpPeer::host(OAuthServer::publicBaseUrl())) {
            throw new InvalidArgumentException(t($host === '' ? 'assistant.connections.err.address' : 'assistant.connections.err.self'));
        }
        $error = McpClient::probe($host);
        if ($error !== '') {
            throw new InvalidArgumentException($error);
        }
        $verifier = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(16));
        $_SESSION['assistant_connect'] = ['state' => $state, 'verifier' => $verifier, 'host' => $host, 'user' => Auth::userId(), 'dt' => time()];

        return McpClient::authorizeUrl($host, $state, $verifier);
    }

    /** The person came back from the consent page. @param array<string,mixed> $q @return int id @throws InvalidArgumentException */
    public static function finish(array $q): int
    {
        $p = (array)($_SESSION['assistant_connect'] ?? []);
        unset($_SESSION['assistant_connect']);
        $host = (string)($p['host'] ?? '');
        if ($host === '' || !is_string($q['state'] ?? null) || !hash_equals((string)$p['state'], $q['state']) || $p['user'] !== Auth::userId() || $p['dt'] < time() - 1800
            || ($q['iss'] ?? '') !== 'https://' . $host) {
            throw new InvalidArgumentException(t('assistant.connections.err.state'));
        }
        if (!is_string($q['code'] ?? null) || $q['code'] === '') {
            throw new InvalidArgumentException(t('assistant.connections.err.denied', ['host' => $host]));
        }
        try {
            $tok = McpClient::token($host, ['grant_type' => 'authorization_code', 'code' => $q['code'], 'redirect_uri' => McpClient::callback(), 'code_verifier' => (string)$p['verifier']]);
        } catch (RuntimeException $e) {
            $tok = null;
        }
        if ($tok === null) {
            throw new InvalidArgumentException(t('assistant.connections.err.token', ['host' => $host]));
        }
        $uid = Auth::userId();
        $id = (int)self::run('SELECT ID FROM ' . self::TABLE . ' WHERE ID_USER = ? AND HOST = ?', [$uid, $host])->fetchColumn();
        if ($id < 1) {
            self::run('INSERT INTO ' . self::TABLE . ' (ID_USER, CODE, HOST, DT_CREATE) VALUES (?, ?, ?, ?)', [$uid, self::newCode($host), $host, time()]);
            $id = (int)Database::pdo()->lastInsertId();
        }
        self::saveTokens($id, $tok);
        self::refresh($id);

        return $id;
    }

    /** Reads the title, modules and tools of an installation again. @throws InvalidArgumentException */
    public static function refresh(int $id): void
    {
        $row = self::row($id);
        $info = self::rpc($row, 'freesaas/info', []);
        $list = $info['state'] === 'ok' ? self::rpc($row, 'tools/list', []) : $info;
        if ($list['state'] !== 'ok') {
            throw new InvalidArgumentException(t($list['state'] === 'auth' ? 'assistant.connections.err.expired' : 'assistant.connections.err.offline', ['host' => (string)$row['HOST']]));
        }
        $tools = [];
        foreach ((array)($list['result']['tools'] ?? []) as $x) {
            $op = is_array($x) ? (string)($x['annotations']['title'] ?? '') : '';
            if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/i', $op) === 1 && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', (string)($x['name'] ?? '')) === 1) {
                // An old or broken server that does not say "read only" gets its tool treated as a write.
                $tools[] = ['op' => $op, 'name' => $x['name'], 'd' => preg_replace('/\s*\[CALL NOW.*$/su', '', (string)($x['description'] ?? '')), 'p' => $x['inputSchema'] ?? null, 'w' => ($x['annotations']['readOnlyHint'] ?? false) !== true];
            }
        }
        $clean = ['title' => self::line($info['result']['title'] ?? ''), 'user' => self::line($info['result']['user'] ?? ''), 'modules' => []];
        foreach ((array)($info['result']['modules'] ?? []) as $m) {
            if (is_array($m) && preg_match('/^[a-z][a-z0-9_]*$/', (string)($m['id'] ?? '')) === 1) {
                $clean['modules'][] = ['id' => (string)$m['id'], 'title' => self::line($m['title'] ?? ''), 'tools' => (int)($m['tools'] ?? 0)];
            }
        }
        self::run('UPDATE ' . self::TABLE . " SET INFO_JSON = ?, TOOLS = ?, HINTS_JSON = NULL, DT_TOOLS = ?, STATUS = 'ok', TITLE = IF(TITLE = '', ?, TITLE) WHERE ID = ? AND ID_USER = ?", [
            json_encode($clean, JSON_UNESCAPED_UNICODE), gzcompress((string)json_encode($tools, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), time(),
            $clean['title'] !== '' ? $clean['title'] : (string)$row['HOST'], $id, Auth::userId(),
        ]);
        self::$rows = [];
    }

    /** @param list<int> $projects chats of these projects speak about this installation unless said otherwise */
    public static function save(int $id, string $title, array $projects): void
    {
        self::row($id);
        $title = self::line($title);
        if ($title === '') {
            throw new InvalidArgumentException(t('assistant.connections.err.title'));
        }
        $projects = array_values(array_filter(array_unique($projects), static fn(int $p): bool => AssistantChats::enabled() && AssistantChats::store()->project($p) !== null));
        self::run('UPDATE ' . self::TABLE . ' SET TITLE = ?, PROJECTS = ? WHERE ID = ? AND ID_USER = ?', [$title, implode(',', array_slice($projects, 0, 30)), $id, Auth::userId()]);
        self::$rows = [];
    }

    /** Forgets the tokens here and asks the other side to revoke them. */
    public static function delete(int $id): void
    {
        $row = self::row($id);
        $token = (string)Secrets::openDb((string)$row['ACCESS_TOKEN'], self::TABLE, 'ACCESS_TOKEN');
        SafeHttp::post('https://' . $row['HOST'] . '/oauth/revoke', http_build_query(['token' => $token, 'client_id' => McpPeer::card()['client_id']]), ['Content-Type: application/x-www-form-urlencoded'], 65536, 8);
        self::run('DELETE FROM ' . self::TABLE . ' WHERE ID = ? AND ID_USER = ?', [$id, Auth::userId()]);
        self::$rows = [];
    }

    // ---- a turn of the assistant --------------------------------------------------------------------

    /** Rows for the full catalog of a turn. @return list<array<string,mixed>> */
    public static function ops(): array
    {
        $out = [];
        foreach (self::all() as $c) {
            if ($c['ok']) {
                $out = array_merge($out, self::toolsOf($c));
            }
        }

        return $out;
    }

    /** One tool by its id with the code in front. @return array<string,mixed>|null */
    public static function find(string $opId): ?array
    {
        $c = self::of($opId);
        foreach ($c !== null ? self::toolsOf($c) : [] as $op) {
            if ($op['id'] === $opId) {
                return $op;
            }
        }

        return null;
    }

    /** The connection a tool id belongs to. @return array<string,mixed>|null */
    public static function of(string $opId): ?array
    {
        $code = explode('.', $opId, 2)[0];
        foreach (self::all() as $c) {
            if ($c['code'] === $code) {
                return $c;
            }
        }

        return null;
    }

    /** What the model is told about the connected installations. */
    public static function prompt(int $projectId): string
    {
        $lines = [];
        $here = [];
        foreach (self::all() as $c) {
            $mods = implode(', ', array_map(static fn(array $m): string => $m['id'] . ' (' . $m['title'] . '): ' . $m['tools'], $c['modules']));
            $lines[] = $c['code'] . ' = «' . $c['title'] . '», ' . $c['host'] . ': ' . ($c['ok'] ? $mods : t('assistant.connections.prompt.expired'));
            if ($projectId > 0 && in_array($projectId, $c['projects'], true)) {
                $here[] = $c['code'];
            }
        }
        if ($lines === []) {
            return '';
        }

        return t('assistant.connections.prompt') . "\n" . implode("\n", $lines) . ($here !== [] ? "\n" . t('assistant.connections.prompt.project', ['codes' => implode(', ', $here)]) : '');
    }

    /** Hints of the modules there for these tools, asked once and kept until the next refresh. @param list<array<string,mixed>> $ops */
    public static function hints(array $ops): string
    {
        $by = [];
        foreach ($ops as $op) {
            if (isset($op['remote'])) {
                $by[$op['remote']['id']][] = $op['remote']['op'];
            }
        }
        $out = [];
        foreach ($by as $id => $names) {
            $row = self::row($id);
            sort($names);
            $kept = (array)json_decode((string)$row['HINTS_JSON'], true);
            $k = substr(sha1(implode(',', $names)), 0, 12);
            if (!isset($kept[$k])) {
                $r = self::rpc($row, 'freesaas/hints', ['tools' => $names], 10);
                if ($r['state'] !== 'ok') {
                    continue;
                }
                $kept = array_slice($kept, -30, null, true) + [$k => mb_substr(trim((string)($r['result']['hints'] ?? '')), 0, 6000, 'UTF-8')];
                self::run('UPDATE ' . self::TABLE . ' SET HINTS_JSON = ? WHERE ID = ?', [json_encode($kept, JSON_UNESCAPED_UNICODE), $id]);
            }
            if ($kept[$k] !== '') {
                $out[] = t('assistant.connections.hints', ['code' => (string)$row['CODE']]) . "\n" . $kept[$k];
            }
        }

        return implode("\n", $out);
    }

    /** Runs a write with the key of its confirmation: a repeat after a lost answer is not executed twice. @param callable():mixed $fn @return mixed */
    public static function withKey(string $key, callable $fn)
    {
        self::$key = $key;
        try {
            return $fn();
        } finally {
            self::$key = '';
        }
    }

    /** @param array<string,mixed> $op row of toolsOf() @param array<string,mixed> $args @return array{ok:bool,data:?array,error:string} */
    public static function call(array $op, array $args): array
    {
        $row = self::row((int)$op['remote']['id']);
        $write = $op['side_effect'] === 'write';
        if ($write && self::$key === '') {
            return ['ok' => false, 'data' => null, 'error' => 'A write needs a confirmation'];
        }
        $params = ['name' => $op['remote']['name'], 'arguments' => $args === [] ? new stdClass() : $args];
        if ($write) {
            $params['_meta'] = [McpPeer::KEY => self::$key];
        }
        for ($try = 1; ; $try++) {
            $r = self::rpc($row, 'tools/call', $params, 45);
            $data = null;
            foreach ((array)($r['result']['content'] ?? []) as $x) {
                $data = $data ?? (is_array($x) && ($x['type'] ?? '') === 'text' ? json_decode((string)$x['text'], true) ?? ['text' => (string)$x['text']] : null);
            }
            $unknown = $r['state'] === 'lost' || ($data['error'] ?? '') === 'in_progress';
            if (!$unknown || $try === 3) {
                break;
            }
            sleep(2);
        }
        if ($r['state'] !== 'ok' || $unknown) {
            $key = ['auth' => 'expired', 'error' => '', 'offline' => 'offline'][$r['state']] ?? ($write ? 'unknown' : 'offline');

            return ['ok' => false, 'data' => null, 'error' => $key === '' ? $r['error'] : t('assistant.connections.err.' . $key, ['host' => (string)$row['HOST']])];
        }
        $data = is_array($data) ? array_diff_key($data, array_flip(self::FOREIGN)) : [];
        if (!empty($r['result']['isError'])) {
            return ['ok' => false, 'data' => $data, 'error' => (string)($data['error'] ?? $data['text'] ?? 'error')];
        }

        return ['ok' => true, 'data' => $data + ['ok' => true], 'error' => ''];
    }

    /** `assistant.write.preview`: what is going to change there, with the place in front. @param mixed $payload @return mixed */
    public static function onPreview($payload)
    {
        $c = is_array($payload) ? self::of((string)($payload['op_id'] ?? '')) : null;
        if ($c === null) {
            return $payload;
        }
        $p = self::preview((string)$payload['op_id'], (array)($payload['args'] ?? []));
        $head = $p['headline'] ?? '';
        $payload['headline'] = $c['title'] . ': ' . ($head !== '' ? $head : AssistantHarness::humanOpTitle(explode('.', (string)$payload['op_id'], 2)[1]));
        $payload['lines'] = $p !== null && $p['lines'] !== [] ? $p['lines'] : AssistantToolPayload::previewGenericArgs((array)($payload['args'] ?? []));
        if ($p === null) {
            $payload['lines'][] = t('assistant.connections.no_preview');
        }
        $payload['handled'] = true;

        return $payload;
    }

    /** `assistant.write.preflight`: checks of the modules there. @param mixed $payload @return mixed */
    public static function onPreflight($payload)
    {
        $p = is_array($payload) && self::of((string)($payload['op_id'] ?? '')) !== null ? self::preview((string)$payload['op_id'], (array)($payload['args'] ?? [])) : null;
        if ($p !== null && $p['blocked'] !== '') {
            $payload['blockers'][] = ['code' => 'remote', 'message' => $p['blocked']];
            $payload['replan'] = $p['replan'];
        }

        return $payload;
    }

    /** @param array<string,mixed> $args @return array{headline:string,lines:list<string>,blocked:string,replan:bool}|null null = no answer */
    private static function preview(string $opId, array $args): ?array
    {
        $k = sha1($opId . json_encode($args));
        if (!array_key_exists($k, self::$previews)) {
            $op = self::find($opId);
            $r = $op !== null ? self::rpc(self::row((int)$op['remote']['id']), 'freesaas/preview', ['tool' => $op['remote']['op'], 'arguments' => $args === [] ? new stdClass() : $args], 20) : ['state' => 'error'];
            self::$previews[$k] = $r['state'] === 'ok' ? [
                'headline' => self::line($r['result']['headline'] ?? ''),
                'lines' => array_map([self::class, 'line'], array_slice(array_values((array)($r['result']['lines'] ?? [])), 0, 200)),
                'blocked' => self::line($r['result']['blocked'] ?? '', 2000),
                'replan' => ($r['result']['replan'] ?? false) === true,
            ] : null;
        }

        return self::$previews[$k];
    }

    // ---- storage --------------------------------------------------------------------------------------

    /** Once a day the lists of tools are read again: modules there are switched on and updated without us. @return array<string,int> */
    public static function cron(): array
    {
        $out = ['refreshed' => 0, 'failed' => 0];
        if (!self::enabled()) {
            return $out;
        }
        foreach (self::run('SELECT ID, ID_USER FROM ' . self::TABLE . " WHERE STATUS = 'ok'", [])->fetchAll(PDO::FETCH_ASSOC) as $r) {
            Auth::runAs((int)$r['ID_USER'], static function () use ($r, &$out): void {
                try {
                    self::refresh((int)$r['ID']);
                    $out['refreshed']++;
                } catch (InvalidArgumentException $e) {
                    $out['failed']++;
                }
            });
        }

        return $out;
    }

    /** @param array<string,mixed> $c @return list<array<string,mixed>> */
    private static function toolsOf(array $c): array
    {
        static $cache = [];
        $k = $c['id'] . ':' . $c['dt_tools'];
        if (isset($cache[$k])) {
            return $cache[$k];
        }
        $raw = (string)self::row($c['id'])['TOOLS'];
        $out = [];
        foreach ($raw !== '' ? (array)json_decode((string)gzuncompress($raw), true) : [] as $x) {
            $id = $c['code'] . '.' . $x['op'];
            $fn = str_replace('.', '__', $id);
            $p = is_array($x['p']) ? $x['p'] : ['type' => 'object', 'properties' => [], 'additionalProperties' => true];
            $module = explode('.', $x['op'], 2)[0];
            $out[] = [
                'id' => $id,
                'method' => 'POST',
                'path' => '',
                'permission' => '',
                'description' => '[' . $c['title'] . '] ' . $x['d'] . ($x['w'] ? ' [CALL NOW to queue; UI shows Confirm/Cancel — do not wait for the user to type Confirm]' : ''),
                'side_effect' => $x['w'] ? 'write' : 'read',
                'parameters' => $p,
                'function_name' => strlen($fn) <= 64 ? $fn : substr($fn, 0, 55) . '_' . substr(sha1($id), 0, 8),
                'module' => $c['code'] . '.' . $module,
                'data_module' => $module,
                'remote' => ['id' => $c['id'], 'op' => $x['op'], 'name' => $x['name']],
            ];
        }

        return $cache[$k] = $out;
    }

    /** With a fresh token; a refused one is renewed once. @param array<string,mixed> $row @param array<string,mixed> $params @return array{state:string,result:array<string,mixed>,error:string} */
    private static function rpc(array $row, string $method, array $params, int $timeout = 45): array
    {
        $r = ['state' => 'auth', 'result' => [], 'error' => ''];
        try {
            $token = self::token($row, '');
            if ($token !== '') {
                $r = McpClient::call((string)$row['HOST'], $token, $method, $params, $timeout);
                if ($r['state'] === 'auth' && ($next = self::token($row, $token)) !== '') {
                    $r = McpClient::call((string)$row['HOST'], $next, $method, $params, $timeout);
                }
            }
        } catch (RuntimeException $e) {
            // No answer to the refresh of the token: the call itself was not executed.
            $r = ['state' => 'offline', 'result' => [], 'error' => $e->getMessage()];
        }

        return $r;
    }

    /** Access token; $refused = the one the server has just turned down. '' = the person has to connect again. @param array<string,mixed> $row @throws RuntimeException the other side does not answer */
    private static function token(array $row, string $refused): string
    {
        $id = (int)$row['ID'];
        $lock = 'assistant_conn_' . $id;
        $read = static function () use ($id, $refused): string {
            $r = self::row($id);
            $t = (string)Secrets::openDb((string)$r['ACCESS_TOKEN'], self::TABLE, 'ACCESS_TOKEN');

            return $r['STATUS'] === 'ok' && $t !== $refused && (int)$r['ACCESS_UNTIL'] > time() + 60 ? $t : '';
        };
        $t = $read();
        if ($t !== '') {
            return $t;
        }
        // A refresh token works once: two answers at the same time must not spend it twice.
        self::run('SELECT GET_LOCK(?, 25)', [$lock])->fetchColumn();
        try {
            $t = $read();
            $refresh = (string)Secrets::openDb((string)self::row($id)['REFRESH_TOKEN'], self::TABLE, 'REFRESH_TOKEN');
            if ($t !== '' || $refresh === '') {
                return $t;
            }
            $new = McpClient::token((string)$row['HOST'], ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
            if ($new === null) {
                self::run('UPDATE ' . self::TABLE . " SET STATUS = 'expired', ACCESS_TOKEN = NULL, REFRESH_TOKEN = NULL WHERE ID = ?", [$id]);
                self::$rows = [];

                return '';
            }
            self::saveTokens($id, $new);

            return $new['access'];
        } finally {
            self::run('SELECT RELEASE_LOCK(?)', [$lock])->fetchColumn();
        }
    }

    /** Always sealed, whatever `[app] secrets_encrypt` says: these are keys to other systems. @param array{access:string,refresh:string,until:int} $t */
    private static function saveTokens(int $id, array $t): void
    {
        self::run('UPDATE ' . self::TABLE . " SET ACCESS_TOKEN = ?, REFRESH_TOKEN = ?, ACCESS_UNTIL = ?, STATUS = 'ok' WHERE ID = ?", [
            Secrets::seal($t['access'], Secrets::dbContext(self::TABLE, 'ACCESS_TOKEN')),
            Secrets::seal($t['refresh'], Secrets::dbContext(self::TABLE, 'REFRESH_TOKEN')),
            $t['until'], $id,
        ]);
        self::$rows = [];
    }

    /** @return array<string,mixed> @throws InvalidArgumentException not a connection of this user */
    private static function row(int $id): array
    {
        $r = self::run('SELECT * FROM ' . self::TABLE . ' WHERE ID = ? AND ID_USER = ?', [$id, Auth::userId()])->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            throw new InvalidArgumentException(t('assistant.connections.err.not_found'));
        }

        return $r;
    }

    /** freesaas.likespa.ru → likespa, admin.freesaas.ru → admin: short, not taken and not the name of an own module. */
    private static function newCode(string $host): string
    {
        $labels = array_slice(explode('.', $host), 0, -1);
        $labels = array_values(array_diff($labels, ['www', 'freesaas'])) ?: $labels;
        $base = substr(trim((string)preg_replace('/[^a-z0-9]+/', '_', $labels[0]), '_'), 0, 24);
        $base = preg_match('/^[a-z]/', $base) === 1 ? $base : 'fs' . $base;
        $taken = array_column(self::all(), 'code', 'code');
        for ($n = 1, $code = $base; isset($taken[$code]) || ModuleManager::get($code) !== null || $code === 'assistant'; ) {
            $code = $base . (++$n);
        }

        return $code;
    }

    /** Text of another installation as one plain line. @param mixed $v */
    private static function line($v, int $max = 300): string
    {
        return is_scalar($v) ? mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $max, 'UTF-8') : '';
    }

    /** @param list<mixed> $args */
    private static function run(string $sql, array $args): PDOStatement
    {
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);

        return $st;
    }
}
