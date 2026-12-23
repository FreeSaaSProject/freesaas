<?php
declare(strict_types=1);

/**
 * Relative + absolute admin URLs for module entities (agents, bots, activity).
 * Each owning module answers EventBus `core.entity_link` with a path.
 * The platform does not hardcode product card routes.
 */
final class EntityLinks
{
    /**
     * Relative staff path or null when the entity is unknown / id invalid.
     */
    public static function path(string $module, string $entity, int $entityId): ?string
    {
        if ($entityId < 1) {
            return null;
        }
        $payload = EventBus::emit('core.entity_link', [
            'module' => strtolower(trim($module)),
            'entity' => strtolower(trim($entity)),
            'entity_id' => $entityId,
            'path' => null,
        ]);
        $path = is_array($payload) ? ($payload['path'] ?? null) : null;
        if (!is_string($path) || $path === '' || $path[0] !== '/') {
            return null;
        }

        return $path;
    }

    /** Absolute admin URL, or empty string when path unknown / admin base missing. */
    public static function adminUrl(string $module, string $entity, int $entityId): string
    {
        $path = self::path($module, $entity, $entityId);
        if ($path === null || $path === '') {
            return '';
        }
        return self::absolutize($path);
    }

    /** Turn a relative staff path into an absolute admin URL. */
    public static function absolutize(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        if (!class_exists('AppRuntime', false)) {
            return $path;
        }
        $abs = AppRuntime::adminUrl($path);
        return $abs !== '' ? $abs : $path;
    }

    /** @return array{open_url?:string,path?:string} */
    public static function openFields(string $module, string $entity, int $entityId): array
    {
        $path = self::path($module, $entity, $entityId);
        if ($path === null) {
            return [];
        }
        $out = ['path' => $path];
        $abs = self::absolutize($path);
        if ($abs !== '') {
            $out['open_url'] = $abs;
        }
        return $out;
    }
}
