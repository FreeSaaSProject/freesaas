<?php
declare(strict_types=1);

/**
 * Talks to `/llm/mcp` of another FreeSaaS: sign-in by our card (see McpPeer), refresh of tokens, JSON-RPC calls.
 * Knows nothing about users and tables; addresses are checked by SafeHttp.
 */
final class McpClient
{
    private const MAX_BYTES = 8 * 1048576;

    /** Host of what a person typed: an address with or without https:// and a path. '' = not an address. */
    public static function host(string $address): string
    {
        $address = trim($address);
        $u = parse_url(preg_match('#^https?://#i', $address) === 1 ? $address : 'https://' . $address);
        $host = is_array($u) && !isset($u['port']) && !isset($u['user']) ? strtolower((string)($u['host'] ?? '')) : '';

        return preg_match('/^(?=.{4,190}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $host) === 1 ? $host : '';
    }

    /** @return string text of an error, '' = a FreeSaaS that understands our card */
    public static function probe(string $host): string
    {
        $r = SafeHttp::get('https://' . $host . '/.well-known/oauth-authorization-server', 65536, 10, 0, ['Accept: application/json']);
        $m = $r['ok'] ? json_decode($r['body'], true) : null;
        if (!is_array($m) || ($m['issuer'] ?? '') !== 'https://' . $host || ($m['token_endpoint'] ?? '') !== 'https://' . $host . '/oauth/token') {
            return t('assistant.connections.err.not_freesaas', ['host' => $host]);
        }

        return empty($m['freesaas_card_supported']) ? t('assistant.connections.err.old', ['host' => $host]) : '';
    }

    /** Address of the consent page. */
    public static function authorizeUrl(string $host, string $state, string $verifier): string
    {
        $card = McpPeer::card();

        return 'https://' . $host . '/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $card['client_id'],
            'redirect_uri' => $card['redirect_uris'][0],
            'scope' => OAuthServer::SCOPE_READ . ' ' . OAuthServer::SCOPE_WRITE,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => 'https://' . $host . '/llm/mcp',
        ]);
    }

    /**
     * @param array<string,string> $grant grant_type with its own fields
     * @return array{access:string,refresh:string,until:int}|null null = refused; throws when there was no answer
     */
    public static function token(string $host, array $grant): ?array
    {
        $r = SafeHttp::post(
            'https://' . $host . '/oauth/token',
            http_build_query($grant + ['client_id' => McpPeer::card()['client_id']]),
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            65536,
            20
        );
        if ($r['http'] === 0 || $r['http'] >= 500 || $r['http'] === 429) {
            throw new RuntimeException($r['error']);
        }
        $d = json_decode($r['body'], true);

        return $r['ok'] && is_array($d) && !empty($d['access_token']) && !empty($d['refresh_token'])
            ? ['access' => (string)$d['access_token'], 'refresh' => (string)$d['refresh_token'], 'until' => time() + max(60, (int)($d['expires_in'] ?? 3600))]
            : null;
    }

    /** @return string address the card returns to */
    public static function callback(): string
    {
        return McpPeer::card()['redirect_uris'][0];
    }

    /**
     * One JSON-RPC call.
     *
     * @param array<string,mixed> $params
     * @return array{state:string,result:array<string,mixed>,error:string} state: ok | auth (token refused) | lost (no answer, may have been executed) | error
     */
    public static function call(string $host, string $token, string $method, array $params, int $timeout = 45): array
    {
        $out = ['state' => 'error', 'result' => [], 'error' => ''];
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new stdClass() : $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $r = SafeHttp::post('https://' . $host . '/llm/mcp', (string)$body, ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $token], self::MAX_BYTES, $timeout);
        if ($r['http'] === 401) {
            return ['state' => 'auth'] + $out;
        }
        $d = json_decode($r['body'], true);
        if (!is_array($d) || (!isset($d['result']) && !isset($d['error']))) {
            return ['state' => 'lost', 'error' => $r['error'] !== '' ? $r['error'] : 'unreadable answer'] + $out;
        }
        if (isset($d['error'])) {
            return ['error' => mb_substr((string)($d['error']['message'] ?? 'error'), 0, 500, 'UTF-8')] + $out;
        }

        return ['state' => 'ok', 'result' => (array)$d['result'], 'error' => ''];
    }
}
