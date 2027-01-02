<?php
declare(strict_types=1);

/**
 * HS512 JWT for MEDODS API v2.
 * Token lifetime must stay ≤ 64 seconds (iat < exp && exp - iat ≤ 64).
 */
final class MedodsJwt
{
    public static function token(string $identity, string $secret, int $ttl = 60): string
    {
        $ttl = max(1, min(64, $ttl));
        $now = time();
        $header = self::b64url('{"alg":"HS512","typ":"JWT"}');
        $payload = [
            'iss' => $identity,
            'iat' => $now,
            'exp' => $now + $ttl,
        ];
        $body = self::b64url((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = self::b64url(hash_hmac('sha512', $header . '.' . $body, $secret, true));
        return $header . '.' . $body . '.' . $sig;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
