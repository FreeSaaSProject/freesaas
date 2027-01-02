<?php
declare(strict_types=1);

final class MedodsOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!MedodsConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!MedodsConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (MedodsOutboxRepository::claimPending($limit) as $row) {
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
                MedodsOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                MedodsOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        MedodsSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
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
        $mapped = MedodsIdMapRepository::findExtId('client', $localId);
        $body = [
            'surname' => (string)($fields['surname'] ?? ''),
            'name' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'secondName' => (string)($fields['patronymic'] ?? ''),
            'phone' => (string)($fields['phone'] ?? ''),
            'email' => (string)($fields['mail'] ?? ''),
        ];
        $bday = MedodsFields::toYmd((string)($fields['birthday'] ?? ''));
        if ($bday !== '') {
            $body['birthdate'] = $bday;
        }
        if (isset($fields['gender']) && $fields['gender'] !== null && $fields['gender'] !== '') {
            $g = (int)$fields['gender'];
            $body['sex'] = $g === 1 ? 'male' : ($g === 0 ? 'female' : null);
            if ($body['sex'] === null) {
                unset($body['sex']);
            }
        }
        if ($mapped !== null && $mapped !== '') {
            $res = MedodsApiClient::call('PATCH', 'clients/' . rawurlencode($mapped), $body);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'PATCH client failed'));
            }
            return;
        }
        $res = MedodsApiClient::call('POST', 'clients', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST client failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $id = trim((string)($json['id'] ?? ''));
        if ($id !== '') {
            MedodsIdMapRepository::upsert('client', $id, $localId);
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
        $userId = $operatorId > 0 ? (MedodsIdMapRepository::findExtId('staff', $operatorId) ?? '') : '';
        if ($userId === '') {
            throw new RuntimeException('doctor not mapped');
        }
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $mapped = MedodsIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($mapped === '' && $entity === 'appointment') {
            $mapped = MedodsIdMapRepository::findExtId('appointment', $localId) ?? '';
        }

        $date = date('Y-m-d', $dtStart);
        $time = date('H:i', $dtStart);
        $dtEnd = (int)($payload['dtend'] ?? 0);
        $duration = $dtEnd > $dtStart ? max(5, (int)round(($dtEnd - $dtStart) / 60)) : 30;
        $note = trim((string)($payload['descr'] ?? ''));

        if ($mapped !== '' && $op !== 'create') {
            $res = MedodsApiClient::call('PATCH', 'appointments/' . rawurlencode($mapped), [
                'userId' => (int)$userId,
                'date' => $date,
                'time' => $time,
                'duration' => $duration,
                'note' => $note,
            ]);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'PATCH appointment failed'));
            }
            return;
        }

        $clientLocal = (int)($payload['id_user'] ?? 0);
        $clientExt = $clientLocal > 0 ? (MedodsIdMapRepository::findExtId('client', $clientLocal) ?? '') : '';
        $name = trim((string)($payload['name'] ?? ''));
        $phone = trim((string)($payload['phone'] ?? ''));
        $email = '';
        if ($clientLocal > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientLocal);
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

        $clinicId = MedodsWorkweeksImporter::resolveClinicId();
        $typeId = MedodsConfig::appointmentTypeId();
        $sourceId = MedodsConfig::appointmentSourceId();
        if ($clinicId < 1 || $typeId < 1 || $sourceId < 1) {
            $resolved = self::resolveWriteIds($clinicId, $typeId, $sourceId);
            $clinicId = $resolved[0];
            $typeId = $resolved[1];
            $sourceId = $resolved[2];
        }
        if ($clinicId < 1 || $typeId < 1 || $sourceId < 1) {
            throw new RuntimeException('clinic_id, appointment_type_id and appointment_source_id required');
        }

        $body = [
            'clinicId' => $clinicId,
            'userId' => (int)$userId,
            'duration' => $duration,
            'date' => $date,
            'time' => $time,
            'appointmentTypeId' => $typeId,
            'appointmentSourceId' => $sourceId,
            'note' => $note,
        ];
        if ($clientExt !== '') {
            $body['clientId'] = (int)$clientExt;
        } else {
            $body['client'] = [
                'surname' => $name,
                'name' => $name,
                'phone' => $phone,
                'email' => $email,
            ];
        }
        $res = MedodsApiClient::call('POST', 'appointments', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST appointment failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $visitId = trim((string)($json['id'] ?? ''));
        if ($visitId !== '') {
            MedodsIdMapRepository::upsert($mapEntity, $visitId, $localId);
        }
    }

    private static function pushDelete(string $entity, int $localId): void
    {
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $visitId = MedodsIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($visitId === '' && $entity === 'appointment') {
            $visitId = MedodsIdMapRepository::findExtId('appointment', $localId) ?? '';
        }
        if ($visitId === '') {
            return;
        }
        $res = MedodsApiClient::call('PATCH', 'appointments/' . rawurlencode($visitId), [
            'status' => 'canceled_by_clinic',
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'cancel appointment failed'));
        }
    }

    /** @return array{0:int,1:int,2:int} */
    private static function resolveWriteIds(int $clinicId, int $typeId, int $sourceId): array
    {
        if ($clinicId < 1) {
            $clinicId = MedodsWorkweeksImporter::resolveClinicId();
        }
        if ($typeId < 1) {
            $types = MedodsApiClient::list('appointments/types', [], 0, 10);
            if (!empty($types['ok']) && $types['rows'] !== []) {
                $typeId = (int)($types['rows'][0]['id'] ?? 0);
            }
        }
        if ($sourceId < 1) {
            $sources = MedodsApiClient::list('appointments/sources', [], 0, 10);
            if (!empty($sources['ok']) && $sources['rows'] !== []) {
                $sourceId = (int)($sources['rows'][0]['id'] ?? 0);
            }
        }
        return [$clinicId, $typeId, $sourceId];
    }
}
