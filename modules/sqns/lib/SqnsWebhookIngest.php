<?php
declare(strict_types=1);

/**
 * Tolerant inbound webhook: Swagger does not document the body.
 * Accepts a visit object, a client object, or wrappers visit/client/data.
 */
final class SqnsWebhookIngest
{
    /**
     * @param array<string,mixed> $payload
     * @return array{ok:bool,action?:string,ext_id?:string,error?:string,visit?:array<string,mixed>,client?:array<string,mixed>}
     */
    public static function ingest(array $payload): array
    {
        if (!SqnsConfig::pullEnabled()) {
            return ['ok' => false, 'error' => 'pull disabled'];
        }
        if (!SqnsImportHub::boot()) {
            return ['ok' => false, 'error' => 'schema not ready'];
        }

        $visit = self::extractVisit($payload);
        $client = self::extractClient($payload);
        $eventKey = self::eventKey($payload, $visit, $client);
        if ($eventKey !== '' && !SqnsWebhookEventsRepository::claim($eventKey)) {
            return ['ok' => true, 'action' => 'duplicate', 'ext_id' => (string)($visit['id'] ?? $client['id'] ?? '')];
        }

        SqnsSyncContext::begin('sqns');
        try {
            $out = ['ok' => true, 'action' => 'accepted'];
            if ($client !== null) {
                $out['client'] = self::upsertClient($client);
                if (empty($out['client']['ok'])) {
                    return ['ok' => false, 'error' => (string)($out['client']['error'] ?? 'client ingest failed'), 'client' => $out['client']];
                }
            }
            if ($visit !== null) {
                $vid = trim((string)($visit['id'] ?? ''));
                if ($vid !== '' && empty($visit['datetime'])) {
                    $got = SqnsApiClient::call('GET', 'api/v2/visit/' . rawurlencode($vid));
                    if (!empty($got['ok']) && is_array($got['json'])) {
                        $visit = $got['json'];
                    }
                }
                $applied = SqnsScheduleImporter::applyIncoming($visit, false);
                $out['visit'] = $applied;
                $out['ext_id'] = $vid;
                $out['action'] = (string)($applied['action'] ?? 'visit');
                if (empty($applied['ok'])) {
                    return ['ok' => false, 'error' => (string)($applied['error'] ?? 'visit ingest failed'), 'visit' => $applied];
                }
            }
            if ($visit === null && $client === null) {
                return ['ok' => true, 'action' => 'ignored'];
            }
            return $out;
        } finally {
            SqnsSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|null
     */
    private static function extractVisit(array $payload): ?array
    {
        if (isset($payload['visit']) && is_array($payload['visit'])) {
            $v = $payload['visit'];
            if (isset($v['id']) || isset($v['datetime']) || isset($v['resourceId'])) {
                return $v;
            }
        }
        if (isset($payload['data']) && is_array($payload['data']) && (isset($payload['data']['datetime']) || isset($payload['data']['resourceId']))) {
            return $payload['data'];
        }
        if (isset($payload['datetime']) || isset($payload['resourceId']) || isset($payload['attendance'])) {
            return $payload;
        }
        $vid = trim((string)($payload['visitId'] ?? $payload['visit_id'] ?? ''));
        if ($vid !== '') {
            return ['id' => $vid];
        }
        return null;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|null
     */
    private static function extractClient(array $payload): ?array
    {
        if (isset($payload['client']) && is_array($payload['client'])) {
            return $payload['client'];
        }
        if (isset($payload['clientData']) && is_array($payload['clientData'])) {
            return $payload['clientData'];
        }
        if (isset($payload['phone']) && (isset($payload['firstname']) || isset($payload['lastname']) || isset($payload['name']))) {
            return $payload;
        }
        $cid = trim((string)($payload['clientId'] ?? $payload['client_id'] ?? ''));
        if ($cid !== '') {
            $got = SqnsApiClient::call('GET', 'api/v2/client/' . rawurlencode($cid));
            if (!empty($got['ok']) && is_array($got['json'])) {
                return $got['json'];
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{ok:bool,error?:string}
     */
    private static function upsertClient(array $row): array
    {
        $row = SqnsFields::stripSensitive($row, SqnsConfig::keepIdentity());
        $built = SqnsClientsImporter::clientPayload($row, SqnsConfig::keepIdentity());
        if ($built === null) {
            return ['ok' => false, 'error' => 'phone required'];
        }
        $apply = SqnsImportHub::apply([
            'external_batch_id' => 'sqns-wh-client-' . date('YmdHis'),
            'dry_run' => false,
            'clients' => [$built],
        ]);
        if (!empty($apply['error']) && (int)($apply['created'] ?? 0) < 1 && (int)($apply['updated'] ?? 0) < 1) {
            return ['ok' => false, 'error' => (string)$apply['error']];
        }
        return ['ok' => true];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $visit
     * @param array<string,mixed>|null $client
     */
    private static function eventKey(array $payload, ?array $visit, ?array $client): string
    {
        if ($visit !== null) {
            $id = trim((string)($visit['id'] ?? ''));
            $stamp = trim((string)($visit['datetime'] ?? $payload['modificate'] ?? ''));
            $att = (string)($visit['attendance'] ?? '');
            $del = !empty($visit['deleted']) ? '1' : '0';
            if ($id !== '') {
                return mb_substr('visit:' . $id . ':' . $stamp . ':' . $att . ':' . $del, 0, 190);
            }
        }
        if ($client !== null) {
            $id = trim((string)($client['id'] ?? ''));
            if ($id !== '') {
                $hash = substr(sha1((string)json_encode($client, JSON_UNESCAPED_UNICODE)), 0, 12);
                return mb_substr('client:' . $id . ':' . $hash, 0, 190);
            }
        }
        return '';
    }
}
