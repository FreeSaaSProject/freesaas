<?php
declare(strict_types=1);

/**
 * One FreeSaaS connected to another over MCP. No keys are entered by hand: every installation publishes a card at
 * CARD_PATH, the other side reads it when a signed-in person opens the consent page (same idea as CIMD of public vendors,
 * but for any domain). A card speaks for its own domain only.
 *
 * On top of the MCP tools such a client gets three methods: what is installed (`freesaas/info`), hints of the modules for
 * chosen tools (`freesaas/hints`) and what a write is going to change (`freesaas/preview`). A write may carry a key
 * (`_meta["freesaas/key"]`): the same key is executed once, a repeat returns the first result.
 */
final class McpPeer
{
    public const PROFILE = 'freesaas';
    public const CARD_PATH = '/.well-known/freesaas-client.json';
    public const CALLBACK_PATH = '/assistant/connections/callback';
    public const KEY = 'freesaas/key';
    private const TABLE = 'base_llm_mcp_writes';
    /** Results are kept this long for a repeat. */
    private const KEEP = 7 * 86400;

    /** Card of this installation. @return array<string,mixed> */
    public static function card(): array
    {
        $base = OAuthServer::publicBaseUrl();

        return [
            'client_id' => $base . self::CARD_PATH,
            'client_name' => 'FreeSaaS ' . self::host($base),
            'client_uri' => $base,
            'redirect_uris' => [$base . self::CALLBACK_PATH],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'software_id' => self::PROFILE,
        ];
    }

    public static function isCard(string $clientId): bool
    {
        $u = parse_url($clientId);

        return is_array($u) && self::host($clientId) !== '' && $clientId === 'https://' . strtolower((string)$u['host']) . self::CARD_PATH
            && !OAuthServer::isLoopbackHost((string)$u['host']) && !SafeHttp::isBlockedHost((string)$u['host']);
    }

    public static function host(string $url): string
    {
        return strtolower((string)parse_url($url, PHP_URL_HOST));
    }

    /**
     * Reads the card for the consent page and stores the client. Only a signed-in person can make the server fetch it.
     *
     * @return array<string,mixed>|null hydrated client row
     */
    public static function client(string $cardUrl): ?array
    {
        if (!self::isCard($cardUrl)) {
            return null;
        }
        if (!OAuthServer::dcrRateAllow('card|' . Auth::userId())) {
            return OAuthClientsRepository::findByClientId($cardUrl);
        }
        $res = SafeHttp::get($cardUrl, 64 * 1024, 8, 0, ['Accept: application/json', 'User-Agent: FreeSaaS-OAuth/1.0']);
        $uris = $res['ok'] ? self::acceptedRedirects($cardUrl, json_decode($res['body'], true)) : [];
        if ($uris === []) {
            return null;
        }
        // The name is made from the domain, not taken from the card: a card can call itself anything.
        $r = OAuthClientsRepository::upsertExternal($cardUrl, 'FreeSaaS ' . self::host($cardUrl), $uris, OAuthServer::SCOPE_READ . ' ' . OAuthServer::SCOPE_WRITE, true);

        return $r['ok'] ? OAuthClientsRepository::findByClientId($cardUrl) : null;
    }

    /** Return addresses of a card that stay on its own domain. @param mixed $card @return list<string> */
    public static function acceptedRedirects(string $cardUrl, $card): array
    {
        if (!is_array($card) || ($card['client_id'] ?? '') !== $cardUrl || ($card['software_id'] ?? '') !== self::PROFILE) {
            return [];
        }
        $own = 'https://' . self::host($cardUrl) . '/';

        return array_values(array_filter(
            is_array($card['redirect_uris'] ?? null) ? $card['redirect_uris'] : [],
            static fn($u): bool => is_string($u) && strncmp($u, $own, strlen($own)) === 0 && strpos($u, '#') === false
        ));
    }

    /**
     * Result of a `freesaas/*` method for the bearer user, null = no such method.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    public static function call(string $method, array $params): ?array
    {
        if ($method === 'freesaas/info') {
            $modules = [];
            foreach (AssistantTools::availableOps() as $op) {
                $id = explode('.', (string)$op['id'], 2)[0];
                $modules[$id] = ($modules[$id] ?? 0) + 1;
            }
            $out = [];
            foreach ($modules as $id => $n) {
                $out[] = ['id' => $id, 'title' => t((string)(ModuleManager::get($id)['name'] ?? $id)), 'tools' => $n];
            }

            return ['title' => trim(SystemRepository::companyName()), 'user' => Auth::displayName(), 'modules' => $out];
        }
        if ($method === 'freesaas/hints') {
            $want = array_flip(array_map('strval', array_filter((array)($params['tools'] ?? []), 'is_scalar')));
            $ops = array_values(array_filter(AssistantTools::availableOps(), static fn(array $op): bool => isset($want[$op['id']])));

            // Group mode leaves out the remarks about tools that are missing here.
            return ['hints' => $ops === [] ? '' : trim(AssistantHarness::scopedHintsForOps($ops, true))];
        }
        if ($method === 'freesaas/preview') {
            $id = (string)($params['tool'] ?? '');
            foreach (AssistantTools::availableOps() as $op) {
                if ($op['id'] === $id && $op['side_effect'] === 'write') {
                    $args = AssistantTools::normalizeArgs($id, is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
                    $p = AssistantHarness::writePreview($id, $args, (string)$op['description']);
                    $check = AssistantWritePreflight::run($id, $args);

                    return [
                        'headline' => $p['headline'],
                        'lines' => array_merge($p['lines'], AssistantWritePreflight::previewLines(['blockers' => []] + $check)),
                        'blocked' => AssistantWritePreflight::blockerText($check),
                        'replan' => $check['replan'],
                    ];
                }
            }

            return ['headline' => '', 'lines' => [], 'blocked' => 'Tool not permitted or unknown: ' . $id];
        }

        return null;
    }

    /**
     * Runs a write once per key.
     *
     * @param array{user_id:int,client_id:string} $ctx
     * @param callable():array{ok:bool,data:?array,error:string} $write
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function once(array $ctx, string $key, string $tool, array $args, callable $write): array
    {
        if ($key === '' || !Database::tableExists(self::TABLE)) {
            return $write();
        }
        $pdo = Database::pdo();
        $hash = hash('sha256', implode("\n", [$ctx['user_id'], $ctx['client_id'], $key]));
        $what = hash('sha256', $tool . "\n" . json_encode($args));
        $pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE DT < ?')->execute([time() - self::KEEP]);
        $st = $pdo->prepare('INSERT IGNORE INTO ' . self::TABLE . ' (KEY_HASH, CALL_HASH, ID_USER, DT) VALUES (?, ?, ?, ?)');
        $st->execute([$hash, $what, $ctx['user_id'], time()]);
        if ($st->rowCount() === 0) {
            $st = $pdo->prepare('SELECT CALL_HASH, RESULT_JSON FROM ' . self::TABLE . ' WHERE KEY_HASH = ?');
            $st->execute([$hash]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            if (($row['CALL_HASH'] ?? '') !== $what) {
                return ['ok' => false, 'data' => null, 'error' => 'This key was used for another call'];
            }
            $done = json_decode((string)($row['RESULT_JSON'] ?? ''), true);

            return is_array($done) ? $done : ['ok' => false, 'data' => ['ok' => false, 'error' => 'in_progress'], 'error' => 'The same write was started earlier and has not reported a result: read the data to see whether it was done'];
        }
        $res = $write();
        $pdo->prepare('UPDATE ' . self::TABLE . ' SET RESULT_JSON = ? WHERE KEY_HASH = ?')->execute([
            (string)json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $hash,
        ]);

        return $res;
    }
}
