<?php
declare(strict_types=1);

/**
 * HTTP client for Saby (SBIS) API using service authorization.
 *
 * Docs:
 *  - Auth: https://saby.ru/help/integration/api/auth/service
 *  - Tasks: https://saby.ru/help/integration/api/all_methods/task_list
 *  - Changes: https://saby.ru/help/integration/api/all_methods/changeslist
 *  - Messages: https://saby.ru/help/integration/api/message_exchange/read
 */
final class SabyClient
{
    private const AUTH_URL = 'https://online.sbis.ru/oauth/service/';
    private const RPC_URL = 'https://online.sbis.ru/service/?srv=1';
    private const TIMEOUT_SEC = 25;

    /** @var string */
    private $appClientId;
    /** @var string */
    private $appSecret;
    /** @var string */
    private $secretKey;
    /** @var string */
    private $token = '';

    public function __construct(string $appClientId, string $appSecret, string $secretKey)
    {
        $this->appClientId = $appClientId;
        $this->appSecret = $appSecret;
        $this->secretKey = $secretKey;
    }

    public static function fromConfig(): self
    {
        $cfg = SabyConfig::all();
        return new self(
            (string)$cfg['app_client_id'],
            (string)$cfg['app_secret'],
            (string)$cfg['secret_key']
        );
    }

    public function authenticate(): string
    {
        $payload = [
            'app_client_id' => $this->appClientId,
            'app_secret' => $this->appSecret,
            'secret_key' => $this->secretKey,
        ];
        $res = $this->httpPostJson(self::AUTH_URL, $payload, []);
        $token = trim((string)($res['token'] ?? ''));
        if ($token === '') {
            $err = (string)($res['error_description'] ?? $res['error'] ?? 'Empty token in Saby auth response');
            throw new RuntimeException($err);
        }
        $this->token = $token;
        return $token;
    }

    /**
     * Fetch tasks assigned to user ("Задачи / На мне") via СБИС.СписокЗадач.
     *
     * @return list<array<string, mixed>>
     */
    public function listAssignedTasks(string $employeeId = '', string $employeeFio = ''): array
    {
        $filter = [
            'ТипСписка' => 'НаМне',
            'ДопПоля' => 'ДополнительныеПоля',
            'Навигация' => ['РазмерСтраницы' => '50'],
        ];
        $emp = self::buildEmployeeFilter($employeeId, $employeeFio);
        if ($emp !== null) {
            $filter['Сотрудник'] = $emp;
        }

        $docs = [];
        $maxPages = 10;
        for ($page = 0; $page < $maxPages; $page++) {
            $result = $this->rpc('СБИС.СписокЗадач', ['Фильтр' => $filter]);
            $batch = isset($result['Документ']) && is_array($result['Документ']) ? $result['Документ'] : [];
            foreach ($batch as $doc) {
                if (is_array($doc)) {
                    $docs[] = $doc;
                }
            }
            $nav = isset($result['Навигация']) && is_array($result['Навигация']) ? $result['Навигация'] : [];
            $hasMore = ((string)($nav['ЕстьЕще'] ?? '')) === 'Да';
            $nextPos = $nav['Позиция'] ?? null;
            if (!$hasMore || !is_array($nextPos) || count($batch) < 50) {
                break;
            }
            $filter['Навигация']['Позиция'] = $nextPos;
        }
        return $docs;
    }

    /**
     * Incremental poll of document/SEDO events via СБИС.СписокИзменений.
     *
     * @return array{docs:list<array<string,mixed>>, last_event_id:string, last_event_dt:string, last_doc_id:string}
     */
    public function listChanges(string $lastEventId, string $lastEventDt, string $lastDocId = ''): array
    {
        $filter = [
            'ДопПоля' => 'ДополнительныеПоля',
            'Навигация' => ['РазмерСтраницы' => '50'],
        ];
        if ($lastEventId !== '') {
            $filter['ИдентификаторСобытия'] = $lastEventId;
        }
        if ($lastEventDt !== '') {
            $filter['ДатаВремяС'] = $lastEventDt;
        } else {
            $filter['ДатаВремяС'] = date('d.m.Y H:i:s', time() - 7 * 86400);
        }
        if ($lastDocId !== '') {
            $filter['ИдентификаторДокумента'] = $lastDocId;
        }

        $docs = [];
        $curEventId = $lastEventId;
        $curEventDt = $lastEventDt;
        $curDocId = $lastDocId;

        $maxPages = 5;
        for ($page = 0; $page < $maxPages; $page++) {
            $result = $this->rpc('СБИС.СписокИзменений', ['Фильтр' => $filter]);
            $batch = isset($result['Документ']) && is_array($result['Документ']) ? $result['Документ'] : [];
            if (!$batch) {
                break;
            }
            foreach ($batch as $doc) {
                if (!is_array($doc)) {
                    continue;
                }
                $docs[] = $doc;
                $docId = trim((string)($doc['Идентификатор'] ?? ''));
                $events = isset($doc['Событие']) && is_array($doc['Событие']) ? $doc['Событие'] : [];
                foreach ($events as $ev) {
                    if (!is_array($ev)) {
                        continue;
                    }
                    $evId = trim((string)($ev['Идентификатор'] ?? ''));
                    $evDt = trim((string)($ev['ДатаВремя'] ?? ''));
                    if ($evId !== '') {
                        $curEventId = $evId;
                    }
                    if ($evDt !== '') {
                        $curEventDt = $evDt;
                    }
                    if ($docId !== '') {
                        $curDocId = $docId;
                    }
                }
            }
            $nav = isset($result['Навигация']) && is_array($result['Навигация']) ? $result['Навигация'] : [];
            if (((string)($nav['ЕстьЕще'] ?? '')) !== 'Да' || $curEventId === '') {
                break;
            }
            $filter['ИдентификаторСобытия'] = $curEventId;
            if ($curEventDt !== '') {
                $filter['ДатаВремяС'] = $curEventDt;
            }
            if ($curDocId !== '') {
                $filter['ИдентификаторДокумента'] = $curDocId;
            }
        }

        return [
            'docs' => $docs,
            'last_event_id' => $curEventId,
            'last_event_dt' => $curEventDt,
            'last_doc_id' => $curDocId,
        ];
    }

    /**
     * Fetch message thread for a specific document UUID via DocumentMessage.List.
     *
     * @return list<array<string, mixed>>
     */
    public function listDocumentMessages(string $documentUuid, int $limit = 20): array
    {
        if ($documentUuid === '') {
            return [];
        }
        $params = [
            'Filter' => [
                'document' => $documentUuid,
                'order' => 'desc',
            ],
            'Sorting' => null,
            'Pagination' => [
                'РазмерСтраницы' => max(1, min(50, $limit)),
                'Страница' => 0,
            ],
        ];
        $result = $this->rpc('DocumentMessage.List', $params);
        if (!is_array($result)) {
            return [];
        }
        $out = [];
        foreach ($result as $row) {
            if (is_array($row) && (isset($row['message']) || isset($row['model']))) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** Build direct Saby web URL for a document object. */
    public static function documentUrl(array $doc): string
    {
        $direct = trim((string)($doc['СсылкаДляНашаОрганизация'] ?? ''));
        if ($direct !== '') {
            return $direct;
        }
        $id = trim((string)($doc['Идентификатор'] ?? ''));
        if ($id !== '') {
            return 'https://online.sbis.ru/opendoc.html?guid=' . rawurlencode($id);
        }
        return '';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params): array
    {
        if ($this->token === '') {
            $this->authenticate();
        }
        $body = [
            'jsonrpc' => '2.0',
            'protocol' => 4,
            'method' => $method,
            'params' => $params,
            'id' => 1,
        ];
        try {
            $res = $this->httpPostJson(self::RPC_URL, $body, ['X-SBISAccessToken: ' . $this->token]);
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), 'HTTP 401') !== false) {
                $this->authenticate();
                $res = $this->httpPostJson(self::RPC_URL, $body, ['X-SBISAccessToken: ' . $this->token]);
            } else {
                throw $e;
            }
        }
        if (isset($res['error']) && is_array($res['error'])) {
            $msg = (string)($res['error']['message'] ?? $res['error']['details'] ?? 'Saby RPC error');
            throw new RuntimeException($method . ': ' . $msg);
        }
        $result = $res['result'] ?? [];
        return is_array($result) ? $result : [];
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $extraHeaders
     * @return array<string, mixed>
     */
    private function httpPostJson(string $url, array $payload, array $extraHeaders): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for Saby API.');
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('Failed to encode JSON payload.');
        }
        $headers = array_merge([
            'Content-Type: application/json-rpc; charset=utf-8',
            'Accept: application/json',
        ], $extraHeaders);

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::TIMEOUT_SEC,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($raw === false) {
            throw new RuntimeException('cURL error: ' . $err);
        }
        $decoded = json_decode((string)$raw, true);
        if ($code >= 400) {
            $detail = is_array($decoded)
                ? (string)($decoded['error']['message'] ?? $decoded['error_description'] ?? $decoded['error'] ?? '')
                : '';
            throw new RuntimeException('HTTP ' . $code . ($detail !== '' ? ': ' . $detail : ''));
        }
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, string>|null */
    private static function buildEmployeeFilter(string $employeeId, string $employeeFio): ?array
    {
        $employeeId = trim($employeeId);
        if ($employeeId !== '') {
            return ['Идентификатор' => $employeeId];
        }
        $employeeFio = trim($employeeFio);
        if ($employeeFio === '') {
            return null;
        }
        $parts = preg_split('/\s+/u', $employeeFio) ?: [];
        $out = [];
        if (isset($parts[0]) && $parts[0] !== '') {
            $out['Фамилия'] = $parts[0];
        }
        if (isset($parts[1]) && $parts[1] !== '') {
            $out['Имя'] = $parts[1];
        }
        if (isset($parts[2]) && $parts[2] !== '') {
            $out['Отчество'] = $parts[2];
        }
        return $out ?: null;
    }
}
