<?php
declare(strict_types=1);

final class OnecOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message:string}
     */
    public static function flushAll(int $limit = 20): array
    {
        $processed = 0;
        $errors = 0;
        foreach (OnecConnectionsRepository::all() as $conn) {
            if (empty($conn['enabled']) || empty($conn['push_enabled'])) {
                continue;
            }
            $r = self::flush((int)$conn['id'], $limit);
            $processed += $r['processed'];
            $errors += $r['errors'];
        }

        return ['ok' => $errors === 0, 'processed' => $processed, 'errors' => $errors, 'message' => ''];
    }

    /**
     * @return array{ok:bool,processed:int,errors:int,message:string}
     */
    public static function flush(int $connectionId, int $limit = 20): array
    {
        $conn = OnecConnectionsRepository::find($connectionId);
        if ($conn === null) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'not_found'];
        }
        if (empty($conn['push_enabled'])) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push_disabled'];
        }
        if (class_exists('ImportDataMode', false) && ImportDataMode::isPseudonymized()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'pseudonymized'];
        }
        $cfg = OnecConfigurations::get((string)$conn['config_id']);
        if (!$cfg instanceof OnecWritable) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'plugin_readonly'];
        }
        $io = OnecSync::writeTransportFor($conn, $cfg);
        $processed = 0;
        $errors = 0;
        foreach (OnecOutboxRepository::claimPending($connectionId, $limit) as $row) {
            $id = (int)$row['ID'];
            $payload = json_decode((string)($row['PAYLOAD_JSON'] ?? ''), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            try {
                $res = $cfg->push($conn, $io, (string)$row['ENTITY'], (int)$row['LOCAL_ID'], (string)$row['OP'], $payload);
                if (empty($res['ok'])) {
                    throw new RuntimeException((string)($res['error'] !== '' ? $res['error'] : 'push_failed'));
                }
                $ext = trim((string)($res['ext_id'] ?? ''));
                $mapEntity = self::mapEntity((string)$row['ENTITY']);
                if ($ext !== '' && $mapEntity !== '') {
                    ImportIdMapRepository::upsert('onec', (string)$conn['code'], $mapEntity, $ext, (int)$row['LOCAL_ID']);
                }
                OnecOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                OnecOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }

        return ['ok' => $errors === 0, 'processed' => $processed, 'errors' => $errors, 'message' => ''];
    }

    private static function mapEntity(string $entity): string
    {
        if ($entity === 'client') {
            return 'client';
        }
        if ($entity === 'appointment' || $entity === 'booking') {
            return 'appointment';
        }

        return '';
    }
}
