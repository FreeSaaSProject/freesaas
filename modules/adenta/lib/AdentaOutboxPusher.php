<?php
declare(strict_types=1);

/**
 * Adenta has no documented write API. Flush marks outbox rows done without a remote write.
 * Clinic changes arrive only through web-scripts.
 */
final class AdentaOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!AdentaConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!AdentaConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (AdentaOutboxRepository::claimPending($limit) as $row) {
            $id = (int)$row['id'];
            try {
                AdentaOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                AdentaOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        AdentaSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
            'processed' => $processed,
            'errors' => $errors,
            'message' => 'official Adenta web-scripts cannot write back into the desktop database',
        ]);
        return [
            'ok' => $errors === 0,
            'processed' => $processed,
            'errors' => $errors,
            'message' => 'official Adenta web-scripts cannot write back into the desktop database',
        ];
    }
}
