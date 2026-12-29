<?php
declare(strict_types=1);

/** Registry of type=sms plugins. */
final class SmsProviders
{
    /** @var array<string,array<string,mixed>> */
    private static array $providers = [];

    /**
     * @param array{module:string,label_key:string,client_class:string,unverified?:bool,hint_key?:string,fields?:list<array<string,mixed>>} $meta
     */
    public static function register(string $id, array $meta): void
    {
        $id = strtolower(trim($id));
        if ($id === '' || empty($meta['module']) || empty($meta['client_class'])) {
            return;
        }
        $fields = [];
        foreach (is_array($meta['fields'] ?? null) ? $meta['fields'] : [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = strtolower(trim((string)($field['key'] ?? '')));
            if ($key === '' || !preg_match('/^[a-z0-9_]+$/', $key)) {
                continue;
            }
            $type = (string)($field['type'] ?? 'text');
            $fields[] = [
                'key' => $key,
                'type' => $type === 'password' ? 'password' : 'text',
                'secret' => $type === 'password' || !empty($field['secret']),
                'label_key' => (string)($field['label_key'] ?? $key),
                'max' => max(1, min(200, (int)($field['max'] ?? 120))),
            ];
        }
        self::$providers[$id] = [
            'id' => $id,
            'module' => (string)$meta['module'],
            'label_key' => (string)($meta['label_key'] ?? $id),
            'client_class' => (string)$meta['client_class'],
            'unverified' => !empty($meta['unverified']),
            'hint_key' => (string)($meta['hint_key'] ?? ''),
            'fields' => $fields,
        ];
    }

    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        EventBus::emit('sms.providers', ['providers' => []]);
        return self::$providers;
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        $all = self::all();
        return $all[$id] ?? null;
    }

    public static function client(string $id): ?object
    {
        $meta = self::get($id);
        if ($meta === null) {
            return null;
        }
        $class = (string)$meta['client_class'];
        if ($class === '' || !class_exists($class)) {
            return null;
        }
        return new $class();
    }
}
