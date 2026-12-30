<?php
declare(strict_types=1);

/**
 * Channel adapters register here. The hub stores the same events
 * whether they arrive from a worker, an API poll, or a webhook.
 */
final class MessagesProviders
{
    /** @var array<string,array<string,mixed>> */
    private static array $providers = [];

    private static bool $booted = false;

    /**
     * @param array{
     *   module:string,
     *   label_key:string,
     *   delivery:string,
     *   capabilities?:list<string>
     * } $meta
     */
    public static function register(string $id, array $meta): void
    {
        $id = strtolower(trim($id));
        if ($id === '' || empty($meta['module'])) {
            return;
        }
        $delivery = (string)($meta['delivery'] ?? 'worker');
        if (!in_array($delivery, ['worker', 'api', 'webhook', 'edge'], true)) {
            $delivery = 'worker';
        }
        $caps = [];
        foreach (is_array($meta['capabilities'] ?? null) ? $meta['capabilities'] : [] as $cap) {
            $cap = strtolower(trim((string)$cap));
            if ($cap !== '') {
                $caps[] = $cap;
            }
        }
        self::$providers[$id] = [
            'id' => $id,
            'module' => (string)$meta['module'],
            'label_key' => (string)($meta['label_key'] ?? $id),
            'delivery' => $delivery,
            'capabilities' => $caps,
        ];
    }

    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        if (!self::$booted) {
            self::$booted = true;
            EventBus::emit('messages.providers', ['providers' => []]);
        }
        return self::$providers;
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        $all = self::all();
        return $all[$id] ?? null;
    }
}
