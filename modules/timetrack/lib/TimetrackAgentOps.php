<?php
declare(strict_types=1);

/**
 * Surface A (/agent/timetrack/devices) — provision or revoke timetrack device tokens via agent_token.
 */
final class TimetrackAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('GET', '/agent/timetrack/devices', 'timetrack.devices.list', [self::class, 'listDevices'], [
            'description' => 'List timetrack devices (without token hashes) and enabled staff ids for provisioning',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/timetrack/devices', 'timetrack.devices.manage', [self::class, 'manageDevice'], [
            'description' => 'Create (default: user_id, device_id, optional label, source, send_titles) or revoke (action=revoke, id) a timetrack device token',
            'body' => ['action', 'id', 'user_id', 'device_id', 'label', 'source', 'send_titles'],
        ]);
        ModuleManager::registerRoute('/agent/timetrack/devices', [
            'module' => 'timetrack',
            'public' => true,
            'csrf' => false,
            'methods' => ['GET', 'POST'],
            'handler' => static function (): void {
                require_once base_path('app/agent_http.php');
            },
        ]);
    }

    /** @return array<string,mixed> */
    public static function listDevices(): array
    {
        $devices = [];
        foreach (TimetrackDeviceAuth::listDevices() as $d) {
            unset($d['TOKEN_HASH']);
            $devices[] = $d;
        }
        $staff = [];
        foreach (UsersRepository::listEnabledStaff() as $u) {
            $staff[] = [
                'id' => (int)($u['id'] ?? 0),
                'login' => (string)($u['login'] ?? ''),
                'name' => (string)($u['name'] ?? ''),
            ];
        }
        return ['ok' => true, 'devices' => $devices, 'staff' => $staff];
    }

    /** @return array<string,mixed> */
    public static function manageDevice(): array
    {
        $in = AgentOps::requestInput();
        $action = strtolower(trim((string)($in['action'] ?? 'create')));
        if ($action === 'revoke') {
            $id = max(0, (int)($in['id'] ?? 0));
            if ($id <= 0) {
                return ['ok' => false, 'error' => 'id_required'];
            }
            TimetrackDeviceAuth::revokeDevice($id);
            return ['ok' => true, 'revoked_id' => $id];
        }

        $userId = max(0, (int)($in['user_id'] ?? 0));
        $deviceId = trim((string)($in['device_id'] ?? ''));
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'user_id_required'];
        }
        if ($deviceId === '') {
            return ['ok' => false, 'error' => 'device_id_required'];
        }
        $label = trim((string)($in['label'] ?? $deviceId));
        $source = trim((string)($in['source'] ?? 'cursor'));
        $actorUserId = max(0, (int)($in['actor_user_id'] ?? $userId));

        $created = TimetrackDeviceAuth::createDevice($userId, $deviceId, $label, $source, $actorUserId);
        return [
            'ok' => true,
            'id' => $created['id'],
            'user_id' => $userId,
            'device_id' => $deviceId,
            'token' => $created['token'],
        ];
    }
}
