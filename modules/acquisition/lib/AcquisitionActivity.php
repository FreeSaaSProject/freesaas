<?php
declare(strict_types=1);

/**
 * Acquisition reports manual call actions. Auto-stubs from calendar, site, orders and MCP are skipped.
 */
final class AcquisitionActivity
{
    public static function register(): void
    {
        EventBus::on('acquisition.call.created', [self::class, 'onCreated']);
        EventBus::on('acquisition.call.updated', [self::class, 'onUpdated']);
        EventBus::on('activity.infer_target', static function ($p) {
            if (!is_array($p) || ($p['module'] ?? '') !== 'acquisition') {
                return $p;
            }
            $pattern = (string)($p['pattern'] ?? '');
            if (strpos($pattern, '/acquisition/calls') === 0) {
                $p['entity'] = 'call';
            } elseif (strpos($pattern, '/acquisition/sources') === 0) {
                $p['entity'] = 'source';
            }
            return $p;
        });
    }

    /** @param mixed $payload @return mixed */
    public static function onCreated($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $ch = strtolower(trim((string)($payload['channel'] ?? '')));
        if (in_array($ch, ['calendar', 'site', 'order', 'mcp'], true)) {
            return $payload;
        }
        $dir = (int)($payload['direction'] ?? 1);
        self::recordCall($payload, $dir === 2 ? 'call_out' : 'call_in');

        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onUpdated($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $prevRes = (int)($payload['prev_result_id'] ?? 0);
        $newRes = (int)($payload['result_id'] ?? 0);
        $dir = (int)($payload['direction'] ?? 1);
        $op = ($prevRes === 0 && $newRes > 0)
            ? ($dir === 2 ? 'call_out' : 'call_in')
            : 'update';
        self::recordCall($payload, $op);

        return $payload;
    }

    /** @param array<string,mixed> $payload */
    private static function recordCall(array $payload, string $op): void
    {
        $id = (int)($payload['id'] ?? 0);
        if ($id > 0) {
            EventBus::emit('activity.record', [
                'module' => 'acquisition',
                'entity' => 'call',
                'op' => $op,
                'entity_id' => $id,
            ]);
        }
        $cid = (int)($payload['client_id'] ?? 0);
        if ($cid > 0) {
            EventBus::emit('activity.record', [
                'module' => 'clients',
                'entity' => 'client',
                'op' => 'view',
                'entity_id' => $cid,
            ]);
        }
    }
}
