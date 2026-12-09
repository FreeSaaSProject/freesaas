<?php
declare(strict_types=1);

/** Thin Meta Graph HTTP client for Instagram / Threads publishing. */
final class MetaGraphClient
{
    private const GRAPH = 'https://graph.facebook.com/v21.0';

    public function __construct(private readonly string $accessToken)
    {
    }

    public static function fromConfig(): ?self
    {
        $m = SocialConfig::meta();
        if ($m['access_token'] === '') {
            return null;
        }

        return new self($m['access_token']);
    }

    /**
     * @param array<string,scalar|null> $params
     * @return array{ok:bool,data:?array,error:string}
     */
    public function get(string $path, array $params = []): array
    {
        $params['access_token'] = $this->accessToken;
        $url = self::GRAPH . '/' . ltrim($path, '/') . '?' . http_build_query($params);

        return $this->request('GET', $url, null);
    }

    /**
     * @param array<string,scalar|null> $params
     * @return array{ok:bool,data:?array,error:string}
     */
    public function post(string $path, array $params = []): array
    {
        $params['access_token'] = $this->accessToken;
        $url = self::GRAPH . '/' . ltrim($path, '/');

        return $this->request('POST', $url, $params);
    }

    /**
     * @param array<string,scalar|null>|null $body
     * @return array{ok:bool,data:?array,error:string}
     */
    private function request(string $method, string $url, ?array $body): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = http_build_query($body);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) {
            return ['ok' => false, 'data' => null, 'error' => $err !== '' ? $err : 'curl failed'];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'data' => null, 'error' => 'invalid json http=' . $code];
        }
        if (isset($data['error'])) {
            $msg = is_array($data['error'])
                ? (string)($data['error']['message'] ?? json_encode($data['error']))
                : (string)$data['error'];

            return ['ok' => false, 'data' => $data, 'error' => $msg];
        }

        return ['ok' => true, 'data' => $data, 'error' => ''];
    }
}
