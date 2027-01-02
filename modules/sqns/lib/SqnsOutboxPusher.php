<?php
declare(strict_types=1);

final class SqnsOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!SqnsConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!SqnsConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (SqnsOutboxRepository::claimPending($limit) as $row) {
            $id = (int)$row['id'];
            $entity = (string)$row['entity'];
            $localId = (int)$row['local_id'];
            $op = (string)$row['op'];
            $payload = json_decode((string)($row['payload_json'] ?? ''), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            try {
                self::pushOne($entity, $localId, $op, $payload);
                SqnsOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                SqnsOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        SqnsSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
            'processed' => $processed,
            'errors' => $errors,
        ]);
        return ['ok' => $errors === 0, 'processed' => $processed, 'errors' => $errors];
    }

    /** @param array<string,mixed> $payload */
    private static function pushOne(string $entity, int $localId, string $op, array $payload): void
    {
        if ($entity === 'client') {
            self::pushClient($localId, $payload);
            return;
        }
        if ($entity === 'appointment' || $entity === 'booking') {
            if ($op === 'delete') {
                self::pushDelete($entity, $localId);
                return;
            }
            self::pushVisit($entity, $localId, $op, $payload);
            return;
        }
        throw new RuntimeException('unknown outbox entity');
    }

    /** @param array<string,mixed> $payload */
    private static function pushClient(int $localId, array $payload): void
    {
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $mapped = SqnsIdMapRepository::findExtId('client', $localId);
        $body = [
            'firstname' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'lastname' => (string)($fields['surname'] ?? ''),
            'patronymic' => (string)($fields['patronymic'] ?? ''),
            'phone' => (string)($fields['phone'] ?? ''),
            'email' => (string)($fields['mail'] ?? ''),
        ];
        $bday = SqnsFields::toYmd((string)($fields['birthday'] ?? ''));
        if ($bday !== '') {
            $body['birthDate'] = $bday;
        }
        if (isset($fields['gender']) && $fields['gender'] !== null && $fields['gender'] !== '') {
            $g = (int)$fields['gender'];
            $body['sex'] = $g === 1 ? 1 : ($g === 0 ? 2 : 0);
        }
        if ($mapped !== null && $mapped !== '') {
            $res = SqnsApiClient::call('PUT', 'api/v2/client/' . rawurlencode($mapped), $body);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'PUT client failed'));
            }
            return;
        }
        $res = SqnsApiClient::call('POST', 'api/v2/client', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST client failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $id = trim((string)($json['id'] ?? ''));
        if ($id !== '') {
            SqnsIdMapRepository::upsert('client', $id, $localId);
        }
    }

    /** @param array<string,mixed> $payload */
    private static function pushVisit(string $entity, int $localId, string $op, array $payload): void
    {
        $dtStart = (int)($payload['dtstart'] ?? 0);
        if ($dtStart < 1) {
            throw new RuntimeException('dtstart required');
        }
        $operatorId = (int)($payload['id_operator'] ?? 0);
        $resourceId = $operatorId > 0 ? (SqnsIdMapRepository::findExtId('staff', $operatorId) ?? '') : '';
        if ($resourceId === '') {
            throw new RuntimeException('doctor not mapped');
        }
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $mapped = SqnsIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($mapped === '' && $entity === 'appointment') {
            $mapped = SqnsIdMapRepository::findExtId('appointment', $localId) ?? '';
        }

        $datetime = date('Y-m-d H:i:s', $dtStart);
        $comment = trim((string)($payload['descr'] ?? ''));

        if ($mapped !== '' && $op !== 'create') {
            $prevDoc = '';
            $got = SqnsApiClient::call('GET', 'api/v2/visit/' . rawurlencode($mapped));
            if (!empty($got['ok']) && is_array($got['json'])) {
                $prevDoc = SqnsScheduleImporter::resourceId($got['json']);
            }
            if ($prevDoc !== '' && $prevDoc !== $resourceId) {
                self::pushDelete($entity, $localId);
                $mapped = '';
            } else {
                $res = SqnsApiClient::call('PUT', 'api/v2/visit/' . rawurlencode($mapped), [
                    'datetime' => $datetime,
                    'comment' => $comment,
                ]);
                if (empty($res['ok'])) {
                    throw new RuntimeException((string)($res['error'] ?? 'PUT visit failed'));
                }
                return;
            }
        }

        $clientId = (int)($payload['id_user'] ?? 0);
        $name = trim((string)($payload['name'] ?? ''));
        $phone = trim((string)($payload['phone'] ?? ''));
        $email = '';
        if ($clientId > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientId);
            if ($c !== null) {
                if ($name === '') {
                    $name = (string)($c['name'] ?? '');
                }
                if ($phone === '') {
                    $phone = (string)($c['tel'] ?? '');
                }
                $email = (string)($c['mail'] ?? '');
            }
        }
        $serviceIds = [];
        $svc = SqnsApiClient::listAll('api/v2/service');
        if (!empty($svc['ok']) && $svc['rows'] !== []) {
            $sid = (int)($svc['rows'][0]['id'] ?? 0);
            if ($sid > 0) {
                $serviceIds[] = $sid;
            }
        }
        $body = [
            'visit' => [
                'user' => [
                    'name' => $name !== '' ? $name : $phone,
                    'phone' => $phone,
                    'email' => $email,
                ],
                'comment' => $comment,
                'appointment' => [
                    'serviceIds' => $serviceIds,
                    'resourceId' => (int)$resourceId,
                    'datetime' => $datetime,
                ],
            ],
        ];
        $res = SqnsApiClient::call('POST', 'api/v2/visit', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST visit failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $visitId = '';
        if (isset($json['visitIDs'][0])) {
            $visitId = trim((string)$json['visitIDs'][0]);
        } elseif (isset($json['id'])) {
            $visitId = trim((string)$json['id']);
        }
        if ($visitId !== '') {
            SqnsIdMapRepository::upsert($mapEntity, $visitId, $localId);
        }
    }

    private static function pushDelete(string $entity, int $localId): void
    {
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $visitId = SqnsIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($visitId === '' && $entity === 'appointment') {
            $visitId = SqnsIdMapRepository::findExtId('appointment', $localId) ?? '';
        }
        if ($visitId === '') {
            return;
        }
        $res = SqnsApiClient::call('DELETE', 'api/v2/visit/' . rawurlencode($visitId));
        if (empty($res['ok'])) {
            $status = SqnsApiClient::call('PUT', 'api/v2/visit/' . rawurlencode($visitId) . '/status', [
                'status' => 'cancel',
            ]);
            if (empty($status['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? $status['error'] ?? 'DELETE visit failed'));
            }
        }
    }
}
