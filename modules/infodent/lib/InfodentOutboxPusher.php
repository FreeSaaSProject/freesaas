<?php
declare(strict_types=1);

final class InfodentOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!InfodentConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!InfodentConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (InfodentOutboxRepository::claimPending($limit) as $row) {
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
                InfodentOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                InfodentOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        InfodentSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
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
                self::pushRemove($localId, $payload);
                return;
            }
            self::pushReserve($entity, $localId, $payload);
            return;
        }
        throw new RuntimeException('unknown outbox entity');
    }

    /** @param array<string,mixed> $payload */
    private static function pushClient(int $localId, array $payload): void
    {
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $mapped = InfodentIdMapRepository::findExtId('client', $localId);
        if ($mapped !== null && $mapped !== '') {
            return;
        }
        $filial = self::defaultFilial();
        $res = InfodentApiClient::call('CLIENT_ADD', [
            'LASTNAME' => (string)($fields['surname'] ?? ''),
            'FIRSTNAME' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'MIDNAME' => (string)($fields['patronymic'] ?? ''),
            'PPHONE' => (string)($fields['phone'] ?? ''),
            'EMAIL' => (string)($fields['mail'] ?? ''),
        ], $filial);
        if (!$res['ok']) {
            throw new RuntimeException((string)($res['error'] ?? 'CLIENT_ADD failed'));
        }
        $pcode = '';
        foreach ($res['rows'] as $row) {
            if (!empty($row['PCODE'])) {
                $pcode = (string)$row['PCODE'];
                break;
            }
        }
        if ($pcode === '' && preg_match('#<PCODE>\s*([^<]+)\s*</PCODE>#', (string)$res['raw'], $m)) {
            $pcode = trim($m[1]);
        }
        if ($pcode !== '') {
            InfodentIdMapRepository::upsert('client', $pcode, $localId);
        }
    }

    /** @param array<string,mixed> $payload */
    private static function pushReserve(string $entity, int $localId, array $payload): void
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
        $dcode = $operatorId > 0 ? (InfodentIdMapRepository::findExtId('staff', $operatorId) ?? '') : '';
        if ($dcode === '') {
            throw new RuntimeException('doctor not mapped');
        }
        $clientId = (int)($payload['id_user'] ?? 0);
        $pcode = $clientId > 0 ? (InfodentIdMapRepository::findExtId('client', $clientId) ?? '') : '';
        $filial = self::filialFromPayload($payload);
        $workdate = date('Ymd', $dtStart);
        $slots = InfodentApiClient::call('SCHEDULE', [
            'DCODE' => $dcode,
            'BDATE' => $workdate,
            'FDATE' => $workdate,
        ], $filial);
        $schedIdent = '';
        $depnum = '';
        $bhour = (int)date('G', $dtStart);
        $bmin = (int)date('i', $dtStart);
        foreach ($slots['rows'] as $slot) {
            if ((int)($slot['BHOUR'] ?? -1) === $bhour && (int)($slot['BMIN'] ?? -1) === $bmin) {
                $schedIdent = (string)($slot['SCHEDIDENT'] ?? $slot['SHEDIDENT'] ?? '');
                $depnum = (string)($slot['DEPNUM'] ?? '');
                break;
            }
        }
        if ($schedIdent === '' && $slots['rows'] !== []) {
            $schedIdent = (string)($slots['rows'][0]['SCHEDIDENT'] ?? $slots['rows'][0]['SHEDIDENT'] ?? '');
            $depnum = (string)($slots['rows'][0]['DEPNUM'] ?? '');
        }
        $name = trim((string)($payload['name'] ?? ''));
        $phone = trim((string)($payload['phone'] ?? ''));
        if ($clientId > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientId);
            if ($c !== null) {
                if ($name === '') {
                    $name = (string)($c['name'] ?? '');
                }
                if ($phone === '') {
                    $phone = (string)($c['tel'] ?? '');
                }
            }
        }
        $anote = trim($name . ($phone !== '' ? ', phone: ' . $phone : ''));
        $res = InfodentApiClient::call('SCHEDULE_REC_RESERVE', [
            'DCODE' => $dcode,
            'WORKDATE' => $workdate,
            'BHOUR' => (string)$bhour,
            'BMIN' => (string)$bmin,
            'FHOUR' => (string)(int)date('G', $dtEnd),
            'FMIN' => (string)(int)date('i', $dtEnd),
            'SHEDIDENT' => $schedIdent,
            'DEPNUM' => $depnum,
            'PCODE' => $pcode !== '' ? $pcode : '-1',
            'ANOTE' => $anote,
            'ONLINETYPE' => '0',
            'CALLERID' => $entity . ':' . $localId,
        ], $filial);
        if (!$res['ok']) {
            throw new RuntimeException((string)($res['error'] ?? 'SCHEDULE_REC_RESERVE failed'));
        }
        $schedId = '';
        foreach ($res['rows'] as $row) {
            if (!empty($row['SCHEDID'])) {
                $schedId = (string)$row['SCHEDID'];
                break;
            }
        }
        if ($schedId === '' && preg_match('#<SCHEDID>\s*([^<]+)\s*</SCHEDID>#', (string)$res['raw'], $m)) {
            $schedId = trim($m[1]);
        }
        if ($schedId !== '' && $entity === 'appointment') {
            InfodentIdMapRepository::upsert('appointment', $schedId, $localId);
        }
        if ($schedId !== '' && $entity === 'booking') {
            InfodentIdMapRepository::upsert('booking', $schedId, $localId);
        }
    }

    /** @param array<string,mixed> $payload */
    private static function pushRemove(int $localId, array $payload): void
    {
        unset($payload);
        $schedId = InfodentIdMapRepository::findExtId('appointment', $localId) ?? '';
        if ($schedId === '') {
            return;
        }
        $filial = self::defaultFilial();
        $res = InfodentApiClient::call('SCHEDULE_REC_REMOVE', [
            'SCHEDID' => $schedId,
        ], $filial);
        if (!$res['ok']) {
            throw new RuntimeException((string)($res['error'] ?? 'SCHEDULE_REC_REMOVE failed'));
        }
    }

    /** @param array<string,mixed> $payload */
    private static function filialFromPayload(array $payload): int
    {
        $branch = (int)($payload['id_branch'] ?? 0);
        if ($branch > 0) {
            $ext = InfodentIdMapRepository::findExtId('filial', $branch);
            if ($ext !== null && ctype_digit($ext)) {
                return (int)$ext;
            }
        }
        return self::defaultFilial();
    }

    private static function defaultFilial(): int
    {
        $rows = InfodentApiClient::filialRows();
        foreach ($rows as $row) {
            $fid = (int)($row['FILIAL'] ?? 0);
            if ($fid > 0) {
                return $fid;
            }
        }
        return 1;
    }
}
