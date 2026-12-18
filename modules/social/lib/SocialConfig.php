<?php
declare(strict_types=1);

final class SocialConfig
{
    private const SECRET_FIELDS = ['bot_code', 'telegram_token', 'max_token', 'meta_token'];

    public static function storageRoot(): string
    {
        $root = trim((string)Config::get('social', 'storage_root', 'var/social'));
        if ($root === '') {
            $root = 'var/social';
        }
        if ($root[0] !== '/') {
            $root = rtrim(base_path($root), '/');
        }

        return $root;
    }

    public static function publicBaseUrl(): string
    {
        return rtrim(trim((string)Config::get('social', 'public_base_url', '')), '/');
    }

    /** @return array{app_id:string,app_secret:string,access_token:string} */
    public static function meta(): array
    {
        return [
            'app_id' => trim((string)Config::get('social', 'meta_app_id', '')),
            'app_secret' => trim((string)Config::get('social', 'meta_app_secret', '')),
            'access_token' => trim((string)Config::get('social', 'meta_access_token', '')),
        ];
    }

    public static function metaConfigured(): bool
    {
        return self::meta()['access_token'] !== '';
    }

    private static function secretKey(int $channelId, string $field): string
    {
        return 'channel.' . $channelId . '.' . $field;
    }

    /** @return array<string,string> */
    public static function channelSecrets(int $channelId): array
    {
        if ($channelId < 1) {
            return [];
        }
        $out = [];
        foreach (self::SECRET_FIELDS as $field) {
            $v = trim((string)Config::get('social', self::secretKey($channelId, $field), ''));
            if ($v !== '') {
                $out[$field] = $v;
            }
        }

        return $out;
    }

    public static function channelSecretsConfigured(int $channelId): bool
    {
        return self::channelSecrets($channelId) !== [];
    }

    /** @param array<string,string> $secrets */
    public static function saveChannelSecrets(int $channelId, array $secrets): void
    {
        if ($channelId < 1) {
            return;
        }
        foreach ($secrets as $k => $v) {
            $k = trim((string)$k);
            if (!in_array($k, self::SECRET_FIELDS, true)) {
                continue;
            }
            $v = trim((string)$v);
            if ($v === '' || $v === '********') {
                continue;
            }
            Config::set('social', self::secretKey($channelId, $k), $v);
        }
    }
}
