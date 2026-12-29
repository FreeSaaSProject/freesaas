<?php
declare(strict_types=1);

/**
 * Industries a customer starts from. The built-in list is short on purpose; an instance
 * pack adds its own through EventBus `configurator.industries`
 * (`items[] = ['id' => 'hotel', 'label' => '…']`) and lists them in its modules' presets.
 */
final class ConfiguratorIndustries
{
    /** @var list<array{id:string,label:string}>|null */
    private static ?array $cache = null;

    /** @return list<array{id:string,label:string}> */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $items = [];
        foreach (ConfiguratorManifest::INDUSTRIES as $id) {
            $items[] = ['id' => $id, 'label' => t('configurator.industry.' . $id)];
        }
        $payload = EventBus::emit('configurator.industries', ['items' => $items]);
        $out = [];
        $seen = [];
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : $items as $row) {
            $id = is_array($row) ? (string)($row['id'] ?? '') : '';
            if ($id === '' || isset($seen[$id]) || !preg_match('/^[a-z][a-z0-9_]{1,31}$/', $id)) {
                continue;
            }
            $seen[$id] = true;
            $label = trim((string)($row['label'] ?? ''));
            $out[] = ['id' => $id, 'label' => $label !== '' ? $label : $id];
        }

        return self::$cache = $out;
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_column(self::all(), 'id');
    }

    public static function label(string $id): string
    {
        foreach (self::all() as $row) {
            if ($row['id'] === $id) {
                return $row['label'];
            }
        }

        return '';
    }

    public static function clean(string $id): string
    {
        return in_array($id, self::ids(), true) ? $id : '';
    }
}
