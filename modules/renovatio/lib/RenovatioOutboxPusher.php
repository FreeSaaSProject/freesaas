<?php
declare(strict_types=1);

final class RenovatioOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!RenovatioConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!RenovatioConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (RenovatioOutboxRepository::claimPending($limit) as $row) {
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
                RenovatioOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                RenovatioOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        RenovatioSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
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
        $mapped = RenovatioIdMapRepository::findExtId('client', $localId);
        $body = [
            'last_name' => (string)($fields['surname'] ?? ''),
            'first_name' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'third_name' => (string)($fields['patronymic'] ?? ''),
            'mobile' => (string)($fields['phone'] ?? ''),
            'phone' => (string)($fields['phone'] ?? ''),
            'email' => (string)($fields['mail'] ?? ''),
            'gender' => RenovatioFields::genderApi($fields['gender'] ?? null),
        ];
        $bday = RenovatioFields::toDmy((string)($fields['birthday'] ?? ''));
        if ($bday !== '') {
            $body['birth_date'] = $bday;
        }
        if ($mapped !== null && $mapped !== '') {
            $body['patient_id'] = $mapped;
            $res = RenovatioApiClient::method('updatePatient', $body);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'updatePatient failed'));
            }
            return;
        }
        $res = RenovatioApiClient::method('createPatient', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'createPatient failed'));
        }
        $data = $res['data'] ?? null;
        $id = '';
        if (is_array($data)) {
            $id = trim((string)($data['patient_id'] ?? $data['id'] ?? ''));
        }
        if ($id !== '') {
            RenovatioIdMapRepository::upsert('client', $id, $localId);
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
        $doctorId = $operatorId > 0 ? (RenovatioIdMapRepository::findExtId('staff', $operatorId) ?? '') : '';
        if ($doctorId === '') {
            throw new RuntimeException('doctor not mapped');
        }
        $clientLocal = (int)($payload['id_user'] ?? 0);
        $patientId = $clientLocal > 0 ? (RenovatioIdMapRepository::findExtId('client', $clientLocal) ?? '') : '';
        if ($patientId === '') {
            throw new RuntimeException('patient not mapped');
        }
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $mapped = RenovatioIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($mapped === '' && $entity === 'appointment') {
            $mapped = RenovatioIdMapRepository::findExtId('appointment', $localId) ?? '';
        }

        $clinic = RenovatioRefsImporter::resolveClinicId();
        $body = [
            'patient_id' => $patientId,
            'doctor_id' => $doctorId,
            'time_start' => date('Y-m-d H:i:s', $dtStart),
            'time_end' => date('Y-m-d H:i:s', $dtEnd),
            'comment' => trim((string)($payload['descr'] ?? '')),
            'check_intersection' => 1,
        ];
        if ($clinic > 0) {
            $body['clinic_id'] = $clinic;
        }

        if ($mapped !== '' && $op !== 'create') {
            $cancel = RenovatioApiClient::method('cancelAppointment', [
                'appointment_id' => $mapped,
                'comment' => 'reschedule',
            ]);
            if (empty($cancel['ok'])) {
                throw new RuntimeException((string)($cancel['error'] ?? 'cancelAppointment failed'));
            }
            $body['moved_from'] = $mapped;
        }

        $res = RenovatioApiClient::method('createAppointment', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'createAppointment failed'));
        }
        $data = $res['data'] ?? null;
        $visitId = '';
        if (is_array($data)) {
            $visitId = trim((string)($data['id'] ?? $data['appointment_id'] ?? ''));
        } elseif (is_scalar($data)) {
            $visitId = trim((string)$data);
        }
        if ($visitId !== '') {
            RenovatioIdMapRepository::upsert($mapEntity, $visitId, $localId);
        }
    }

    private static function pushDelete(string $entity, int $localId): void
    {
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $visitId = RenovatioIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($visitId === '' && $entity === 'appointment') {
            $visitId = RenovatioIdMapRepository::findExtId('appointment', $localId) ?? '';
        }
        if ($visitId === '') {
            return;
        }
        $res = RenovatioApiClient::method('cancelAppointment', [
            'appointment_id' => $visitId,
            'comment' => 'freesaas',
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'cancelAppointment failed'));
        }
    }
}
