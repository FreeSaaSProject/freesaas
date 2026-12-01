<?php
declare(strict_types=1);

/**
 * Compact integer dictionary for (module, entity) targets + operation/channel labels & card links.
 */
final class ActivityTargets
{
    public const OP_VIEW = 1;
    public const OP_CREATE = 2;
    public const OP_UPDATE = 3;
    public const OP_DELETE = 4;
    public const OP_CALL_IN = 5;
    public const OP_CALL_OUT = 6;
    public const OP_STATUS_CHANGE = 7;
    public const OP_COMMENT = 8;
    public const OP_BULK = 9;

    public const CHANNEL_UI = 1;
    public const CHANNEL_AGENT = 2;
    public const CHANNEL_BOT = 3;

    /** @var array<string,int>|null "module:entity" => id */
    private static $byKey = null;

    /** @var array<int,array{id:int,module:string,entity:string}>|null */
    private static $byId = null;

    public static function flushCache(): void
    {
        self::$byKey = null;
        self::$byId = null;
    }

    public static function tableReady(): bool
    {
        return Database::tableExists('base_activity_targets');
    }

    public static function normalizeToken(string $raw, string $fallback = 'record'): string
    {
        $clean = strtolower(trim($raw));
        $clean = (string)preg_replace('/[^a-z0-9_]/', '_', $clean);
        $clean = trim((string)preg_replace('/_+/', '_', $clean), '_');
        if ($clean === '') {
            return $fallback;
        }
        return substr($clean, 0, 32);
    }

    /** @return array<int,array{id:int,module:string,entity:string}> */
    public static function allById(): array
    {
        self::ensureLoaded();
        return self::$byId ?? [];
    }

    public static function findId(string $module, string $entity): int
    {
        $mod = self::normalizeToken($module, 'core');
        $ent = self::normalizeToken($entity, 'record');
        self::ensureLoaded();
        return self::$byKey[$mod . ':' . $ent] ?? 0;
    }

    public static function resolveId(string $module, string $entity): int
    {
        $mod = self::normalizeToken($module, 'core');
        $ent = self::normalizeToken($entity, 'record');
        $key = $mod . ':' . $ent;
        self::ensureLoaded();
        if (isset(self::$byKey[$key])) {
            return self::$byKey[$key];
        }
        if (!self::tableReady()) {
            return 0;
        }
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT IGNORE INTO `base_activity_targets` (`MODULE`, `ENTITY`) VALUES (?, ?)'
        )->execute([$mod, $ent]);
        self::flushCache();
        self::ensureLoaded();
        return self::$byKey[$key] ?? 0;
    }

    /** @return array<int,string> */
    public static function opCodes(): array
    {
        return [
            self::OP_VIEW => 'view',
            self::OP_CREATE => 'create',
            self::OP_UPDATE => 'update',
            self::OP_DELETE => 'delete',
            self::OP_CALL_IN => 'call_in',
            self::OP_CALL_OUT => 'call_out',
            self::OP_STATUS_CHANGE => 'status_change',
            self::OP_COMMENT => 'comment',
            self::OP_BULK => 'bulk',
        ];
    }

    public static function opCode(int $op): string
    {
        return self::opCodes()[$op] ?? 'update';
    }

    public static function opFromString(string $op): int
    {
        $norm = strtolower(trim($op));
        foreach (self::opCodes() as $id => $code) {
            if ($code === $norm) {
                return $id;
            }
        }
        return self::OP_UPDATE;
    }

    public static function opLabel(int $op): string
    {
        $code = self::opCode($op);
        return t('activity.op.' . $code);
    }

    public static function channelCode(int $channel): string
    {
        if ($channel === self::CHANNEL_AGENT) {
            return 'agent_mcp';
        }
        if ($channel === self::CHANNEL_BOT) {
            return 'bot';
        }
        return 'ui';
    }

    public static function channelLabel(int $channel): string
    {
        return t('activity.channel.' . self::channelCode($channel));
    }

    public static function entityLabel(string $entity): string
    {
        $key = 'activity.entity.' . $entity;
        $tr = t($key);
        return $tr !== $key ? $tr : $entity;
    }

    public static function moduleLabel(string $module): string
    {
        $meta = ModuleManager::get($module);
        if (is_array($meta) && !empty($meta['name']) && is_string($meta['name'])) {
            $tr = t($meta['name']);
            if ($tr !== $meta['name']) {
                return $tr;
            }
        }
        return $module;
    }

    public static function entityUrl(string $module, string $entity, int $entityId): ?string
    {
        if ($entityId < 1) {
            return null;
        }
        switch ($module . ':' . $entity) {
            case 'clients:client':
                return '/clients/' . $entityId;
            case 'acquisition:call':
                return '/acquisition/calls/' . $entityId . '/edit';
            case 'acquisition:source':
                return '/acquisition/sources/' . $entityId . '/edit';
            case 'crm:deal':
                return '/crm/deals/' . $entityId;
            case 'crm:company':
                return '/crm/companies/' . $entityId;
            case 'calendar:event':
                return '/calendar/events/' . $entityId . '/edit';
            case 'orders:order':
                return '/orders/' . $entityId;
            case 'procedures:procedure':
                return '/procedures/' . $entityId . '/edit';
            case 'ledger:move':
                return '/ledger/moves/' . $entityId . '/edit';
            case 'ledger:account':
                return '/accounts/' . $entityId . '/edit';
            case 'docs:doc':
                return '/documents/' . $entityId . '/edit';
            case 'core:ticket':
                return '/news/' . $entityId;
            case 'core:user':
                return '/users/' . $entityId;
        }
        return null;
    }

    public static function formatMinutes(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes < 60) {
            return t('activity.summary.unit.min', ['n' => $minutes]);
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return t('activity.summary.unit.hm', ['h' => $h, 'm' => $m]);
    }

    private static function ensureLoaded(): void
    {
        if (self::$byKey !== null) {
            return;
        }
        self::$byKey = [];
        self::$byId = [];
        if (!self::tableReady()) {
            return;
        }
        try {
            $st = Database::pdo()->query(
                'SELECT `ID`, `MODULE`, `ENTITY` FROM `base_activity_targets` ORDER BY `ID` ASC'
            );
            foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
                $id = (int)$row['ID'];
                $mod = (string)$row['MODULE'];
                $ent = (string)$row['ENTITY'];
                self::$byKey[$mod . ':' . $ent] = $id;
                self::$byId[$id] = [
                    'id' => $id,
                    'module' => $mod,
                    'entity' => $ent,
                ];
            }
        } catch (Throwable $e) {
            self::$byKey = [];
            self::$byId = [];
        }
    }
}
