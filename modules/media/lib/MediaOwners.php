<?php
declare(strict_types=1);

/**
 * Registry of attachment owner tables / kinds / default visibility.
 *
 * @phpstan-type OwnerDef array{
 *   kinds:list<string>,
 *   visibility:string,
 *   allow_public:bool,
 *   replace_kinds:list<string>,
 *   upload_permission:string,
 *   library:bool,
 *   owner_only:bool
 * }
 */
final class MediaOwners
{
    public const LIBRARY = 'media_library';

    /** @var array<string,OwnerDef> */
    private static array $owners = [];

    /**
     * @param array{
     *   kinds?:list<string>,
     *   visibility?:string,
     *   allow_public?:bool,
     *   replace_kinds?:list<string>,
     *   upload_permission?:string,
     *   library?:bool,
     *   owner_only?:bool
     * } $def owner_only: no SUPERADMIN_ACCESS bypass and no trace on /media; access is decided by `media.owner.acl` alone
     */
    public static function register(string $ownerTable, array $def = []): void
    {
        $ownerTable = self::normalizeTable($ownerTable);
        if ($ownerTable === '') {
            return;
        }
        $kinds = [];
        foreach ($def['kinds'] ?? ['other'] as $k) {
            $k = self::normalizeKind((string)$k);
            if ($k !== '') {
                $kinds[] = $k;
            }
        }
        $kinds = array_values(array_unique($kinds));
        if ($kinds === []) {
            $kinds = ['other'];
        }
        $visibility = ((string)($def['visibility'] ?? 'private')) === 'public' ? 'public' : 'private';
        $allowPublic = array_key_exists('allow_public', $def)
            ? !empty($def['allow_public'])
            : ($visibility === 'public');
        $replace = [];
        foreach ($def['replace_kinds'] ?? [] as $k) {
            $k = self::normalizeKind((string)$k);
            if ($k !== '' && in_array($k, $kinds, true)) {
                $replace[] = $k;
            }
        }
        self::$owners[$ownerTable] = [
            'kinds' => $kinds,
            'visibility' => $visibility,
            'allow_public' => $allowPublic,
            'replace_kinds' => array_values(array_unique($replace)),
            'upload_permission' => trim((string)($def['upload_permission'] ?? '')),
            'library' => !empty($def['library']) || $ownerTable === self::LIBRARY,
            'owner_only' => !empty($def['owner_only']),
        ];
    }

    public static function reset(): void
    {
        self::$owners = [];
    }

    public static function isRegistered(string $ownerTable): bool
    {
        return isset(self::$owners[self::normalizeTable($ownerTable)]);
    }

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(self::$owners);
    }

    /**
     * @return OwnerDef|null
     */
    public static function get(string $ownerTable): ?array
    {
        $ownerTable = self::normalizeTable($ownerTable);
        return self::$owners[$ownerTable] ?? null;
    }

    /** @return list<string> */
    public static function kindsFor(string $ownerTable): array
    {
        $def = self::get($ownerTable);
        return $def !== null ? $def['kinds'] : [];
    }

    public static function isValidKind(string $ownerTable, string $kind): bool
    {
        return in_array(self::normalizeKind($kind), self::kindsFor($ownerTable), true);
    }

    public static function isLibrary(string $ownerTable): bool
    {
        $def = self::get($ownerTable);
        return $def !== null && !empty($def['library']);
    }

    public static function isOwnerOnly(string $ownerTable): bool
    {
        return !empty(self::get($ownerTable)['owner_only']);
    }

    public static function defaultVisibility(string $ownerTable): string
    {
        $def = self::get($ownerTable);
        return $def !== null ? $def['visibility'] : 'private';
    }

    public static function allowPublic(string $ownerTable): bool
    {
        $def = self::get($ownerTable);
        return $def !== null && !empty($def['allow_public']);
    }

    /** @return list<string> */
    public static function replaceKinds(string $ownerTable): array
    {
        $def = self::get($ownerTable);
        return $def !== null ? $def['replace_kinds'] : [];
    }

    public static function uploadPermission(string $ownerTable): string
    {
        $def = self::get($ownerTable);
        return $def !== null ? (string)$def['upload_permission'] : '';
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::$owners as $table => $def) {
            $out[] = [
                'owner_table' => $table,
                'kinds' => $def['kinds'],
                'visibility' => $def['visibility'],
                'allow_public' => $def['allow_public'],
                'replace_kinds' => $def['replace_kinds'],
                'upload_permission' => $def['upload_permission'],
                'library' => $def['library'],
                'owner_only' => $def['owner_only'],
            ];
        }
        return $out;
    }

    public static function normalizeTable(string $table): string
    {
        $table = strtolower(trim($table));
        $table = preg_replace('/[^a-z0-9_]/', '', $table) ?? '';
        return $table;
    }

    public static function normalizeKind(string $kind): string
    {
        $kind = strtolower(trim($kind));
        $kind = preg_replace('/[^a-z0-9_]/', '', $kind) ?? '';
        return $kind;
    }
}
