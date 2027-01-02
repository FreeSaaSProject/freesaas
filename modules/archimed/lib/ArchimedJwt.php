<?php
declare(strict_types=1);

/**
 * HS256 JWT for ArchiMed+ API v5.
 * Vendor sample uses plain base64_encode; RFC 7515 requires base64url — this class uses base64url.
 */
final class ArchimedJwt
{
    public static function token(string $apiId, string $secret, int $ttl = 3600, int $userId = 0): string
    {
        $header = self::b64url('{"alg":"HS256","typ":"JWT"}');
        $payload = ['iss' => $apiId, 'exp' => time() + max(60, $ttl)];
        if ($userId > 0) {
            $payload['user_id'] = $userId;
        }
        $body = self::b64url((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = self::b64url(hash_hmac('sha256', $header . '.' . $body, $secret, true));
        return $header . '.' . $body . '.' . $sig;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
