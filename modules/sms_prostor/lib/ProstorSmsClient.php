<?php
declare(strict_types=1);

/** Prostor-SMS JSON V2: send / status / balance. */
final class ProstorSmsClient
{
    private const BASE = 'https://api.prostor-sms.ru/messages/v2/';

    /**
     * @param array<string,mixed> $opts
     * @return array{ok:bool,id:string,error:string}
     */
    public function send(string $phone, string $text, array $opts = []): array
    {
        $login = self::cfg('login');
        $password = self::cfg('password');
        if ($login === '' || $password === '') {
            return ['ok' => false, 'id' => '', 'error' => 'prostor credentials missing'];
        }
        $msg = [
            'phone' => $phone,
            'text' => $text,
            'clientId' => substr((string)($opts['client_id'] ?? uniqid('s', true)), 0, 72),
        ];
        $sender = trim((string)($opts['sender'] ?? self::cfg('sender')));
        if ($sender !== '') {
            $msg['sender'] = $sender;
        }
        $res = self::post('send.json', ['login' => $login, 'password' => $password, 'messages' => [$msg]]);
        $row = is_array($res['messages'][0] ?? null) ? $res['messages'][0] : [];
        $st = (string)($row['status'] ?? $res['status'] ?? '');
        $ok = ($res['status'] ?? '') === 'ok' && in_array($st, ['accepted', 'ok', ''], true);
        return [
            'ok' => $ok,
            'id' => (string)($row['smscId'] ?? ''),
            'error' => $ok ? '' : (string)($row['status'] ?? $res['status'] ?? 'send failed'),
        ];
    }

    /** @return array{state:string,error:string} */
    public function status(string $id): array
    {
        $res = self::post('status.json', [
            'login' => self::cfg('login'),
            'password' => self::cfg('password'),
            'messages' => [['smscId' => $id]],
        ]);
        $row = is_array($res['messages'][0] ?? null) ? $res['messages'][0] : [];
        return ['state' => (string)($row['status'] ?? ''), 'error' => (string)($res['status'] ?? '')];
    }

    /** @return array<string,mixed> */
    public function balance(): array
    {
        return self::post('balance.json', ['login' => self::cfg('login'), 'password' => self::cfg('password')]);
    }

    private static function cfg(string $key): string
    {
        $v = trim((string)Config::get('sms_prostor', $key, ''));
        if ($v === '') {
            $v = trim((string)Config::get('sms', 'prostor_' . $key, ''));
        }
        return $v;
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private static function post(string $path, array $body): array
    {
        $raw = json_encode($body, JSON_UNESCAPED_UNICODE);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $raw !== false ? $raw : '{}',
                'timeout' => 20,
            ],
        ]);
        $resp = @file_get_contents(self::BASE . $path, false, $ctx);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        return is_array($decoded) ? $decoded : ['status' => 'error', 'error' => 'bad response'];
    }
}
