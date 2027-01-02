<?php
declare(strict_types=1);

/**
 * Compact scope token for handing a configurator draft from one site to another.
 * The token sits in the URL fragment (`#scope=`), so the sending site never receives it
 * on the server. `z` is raw deflate, `j` is plain JSON; both are base64url.
 */
final class ConfiguratorScope
{
    public const OTHER_MAX = 2000;

    /**
     * @param array{industry?:string,items?:array<string,string>,other?:string,from?:string} $scope
     */
    public static function pack(array $scope): string
    {
        $json = json_encode(self::normalize($scope), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return '';
        }
        $raw = gzdeflate($json, 9);
        if (is_string($raw) && strlen($raw) < strlen($json)) {
            return 'z' . self::b64($raw);
        }

        return 'j' . self::b64($json);
    }

    /** @return array{v:int,industry:string,items:array<string,string>,other:string,from:string}|null */
    public static function unpack(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 16000) {
            return null;
        }
        $kind = $token[0];
        $bin = self::unb64(substr($token, 1));
        if ($bin === null) {
            return null;
        }
        if ($kind === 'z') {
            $json = @gzinflate($bin);
        } elseif ($kind === 'j') {
            $json = $bin;
        } else {
            return null;
        }
        if (!is_string($json) || $json === '') {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) ? self::normalize($data) : null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array{v:int,industry:string,items:array<string,string>,other:string,from:string}
     */
    public static function normalize(array $data): array
    {
        $items = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $id => $queue) {
            $id = (string)$id;
            $queue = is_string($queue) ? $queue : '';
            if ($id !== '' && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $id) && in_array($queue, ConfiguratorEngine::QUEUES, true)) {
                $items[$id] = $queue;
            }
        }
        $other = trim((string)($data['other'] ?? ''));
        if (mb_strlen($other) > self::OTHER_MAX) {
            $other = mb_substr($other, 0, self::OTHER_MAX);
        }
        $from = strtolower(trim((string)($data['from'] ?? '')));
        if (!preg_match('/^[a-z0-9.-]{1,120}(?::[0-9]{1,5})?$/', $from)) {
            $from = '';
        }
        $industry = strtolower(trim((string)($data['industry'] ?? '')));
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $industry)) {
            $industry = '';
        }

        return ['v' => 1, 'industry' => $industry, 'items' => $items, 'other' => $other, 'from' => $from];
    }

    /** Absolute http(s) address of another site's configurator; '' when empty or unusable. */
    public static function handoffUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://[^\s"<>]+$#i', $url)) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }

        return $url;
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        $text = strtr($text, '-_', '+/');
        $pad = strlen($text) % 4;
        if ($pad > 0) {
            $text .= str_repeat('=', 4 - $pad);
        }
        $bin = base64_decode($text, true);

        return is_string($bin) ? $bin : null;
    }
}
