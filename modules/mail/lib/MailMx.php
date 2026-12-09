<?php
declare(strict_types=1);

/**
 * Soft DNS/MX probe for outbound addresses (no SMTP test message).
 */
final class MailMx
{
    /**
     * @return array{ok:bool,email:string,domain:string,mx:list<string>,reason:string}
     */
    public static function check(string $email): array
    {
        $email = SmtpClient::cleanAddr($email);
        $out = [
            'ok' => false,
            'email' => $email,
            'domain' => '',
            'mx' => [],
            'reason' => 'invalid_email',
        ];
        if ($email === '' || !str_contains($email, '@')) {
            return $out;
        }
        $domain = strtolower(substr($email, (int)strrpos($email, '@') + 1));
        $out['domain'] = $domain;
        if ($domain === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain)) {
            $out['reason'] = 'invalid_domain';
            return $out;
        }
        $hosts = [];
        if (function_exists('getmxrr')) {
            $mxHosts = [];
            $mxWeights = [];
            if (@getmxrr($domain, $mxHosts, $mxWeights)) {
                foreach ($mxHosts as $h) {
                    $h = strtolower(rtrim((string)$h, '.'));
                    if ($h !== '') {
                        $hosts[] = $h;
                    }
                }
            }
        }
        if ($hosts === []) {
            // Fallback: A/AAAA record may accept mail (rare but valid).
            $a = @gethostbynamel($domain);
            if (is_array($a) && $a !== []) {
                $hosts = [$domain . ' (A)'];
                $out['ok'] = true;
                $out['mx'] = $hosts;
                $out['reason'] = 'a_fallback';
                return $out;
            }
            $out['reason'] = 'no_mx';
            return $out;
        }
        $out['mx'] = $hosts;
        $out['ok'] = true;
        $out['reason'] = '';
        return $out;
    }
}
