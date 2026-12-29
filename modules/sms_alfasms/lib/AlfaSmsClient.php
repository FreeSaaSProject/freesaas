<?php
declare(strict_types=1);

/**
 * AlfaSMS / ProstoSMS-compatible gateway: push_msg, get_msg_report, get_profile.
 * Token auth (`key`). IP allow-list is configured in the aggregator cabinet.
 */
final class AlfaSmsClient
{
    private const BASE = 'https://ssl.bs00.ru/';

    /**
     * @param array<string,mixed> $opts
     * @return array{ok:bool,id:string,error:string}
     */
    public function send(string $phone, string $text, array $opts = []): array
    {
        $auth = self::auth();
        if ($auth === []) {
            return ['ok' => false, 'id' => '', 'error' => 'alfasms credentials missing'];
        }
        $q = $auth + [
            'method' => 'push_msg',
            'format' => 'json',
            'phone' => $phone,
            'text' => $text,
            'sender_name' => trim((string)($opts['sender'] ?? self::cfg('sender'))),
        ];
        $res = self::get($q);
        $err = (int)($res['response']['msg']['err_code'] ?? $res['msg']['err_code'] ?? -1);
        $id = (string)($res['response']['data']['id'] ?? $res['data']['id'] ?? '');
        $ok = $err === 0;
        return ['ok' => $ok, 'id' => $id, 'error' => $ok ? '' : (string)($res['response']['msg']['text'] ?? $res['msg']['text'] ?? 'send failed')];
    }

    /** @return array{state:string,error:string} */
    public function status(string $id): array
    {
        $res = self::get(self::auth() + ['method' => 'get_msg_report', 'format' => 'json', 'id' => $id]);
        $state = (string)($res['response']['data']['state_text'] ?? $res['data']['state'] ?? '');
        $map = ['доставлено' => 'delivered', 'delivered' => 'delivered'];
        return ['state' => $map[mb_strtolower($state)] ?? $state, 'error' => ''];
    }

    /** @return array<string,mixed> */
    public function balance(): array
    {
        return self::get(self::auth() + ['method' => 'get_profile', 'format' => 'json']);
    }

    /** @return array<string,string> */
    private static function auth(): array
    {
        $key = self::cfg('api_key');
        if ($key === '') {
            $key = self::cfg('key');
        }
        if ($key !== '') {
            return ['key' => $key];
        }
        $email = self::cfg('email');
        $password = self::cfg('password');
        if ($email !== '' && $password !== '') {
            return ['email' => $email, 'password' => $password];
        }
        return [];
    }

    private static function cfg(string $key): string
    {
        $v = trim((string)Config::get('sms_alfasms', $key, ''));
        if ($v === '') {
            $v = trim((string)Config::get('sms', 'alfasms_' . $key, ''));
        }
        if ($v === '' && $key === 'api_key') {
            $v = trim((string)Config::get('sms', 'alfasms_key', ''));
        }
        return $v;
    }

    /**
     * @param array<string,string> $q
     * @return array<string,mixed>
     */
    private static function get(array $q): array
    {
        $url = self::BASE . '?' . http_build_query($q);
        $resp = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20]]));
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        return is_array($decoded) ? $decoded : ['msg' => ['err_code' => 1, 'text' => 'bad response']];
    }
}
