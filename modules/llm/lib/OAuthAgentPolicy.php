<?php
declare(strict_types=1);

/**
 * Which AI agents (ChatGPT, Claude, Cursor, …) may connect to this instance over OAuth/MCP.
 *
 * `OAuthServer` knows what is technically trusted (vendor hosts, pinned CIMD documents, native callbacks).
 * This class groups that into named agent profiles and lets a superadmin allow only some of them.
 * Manually registered clients (created by staff on /llm/oauth) are not profiled: they are governed by
 * their own `enabled` flag. One gate (`gate()`) is used by authorize, token (incl. refresh), registration
 * and every bearer request, so switching an agent off also stops its existing tokens at once.
 *
 * `[llm] oauth_agents_allowed`: absent or `*` = every profile (legacy behaviour); `none` = no profile;
 * otherwise a comma list of profile ids.
 */
final class OAuthAgentPolicy
{
    public const LOCAL = 'local_app';
    public const MANUAL = 'manual';
    public const KEY = 'oauth_agents_allowed';

    /**
     * Profile catalog. `hosts`: redirect/CIMD host suffixes; `cimd`: pinned client-metadata URLs;
     * `native`: exact native callbacks. Every host/URL trusted by OAuthServer must appear here
     * (checked by bin/check-sec-agents.php), so a new vendor cannot be added without a switch.
     *
     * @return array<string,array{name:string,hosts:list<string>,cimd:list<string>,native:list<string>}>
     */
    public static function profiles(): array
    {
        return [
            'chatgpt' => ['name' => 'ChatGPT', 'hosts' => ['chatgpt.com', 'openai.com', 'oaistatic.com'], 'cimd' => ['https://chatgpt.com/oauth/client.json'], 'native' => []],
            'codex' => ['name' => 'Codex', 'hosts' => [], 'cimd' => ['https://chatgpt.com/oauth/codex/client.json'], 'native' => []],
            'claude' => ['name' => 'Claude', 'hosts' => ['claude.ai', 'claude.com', 'anthropic.com'], 'cimd' => ['https://claude.ai/oauth/mcp-oauth-client-metadata'], 'native' => []],
            'claude_code' => ['name' => 'Claude Code', 'hosts' => [], 'cimd' => ['https://claude.ai/oauth/claude-code-oauth-client-metadata'], 'native' => []],
            'grok' => ['name' => 'Grok', 'hosts' => ['grok.com', 'x.ai'], 'cimd' => [], 'native' => []],
            'antigravity' => ['name' => 'Google Antigravity', 'hosts' => ['antigravity.google', 'antigravity.google.com'], 'cimd' => ['https://antigravity.google/oauth/client-metadata.json'], 'native' => []],
            'cursor' => ['name' => 'Cursor', 'hosts' => ['cursor.com'], 'cimd' => ['https://cursor.com/oauth/mcp-client.json'], 'native' => ['cursor://anysphere.cursor-mcp/oauth/callback']],
            'vscode' => ['name' => 'Visual Studio Code', 'hosts' => ['vscode.dev'], 'cimd' => ['https://vscode.dev/oauth/client-metadata.json'], 'native' => []],
            'copilot' => ['name' => 'GitHub Copilot', 'hosts' => [], 'cimd' => ['https://github.com/copilot/desktop/client-metadata.json', 'https://github.com/copilot/cli/client-metadata.json'], 'native' => ['github-app://oauth/callback']],
            'zed' => ['name' => 'Zed', 'hosts' => ['zed.dev'], 'cimd' => ['https://zed.dev/oauth/client-metadata.json'], 'native' => []],
            'goose' => ['name' => 'goose', 'hosts' => ['goose-docs.ai'], 'cimd' => ['https://goose-docs.ai/oauth/client-metadata.json'], 'native' => []],
            'opencode' => ['name' => 'opencode', 'hosts' => ['opencode.ai'], 'cimd' => ['https://opencode.ai/oauth/opencode/client.json'], 'native' => []],
            'kiro' => ['name' => 'Kiro', 'hosts' => ['kiro.dev'], 'cimd' => ['https://kiro.dev/oauth/client-metadata.json'], 'native' => []],
            'pi' => ['name' => 'pi', 'hosts' => ['pi.dev'], 'cimd' => ['https://pi.dev/oauth/client.json'], 'native' => []],
            'hermes' => ['name' => 'Hermes Agent', 'hosts' => ['nousresearch.github.io'], 'cimd' => ['https://nousresearch.github.io/hermes-agent/docs/oauth/client-metadata.json'], 'native' => []],
            'alice' => ['name' => 'Yandex Alice', 'hosts' => ['alice.yandex.ru'], 'cimd' => [], 'native' => []],
            // Another FreeSaaS, recognised by the card on its own domain (McpPeer).
            McpPeer::PROFILE => ['name' => '', 'hosts' => [], 'cimd' => [], 'native' => []],
            // Any other program on the same machine as the user (callback on 127.0.0.1 / localhost).
            self::LOCAL => ['name' => '', 'hosts' => [], 'cimd' => [], 'native' => []],
        ];
    }

    /** @return list<string> ids */
    public static function profileIds(): array
    {
        return array_keys(self::profiles());
    }

    /** Display name; profiles without a brand are translated. */
    public static function profileName(string $id): string
    {
        if ($id === self::LOCAL) {
            return t('llm.agents.profile.local_app');
        }
        if ($id === McpPeer::PROFILE) {
            return t('llm.agents.profile.freesaas');
        }
        if ($id === self::MANUAL) {
            return t('llm.agents.profile.manual');
        }

        return (string)(self::profiles()[$id]['name'] ?? $id);
    }

    /**
     * Allowed profile ids, or null when everything is allowed (default / legacy).
     *
     * @return list<string>|null
     */
    public static function allowed(): ?array
    {
        $raw = trim((string)Config::get('llm', self::KEY, '*'));
        if ($raw === '' || $raw === '*') {
            return null;
        }
        if (strtolower($raw) === 'none') {
            return [];
        }
        $known = self::profileIds();
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $p = strtolower(trim($p));
            if ($p !== '' && in_array($p, $known, true)) {
                $out[] = $p;
            }
        }

        return array_values(array_unique($out));
    }

    public static function restricted(): bool
    {
        return self::allowed() !== null;
    }

    /** @param list<string>|null $ids null = allow all */
    public static function save(?array $ids): void
    {
        if ($ids === null) {
            $value = '*';
        } else {
            $known = self::profileIds();
            $ids = array_values(array_unique(array_filter(
                array_map(static fn ($v): string => strtolower(trim((string)$v)), $ids),
                static fn (string $v): bool => in_array($v, $known, true)
            )));
            $value = $ids === [] ? 'none' : implode(',', $ids);
        }
        Config::set('llm', self::KEY, $value);
    }

    private static function hostProfile(string $host): string
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return '';
        }
        foreach (self::profiles() as $id => $p) {
            foreach ($p['hosts'] as $suf) {
                if ($host === $suf || substr($host, -strlen('.' . $suf)) === '.' . $suf) {
                    return $id;
                }
            }
        }

        return '';
    }

    /** Profile of one redirect URI, '' when it belongs to none. */
    public static function uriProfile(string $uri): string
    {
        $uri = trim($uri);
        foreach (self::profiles() as $id => $p) {
            foreach ($p['native'] as $n) {
                if (hash_equals($n, $uri)) {
                    return $id;
                }
            }
        }
        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        if (OAuthServer::isLoopbackHost($host)) {
            return self::LOCAL;
        }

        return self::hostProfile($host);
    }

    /** Profile of a client_id that is a CIMD URL: pinned document first, then its host. */
    public static function clientIdProfile(string $clientId): string
    {
        $clientId = trim($clientId);
        foreach (self::profiles() as $id => $p) {
            if (in_array($clientId, $p['cimd'], true)) {
                return $id;
            }
        }
        if (McpPeer::isCard($clientId)) {
            return McpPeer::PROFILE;
        }
        if (preg_match('#^https://#i', $clientId)) {
            $host = parse_url($clientId, PHP_URL_HOST);

            return is_string($host) ? self::hostProfile($host) : '';
        }

        return '';
    }

    /**
     * Profiles a client belongs to; ['manual'] for staff-registered clients.
     * An empty string in the list means a redirect URI that matches no profile.
     *
     * @param array<string,mixed> $client hydrated client row (client_id, redirect_uris)
     * @return list<string>
     */
    public static function classify(array $client): array
    {
        $cid = trim((string)($client['client_id'] ?? ''));
        $isUrl = (bool)preg_match('#^https://#i', $cid);
        $isDcr = strncmp($cid, 'fs_dcr_', 7) === 0;
        if (!$isUrl && !$isDcr) {
            return [self::MANUAL];
        }
        if ($isUrl) {
            $p = self::clientIdProfile($cid);

            return [$p];
        }
        $uris = is_array($client['redirect_uris'] ?? null) ? $client['redirect_uris'] : [];
        $out = [];
        foreach ($uris as $u) {
            $out[] = self::uriProfile((string)$u);
        }

        return $out === [] ? [''] : array_values(array_unique($out));
    }

    /** @return array{ok:bool,reason:string,profiles:list<string>} */
    public static function check(array $client): array
    {
        $profiles = self::classify($client);
        $allowed = self::allowed();
        if ($allowed === null || $profiles === [self::MANUAL]) {
            return ['ok' => true, 'reason' => '', 'profiles' => $profiles];
        }
        foreach ($profiles as $p) {
            if ($p === '') {
                return ['ok' => false, 'reason' => 'unclassified', 'profiles' => $profiles];
            }
            if (!in_array($p, $allowed, true)) {
                return ['ok' => false, 'reason' => 'agent_not_allowed', 'profiles' => $profiles];
            }
        }

        return ['ok' => true, 'reason' => '', 'profiles' => $profiles];
    }

    /**
     * Single decision point. Denials are published (`llm.oauth.client_denied`), at most once per
     * client/stage/5 minutes so a retrying agent cannot flood the journal.
     *
     * @param array<string,mixed> $client
     */
    public static function gate(array $client, string $stage): bool
    {
        $res = self::check($client);
        if ($res['ok']) {
            return true;
        }
        $cid = (string)($client['client_id'] ?? '');
        if (self::throttleDenied($cid . '|' . $stage)) {
            EventBus::emit('llm.oauth.client_denied', [
                'client_id' => $cid,
                'client_name' => (string)($client['name'] ?? ''),
                'stage' => $stage,
                'reason' => $res['reason'],
                'profiles' => implode(',', array_filter($res['profiles'])),
            ]);
        }

        return false;
    }

    private static function throttleDenied(string $key): bool
    {
        $dir = base_path('var/llm');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return true;
        }
        $file = $dir . '/oauth-denied-' . substr(hash('sha256', $key), 0, 16);
        $t = is_file($file) ? (int)@filemtime($file) : 0;
        if ($t > 0 && time() - $t < 300) {
            return false;
        }
        @touch($file);

        return true;
    }

    /**
     * Matrix for the UI/agents: one row per profile with the number of registered clients and live connections.
     *
     * @return list<array{id:string,name:string,allowed:bool,clients:int,connections:int}>
     */
    public static function matrix(): array
    {
        $allowed = self::allowed();
        $clients = array_fill_keys(self::profileIds(), 0);
        $conns = $clients;
        $clients[self::MANUAL] = 0;
        $conns[self::MANUAL] = 0;
        $byCid = [];
        foreach (OAuthClientsRepository::listAll() as $c) {
            $byCid[(string)$c['client_id']] = $c;
            foreach (array_unique(array_filter(self::classify($c))) as $p) {
                $clients[$p] = ($clients[$p] ?? 0) + 1;
            }
        }
        foreach (OAuthTokensRepository::listActiveConnections() as $conn) {
            $c = $byCid[(string)$conn['client_id']] ?? ['client_id' => $conn['client_id'], 'redirect_uris' => []];
            foreach (array_unique(array_filter(self::classify($c))) as $p) {
                $conns[$p] = ($conns[$p] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach (self::profileIds() as $id) {
            $rows[] = [
                'id' => $id,
                'name' => self::profileName($id),
                'allowed' => $allowed === null || in_array($id, $allowed, true),
                'clients' => (int)($clients[$id] ?? 0),
                'connections' => (int)($conns[$id] ?? 0),
            ];
        }

        return $rows;
    }

    /** Revoke live grants of clients the current policy no longer allows. @return int revoked grants */
    public static function revokeDisallowed(): int
    {
        if (!self::restricted()) {
            return 0;
        }
        $byCid = [];
        foreach (OAuthClientsRepository::listAll() as $c) {
            $byCid[(string)$c['client_id']] = $c;
        }
        $n = 0;
        foreach (OAuthTokensRepository::listActiveConnections() as $conn) {
            $c = $byCid[(string)$conn['client_id']] ?? ['client_id' => (string)$conn['client_id'], 'redirect_uris' => []];
            if (!self::check($c)['ok'] && OAuthTokensRepository::revokeById((int)$conn['id'])) {
                $n++;
            }
        }

        return $n;
    }
}
