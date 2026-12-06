<?php
declare(strict_types=1);

/**
 * Registry of bank provider plugins (OAuth/API or file).
 * Populated by type=bank modules via register() in their bootstrap (or EventBus banks.providers).
 */
final class BankProviders
{
    /** @var array<string,array<string,mixed>> */
    private static array $providers = [];

    private static bool $collected = false;

    /**
     * @param array{
     *   module:string,
     *   label_key:string,
     *   kind:string,
     *   unverified?:bool,
     *   client_class?:string
     * } $meta
     */
    public static function register(string $id, array $meta): void
    {
        $id = strtolower(trim($id));
        if ($id === '' || empty($meta['module']) || empty($meta['label_key'])) {
            return;
        }
        $kind = strtolower(trim((string)($meta['kind'] ?? 'oauth')));
        if ($kind !== 'file' && $kind !== 'oauth') {
            $kind = 'oauth';
        }
        self::$providers[$id] = [
            'id' => $id,
            'module' => (string)$meta['module'],
            'label_key' => (string)$meta['label_key'],
            'kind' => $kind,
            'unverified' => !empty($meta['unverified']),
            'client_class' => (string)($meta['client_class'] ?? ''),
        ];
    }

    /** Pull EventBus banks.providers once per request (plugins may also register() directly). */
    public static function collectFromEventBus(): void
    {
        if (self::$collected) {
            return;
        }
        self::$collected = true;
        if (!class_exists('EventBus', false)) {
            return;
        }
        $payload = EventBus::emit('banks.providers', ['providers' => []]);
        $list = is_array($payload['providers'] ?? null) ? $payload['providers'] : [];
        foreach ($list as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            self::register((string)$row['id'], $row);
        }
    }

    /** @return list<string> */
    public static function ids(?string $kind = null): array
    {
        self::collectFromEventBus();
        $out = [];
        foreach (self::$providers as $id => $meta) {
            if ($kind !== null && (string)$meta['kind'] !== $kind) {
                continue;
            }
            $out[] = $id;
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function meta(string $id): ?array
    {
        self::collectFromEventBus();
        $id = strtolower(trim($id));
        return self::$providers[$id] ?? null;
    }

    public static function has(string $id): bool
    {
        return self::meta($id) !== null;
    }

    public static function isFile(string $id): bool
    {
        $m = self::meta($id);
        return $m !== null && (string)$m['kind'] === 'file';
    }

    public static function isOauth(string $id): bool
    {
        $m = self::meta($id);
        return $m !== null && (string)$m['kind'] === 'oauth';
    }

    public static function label(string $id): string
    {
        $m = self::meta($id);
        if ($m === null) {
            return $id;
        }
        $key = (string)$m['label_key'];
        $t = t($key);
        return $t !== $key ? $t : $id;
    }

    /**
     * @return list<array{id:string,label:string,kind:string,module:string,unverified:bool}>
     */
    public static function options(?string $kind = null): array
    {
        $out = [];
        foreach (self::ids($kind) as $id) {
            $m = self::meta($id);
            if ($m === null) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'label' => self::label($id),
                'kind' => (string)$m['kind'],
                'module' => (string)$m['module'],
                'unverified' => !empty($m['unverified']),
            ];
        }
        return $out;
    }
}
