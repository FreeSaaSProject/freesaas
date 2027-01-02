<?php
declare(strict_types=1);

final class ArchimedOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!ArchimedConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!ArchimedConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (ArchimedOutboxRepository::claimPending($limit) as $row) {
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
                ArchimedOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                ArchimedOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        ArchimedSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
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
            self::pushTalon($entity, $localId, $op, $payload);
            return;
        }
        throw new RuntimeException('unknown outbox entity');
    }

    /** @param array<string,mixed> $payload */
    private static function pushClient(int $localId, array $payload): void
    {
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $mapped = ArchimedIdMapRepository::findExtId('client', $localId);
        $phone = preg_replace('/\D+/', '', (string)($fields['phone'] ?? '')) ?? '';
        $mail = trim((string)($fields['mail'] ?? ''));
        if ($mapped !== null && $mapped !== '') {
            self::pushContacts($mapped, $phone, $mail);
            return;
        }
        $bday = ArchimedFields::ymdToDmy((string)($fields['birthday'] ?? ''));
        $body = [
            'last_name' => (string)($fields['surname'] ?? ''),
            'first_name' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'middle_name' => (string)($fields['patronymic'] ?? ''),
            'contacts' => [],
        ];
        if ($bday !== '') {
            $body['birthdate'] = $bday;
        }
        if ($phone !== '') {
            $body['contacts'][] = ['type_id' => 1, 'value' => $phone, 'issend' => 0, 'ismain' => 1];
        }
        if ($mail !== '') {
            $body['contacts'][] = ['type_id' => 3, 'value' => $mail, 'issend' => 0, 'ismain' => 1];
        }
        $res = ArchimedApiClient::call('POST', 'medcards', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST medcards failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $id = trim((string)($json['id'] ?? ''));
        if ($id !== '') {
            ArchimedIdMapRepository::upsert('client', $id, $localId);
        }
    }

    private static function pushContacts(string $mcid, string $phone, string $mail): void
    {
        $list = ArchimedApiClient::call('GET', 'medcards/' . rawurlencode($mcid) . '/contacts');
        $existing = [];
        $json = $list['json'] ?? null;
        $rows = [];
        if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
            $rows = $json['data'];
        } elseif (is_array($json) && array_is_list($json)) {
            $rows = $json;
        }
        foreach ($rows as $c) {
            if (!is_array($c)) {
                continue;
            }
            $existing[(string)($c['type_id'] ?? '')] = $c;
        }
        if ($phone !== '') {
            self::upsertContact($mcid, '1', $phone, $existing['1'] ?? null);
        }
        if ($mail !== '') {
            self::upsertContact($mcid, '3', $mail, $existing['3'] ?? null);
        }
    }

    /** @param array<string,mixed>|null $cur */
    private static function upsertContact(string $mcid, string $type, string $value, ?array $cur): void
    {
        if ($cur !== null && trim((string)($cur['id'] ?? '')) !== '') {
            $res = ArchimedApiClient::call('PUT', 'contacts/' . rawurlencode((string)$cur['id']), [
                'value' => $value,
                'type_id' => (int)$type,
            ]);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? 'PUT contacts failed'));
            }
            return;
        }
        $res = ArchimedApiClient::call('POST', 'contacts', [
            'mcid' => (int)$mcid,
            'typeid' => (int)$type,
            'value' => $value,
            'valueclean' => $value,
            'issend' => 0,
            'ismain' => 1,
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST contacts failed'));
        }
    }

    /** @param array<string,mixed> $payload */
    private static function pushTalon(string $entity, int $localId, string $op, array $payload): void
    {
        $dtStart = (int)($payload['dtstart'] ?? 0);
        $dtEnd = (int)($payload['dtend'] ?? 0);
        if ($dtStart < 1) {
            throw new RuntimeException('dtstart required');
        }
        if ($dtEnd <= $dtStart) {
            $dtEnd = $dtStart + 1800;
        }
        $operatorId = (int)($payload['id_operator'] ?? 0);
        $dcode = $operatorId > 0 ? (ArchimedIdMapRepository::findExtId('staff', $operatorId) ?? '') : '';
        if ($dcode === '') {
            throw new RuntimeException('doctor not mapped');
        }
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $mapped = ArchimedIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($mapped === '' && $entity === 'appointment') {
            $mapped = ArchimedIdMapRepository::findExtId('appointment', $localId) ?? '';
        }

        if ($mapped !== '' && $op !== 'create') {
            $prevDoc = '';
            $got = ArchimedApiClient::call('GET', 'talons/' . rawurlencode($mapped));
            if (!empty($got['ok']) && is_array($got['json'])) {
                $prevDoc = ArchimedScheduleImporter::doctorId($got['json']);
            }
            if ($prevDoc !== '' && $prevDoc !== $dcode) {
                self::pushDelete($entity, $localId);
                $mapped = '';
            } else {
                $res = ArchimedApiClient::call('PUT', 'talons/' . rawurlencode($mapped), [
                    'begintime' => date('H:i', $dtStart),
                    'date' => date('d.m.Y', $dtStart),
                    'info' => (string)($payload['descr'] ?? $payload['name'] ?? ''),
                ]);
                if (empty($res['ok'])) {
                    throw new RuntimeException((string)($res['error'] ?? 'PUT talons failed'));
                }
                return;
            }
        }

        $clientId = (int)($payload['id_user'] ?? 0);
        $pcode = $clientId > 0 ? (ArchimedIdMapRepository::findExtId('client', $clientId) ?? '') : '';
        $name = trim((string)($payload['name'] ?? ''));
        $phone = trim((string)($payload['phone'] ?? ''));
        $surname = '';
        $pname = '';
        $patronymic = '';
        $birthday = '';
        if ($clientId > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientId);
            if ($c !== null) {
                if ($name === '') {
                    $name = (string)($c['name'] ?? '');
                }
                if ($phone === '') {
                    $phone = (string)($c['tel'] ?? '');
                }
                $surname = (string)($c['surname'] ?? '');
                $pname = (string)($c['pname'] ?? '');
                $patronymic = (string)($c['patronymic'] ?? '');
                $birthday = (string)($c['birthday'] ?? '');
            }
        }
        $body = [
            'doc_id' => (int)$dcode,
            'begintime' => date('H:i', $dtStart),
            'endtime' => date('H:i', $dtEnd),
            'date' => date('d.m.Y', $dtStart),
            'info' => trim((string)($payload['descr'] ?? $name)),
        ];
        if ($pcode !== '') {
            $body['patient_id'] = (int)$pcode;
        } else {
            $body['last_name'] = $surname !== '' ? $surname : $name;
            $body['first_name'] = $pname !== '' ? $pname : $name;
            $body['middle_name'] = $patronymic;
            $body['phone'] = $phone;
            if ($birthday !== '') {
                $body['birthdate'] = ArchimedFields::ymdToDmy($birthday);
            }
        }
        $res = ArchimedApiClient::call('POST', 'talons', $body);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'POST talons failed'));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $talonId = trim((string)($json['talon_id'] ?? $json['id'] ?? ''));
        if ($talonId !== '') {
            ArchimedIdMapRepository::upsert($mapEntity, $talonId, $localId);
        }
    }

    private static function pushDelete(string $entity, int $localId): void
    {
        $mapEntity = $entity === 'booking' ? 'booking' : 'appointment';
        $talonId = ArchimedIdMapRepository::findExtId($mapEntity, $localId) ?? '';
        if ($talonId === '' && $entity === 'appointment') {
            $talonId = ArchimedIdMapRepository::findExtId('appointment', $localId) ?? '';
        }
        if ($talonId === '') {
            return;
        }
        $res = ArchimedApiClient::call('DELETE', 'talons/' . rawurlencode($talonId), [
            'deletereason_id' => ArchimedConfig::deleteReasonId(),
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string)($res['error'] ?? 'DELETE talons failed'));
        }
    }
}
