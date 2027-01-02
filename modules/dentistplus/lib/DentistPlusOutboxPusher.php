<?php
declare(strict_types=1);

final class DentistPlusOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!DentistPlusConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!DentistPlusConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (DentistPlusOutboxRepository::claimPending($limit) as $row) {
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
                DentistPlusOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                DentistPlusOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        DentistPlusSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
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
        $mapped = DentistPlusIdMapRepository::findExtId('client', $localId);
        $branch = DentistPlusRefsImporter::resolveBranchId();
        $body = [
            'fname' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'lname' => (string)($fields['surname'] ?? ''),
            'mname' => (string)($fields['patronymic'] ?? ''),
            'phone' => (string)($fields['phone'] ?? ''),
            'email' => (string)($fields['mail'] ?? ''),
            'gender' => DentistPlusFields::genderApi($fields['gender'] ?? null),
            'description' => '',
        ];
        if ($branch > 0) {
            $body['branch_id'] = $branch;
        }
        $bday = DentistPlusFields::toYmd((string)($fields['birthday'] ?? ''));
        if ($bday !== '') {
            $body['date_of_birth'] = $bday;
        }
        if ($mapped !== null && $mapped !== '') {
            $res = DentistPlusApiClient::call('PUT', 'patients/' . rawurlencode($mapped), $body);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'PUT patient failed'));
            }
            return;
        }
        $res = DentistPlusApiClient::call('POST', 'patients', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST patient failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $id = trim((string)($json['id'] ?? ''));
        if ($id !== '') {
            DentistPlusIdMapRepository::upsert('client', $id, $localId);
        }
    }

    /** @param array<string,mixed> $payload */
    private static function pushVisit(string $entity, int $localId, string $op, array $payload): void
    {
        $dtStart = (int)($payload['dtstart'] ?? 0);
        if ($dtStart < 1) {
            throw new RuntimeException('dtstart required');
        }
        $dtEnd = (int)($payload['dtend'] ?? 0);
        if ($dtEnd <= $dtStart) {
            $dtEnd = $dtStart + 1800;
        }
        $operatorId = (int)($payload['id_operator'] ?? 0);
        $doctorId = $operatorId > 0 ? (DentistPlusIdMapRepository::findExtId('staff', $operatorId) ?? '') : '';
        if ($doctorId === '') {
            throw new RuntimeException('doctor not mapped');
        }
        $clientLocal = (int)($payload['id_user'] ?? 0);
        $patientId = $clientLocal > 0 ? (DentistPlusIdMapRepository::findExtId('client', $clientLocal) ?? '') : '';
        if ($patientId === '') {
            throw new RuntimeException('patient not mapped');
        }
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $mapped = DentistPlusIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($mapped === '' && $entity === 'appointment') {
            $mapped = DentistPlusIdMapRepository::findExtId('appointment', $localId) ?? '';
        }

        $branch = DentistPlusRefsImporter::resolveBranchId();
        $statusId = DentistPlusRefsImporter::resolveStatusId();
        $body = [
            'patient_id' => (int)$patientId,
            'doctor_id' => (int)$doctorId,
            'start' => date('Y-m-d H:i:s', $dtStart),
            'end' => date('Y-m-d H:i:s', $dtEnd),
            'description' => trim((string)($payload['descr'] ?? '')),
            'type' => 'treatment',
        ];
        if ($branch > 0) {
            $body['branch_id'] = $branch;
        }
        if ($statusId > 0) {
            $body['status_id'] = $statusId;
        }

        if ($mapped !== '' && $op !== 'create') {
            $res = DentistPlusApiClient::call('PUT', 'visits/' . rawurlencode($mapped), $body);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'PUT visit failed'));
            }
            return;
        }

        $res = DentistPlusApiClient::call('POST', 'visits', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST visit failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $visitId = trim((string)($json['id'] ?? ''));
        if ($visitId !== '') {
            DentistPlusIdMapRepository::upsert($mapEntity, $visitId, $localId);
        }
    }

    private static function pushDelete(string $entity, int $localId): void
    {
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $visitId = DentistPlusIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($visitId === '' && $entity === 'appointment') {
            $visitId = DentistPlusIdMapRepository::findExtId('appointment', $localId) ?? '';
        }
        if ($visitId === '') {
            return;
        }
        $res = DentistPlusApiClient::call('POST', 'visits/' . rawurlencode($visitId) . '/cancel', [
            'reason' => 'freesaas',
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'cancel visit failed'));
        }
    }
}
