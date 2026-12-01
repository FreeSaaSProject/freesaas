<?php
declare(strict_types=1);

/**
 * Central registry of bot identities (token + webhook secret + purposes).
 *
 * Storage: cfg/modules/bots.ini [bots] keys `bot.<code>.<platform>.<field>` where field is
 * audience|title|token|webhook_secret|purposes. Legacy channels staff_<platform>_* and
 * client_<platform>_* (BotsConfig) appear as virtual generic bots with codes `staff` / `client`, so existing webhook URLs and
 * callers of BotsConfig::channel() keep working.
 *
 * A bot is generic when purposes is empty or contains `*` — it serves every plugin without a
 * `purpose`. A dedicated bot (purposes=ai_employees) serves only plugins registered with a
 * matching `purpose`. Modules declare purposes through EventBus `bots.purposes.collect`.
 */
final class BotRegistry
{
    public const LEGACY_CODES = ['staff', 'client'];
    public const GENERIC = '*';

    private const PREFIX = 'bot.';

    public static function validCode(string $code): bool
    {
        // ≤16: base_bot_webhook_updates.channel / link-code throttle columns are VARCHAR(16).
        return preg_match('/^[a-z0-9][a-z0-9-]{0,15}$/', $code) === 1;
    }

    public static function isLegacyCode(string $code): bool
    {
        return in_array($code, self::LEGACY_CODES, true);
    }

    private static function key(string $code, string $platform, string $field): string
    {
        return self::PREFIX . $code . '.' . $platform . '.' . $field;
    }

    /**
     * @return array{code:string,platform:string,audience:string,title:string,token:string,webhook_secret:string,purposes:list<string>,legacy:bool}|null
     */
    public static function channel(string $code, string $platform): ?array
    {
        $code = strtolower(trim($code));
        $platform = strtolower(trim($platform));
        if (!in_array($platform, BotsConfig::PLATFORMS, true)) {
            return null;
        }
        if (self::isLegacyCode($code)) {
            $ch = BotsConfig::channel($code, $platform);
            if ($ch === null) {
                return null;
            }
            return [
                'code' => $code,
                'platform' => $platform,
                'audience' => $code,
                'title' => $code,
                'token' => $ch['token'],
                'webhook_secret' => $ch['webhook_secret'],
                'purposes' => [self::GENERIC],
                'legacy' => true,
            ];
        }
        if (!self::validCode($code)) {
            return null;
        }
        $audience = strtolower(trim((string)Config::get('bots', self::key($code, $platform, 'audience'), '')));
        if (!in_array($audience, BotsConfig::AUDIENCES, true)) {
            return null;
        }
        return [
            'code' => $code,
            'platform' => $platform,
            'audience' => $audience,
            'title' => trim((string)Config::get('bots', self::key($code, $platform, 'title'), '')),
            'token' => trim((string)Config::get('bots', self::key($code, $platform, 'token'), '')),
            'webhook_secret' => trim((string)Config::get('bots', self::key($code, $platform, 'webhook_secret'), '')),
            'purposes' => self::parsePurposes((string)Config::get('bots', self::key($code, $platform, 'purposes'), '')),
            'legacy' => false,
        ];
    }

    /** @return list<array{code:string,platform:string,audience:string,title:string,token:string,webhook_secret:string,purposes:list<string>,legacy:bool}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::LEGACY_CODES as $code) {
            foreach (BotsConfig::PLATFORMS as $platform) {
                $row = self::channel($code, $platform);
                if ($row !== null) {
                    $out[] = $row;
                }
            }
        }
        $seen = [];
        foreach (array_keys(Config::section('bots')) as $k) {
            $k = (string)$k;
            if (strncmp($k, self::PREFIX, strlen(self::PREFIX)) !== 0) {
                continue;
            }
            $parts = explode('.', substr($k, strlen(self::PREFIX)));
            if (count($parts) !== 3 || $parts[2] !== 'audience') {
                continue;
            }
            $id = $parts[0] . '.' . $parts[1];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $row = self::channel($parts[0], $parts[1]);
            if ($row !== null) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function parsePurposes(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $p = strtolower(trim($p));
            if ($p !== '' && preg_match('/^(\*|[a-z][a-z0-9_]*)$/', $p) === 1 && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** @param array{purposes:list<string>} $bot */
    public static function isGeneric(array $bot): bool
    {
        $p = $bot['purposes'] ?? [];
        return $p === [] || in_array(self::GENERIC, $p, true);
    }

    /**
     * Dedicated (non-generic) bot with a token that serves $purpose on $platform.
     *
     * @return array{code:string,platform:string,audience:string,title:string,token:string,webhook_secret:string,purposes:list<string>,legacy:bool}|null
     */
    public static function forPurpose(string $purpose, string $platform): ?array
    {
        $purpose = strtolower(trim($purpose));
        $platform = strtolower(trim($platform));
        if ($purpose === '') {
            return null;
        }
        foreach (self::all() as $bot) {
            if ($bot['platform'] !== $platform || $bot['token'] === '' || $bot['legacy']) {
                continue;
            }
            if (!self::isGeneric($bot) && in_array($purpose, $bot['purposes'], true)) {
                return $bot;
            }
        }
        return null;
    }

    /**
     * Bot to use for a purpose: dedicated bot, else the legacy audience bot with a token.
     *
     * @return array{code:string,platform:string,audience:string,title:string,token:string,webhook_secret:string,purposes:list<string>,legacy:bool}|null
     */
    public static function resolve(string $purpose, string $platform, string $audience = 'staff'): ?array
    {
        $bot = self::forPurpose($purpose, $platform);
        if ($bot !== null) {
            return $bot;
        }
        $fallback = self::channel(strtolower(trim($audience)), $platform);
        return ($fallback !== null && $fallback['token'] !== '') ? $fallback : null;
    }

    /** Resolve bot code for a row/option: explicit code, else purpose, else empty (legacy by audience). */
    public static function codeFor(string $explicit, string $purpose, string $platform): string
    {
        $explicit = strtolower(trim($explicit));
        if ($explicit !== '') {
            return $explicit;
        }
        $bot = self::forPurpose($purpose, $platform);
        return $bot !== null ? $bot['code'] : '';
    }

    /**
     * May this plugin run for the bot that received the update?
     *
     * @param array<string,mixed> $plugin
     */
    public static function pluginAllowed(array $plugin, string $botCode, string $platform): bool
    {
        if ($botCode === '') {
            return true;
        }
        $bot = self::channel($botCode, $platform);
        if ($bot === null) {
            return true;
        }
        $purpose = trim((string)($plugin['purpose'] ?? ''));
        $generic = self::isGeneric($bot);
        if ($purpose === '') {
            return $generic;
        }
        if (in_array($purpose, $bot['purposes'], true)) {
            return true;
        }
        // Generic bot serves a purposed plugin only until a dedicated bot is pinned to it.
        return $generic && self::forPurpose($purpose, $platform) === null;
    }

    /**
     * Purposes declared by modules.
     *
     * @return array<string,array{label:string,module:string}>
     */
    public static function purposeCatalog(): array
    {
        $res = EventBus::emit('bots.purposes.collect', ['purposes' => []]);
        $out = [];
        $list = is_array($res) && is_array($res['purposes'] ?? null) ? $res['purposes'] : [];
        foreach ($list as $id => $meta) {
            $id = strtolower(trim((string)$id));
            if ($id === '' || !is_array($meta) || preg_match('/^[a-z][a-z0-9_]*$/', $id) !== 1) {
                continue;
            }
            $out[$id] = [
                'label' => (string)($meta['label'] ?? ''),
                'module' => (string)($meta['module'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Create/update a dedicated bot. Token/secret are left unchanged when empty or masked.
     *
     * @param array<string,mixed> $fields audience,title,token,webhook_secret,purposes(string|list)
     */
    public static function save(string $code, string $platform, array $fields): void
    {
        $code = strtolower(trim($code));
        $platform = strtolower(trim($platform));
        if (self::isLegacyCode($code) || !self::validCode($code)) {
            throw new InvalidArgumentException('invalid bot code');
        }
        if (!in_array($platform, BotsConfig::PLATFORMS, true)) {
            throw new InvalidArgumentException('platform must be telegram|max');
        }
        $existing = self::channel($code, $platform);
        $audience = strtolower(trim((string)($fields['audience'] ?? ($existing['audience'] ?? 'staff'))));
        if (!in_array($audience, BotsConfig::AUDIENCES, true)) {
            throw new InvalidArgumentException('audience must be staff|client');
        }
        Config::set('bots', self::key($code, $platform, 'audience'), $audience);
        if (array_key_exists('title', $fields)) {
            Config::set('bots', self::key($code, $platform, 'title'), mb_substr(trim((string)$fields['title']), 0, 80));
        }
        if (array_key_exists('purposes', $fields)) {
            $p = $fields['purposes'];
            $list = is_array($p) ? self::parsePurposes(implode(',', array_map('strval', $p))) : self::parsePurposes((string)$p);
            Config::set('bots', self::key($code, $platform, 'purposes'), implode(',', $list));
        }
        if (array_key_exists('token', $fields)) {
            $raw = trim((string)$fields['token']);
            if ($raw !== '' && !self::looksMasked($raw)) {
                Config::set('bots', self::key($code, $platform, 'token'), $raw);
            }
        }
        if (array_key_exists('webhook_secret', $fields)) {
            $raw = trim((string)$fields['webhook_secret']);
            if ($raw !== '' && !self::looksMasked($raw)) {
                Config::set('bots', self::key($code, $platform, 'webhook_secret'), $raw);
            }
        }
        $fresh = self::channel($code, $platform);
        if ($fresh !== null && $fresh['token'] !== '' && $fresh['webhook_secret'] === '') {
            self::setSecret($code, $platform, BotsConfig::generateWebhookSecret());
        }
    }

    public static function delete(string $code, string $platform): void
    {
        $code = strtolower(trim($code));
        $platform = strtolower(trim($platform));
        if (self::isLegacyCode($code) || !self::validCode($code)
            || !in_array($platform, BotsConfig::PLATFORMS, true)
        ) {
            throw new InvalidArgumentException('invalid bot code');
        }
        foreach (['audience', 'title', 'token', 'webhook_secret', 'purposes'] as $f) {
            Config::set('bots', self::key($code, $platform, $f), '');
        }
    }

    public static function setSecret(string $code, string $platform, string $secret): void
    {
        $code = strtolower(trim($code));
        if (self::isLegacyCode($code)) {
            Config::set('bots', $code . '_' . $platform . '_webhook_secret', $secret);
            return;
        }
        Config::set('bots', self::key($code, $platform, 'webhook_secret'), $secret);
    }

    public static function webhookPath(string $code, string $platform): string
    {
        return '/bots/webhook/' . $platform . '/' . $code;
    }

    /**
     * Rows for settings UI / agent API (secrets masked).
     *
     * @return list<array<string,mixed>>
     */
    public static function listForUi(): array
    {
        $out = [];
        foreach (self::all() as $bot) {
            $out[] = [
                'code' => $bot['code'],
                'platform' => $bot['platform'],
                'audience' => $bot['audience'],
                'title' => $bot['title'],
                'legacy' => $bot['legacy'],
                'has_token' => $bot['token'] !== '',
                'token_masked' => BotsConfig::maskSecret($bot['token']),
                'has_secret' => $bot['webhook_secret'] !== '',
                'purposes' => $bot['purposes'],
                'generic' => self::isGeneric($bot),
                'webhook_path' => self::webhookPath($bot['code'], $bot['platform']),
            ];
        }
        return $out;
    }

    private static function looksMasked(string $raw): bool
    {
        return strpos($raw, '…') !== false
            || strpos($raw, '...') !== false
            || strpos($raw, '•') !== false
            || preg_match('/^\*+$/', $raw) === 1;
    }
}
