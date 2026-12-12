<?php
declare(strict_types=1);

/** Ini settings for the appearance module (`cfg/modules/appearance.ini`). */
final class AppearanceConfig
{
    public static function defaultPack(): string
    {
        return self::safeId((string)Config::get('appearance', 'default_pack', 'liquid'));
    }

    /**
     * Soft-deleted / hidden pack ids (built-ins that were “deleted” on this instance).
     *
     * @return list<string>
     */
    public static function disabledPacks(): array
    {
        $raw = trim((string)Config::get('appearance', 'disabled_packs', ''));
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $id) {
            $id = self::safeId($id);
            if ($id !== '') {
                $out[] = $id;
            }
        }
        return array_values(array_unique($out));
    }

    public static function isDisabled(string $id): bool
    {
        $id = self::safeId($id);
        return $id !== '' && in_array($id, self::disabledPacks(), true);
    }

    /**
     * @param array{default_pack?:string,disabled_packs?:list<string>|string} $in
     */
    public static function save(array $in): void
    {
        $default = self::safeId((string)($in['default_pack'] ?? self::defaultPack()));
        Config::set('appearance', 'default_pack', $default);

        if (array_key_exists('disabled_packs', $in)) {
            $list = $in['disabled_packs'];
            if (is_string($list)) {
                $ids = [];
                foreach (explode(',', $list) as $id) {
                    $id = self::safeId($id);
                    if ($id !== '' && $id !== $default) {
                        $ids[] = $id;
                    }
                }
            } elseif (is_array($list)) {
                $ids = [];
                foreach ($list as $id) {
                    $id = self::safeId((string)$id);
                    if ($id !== '' && $id !== $default) {
                        $ids[] = $id;
                    }
                }
            } else {
                $ids = self::disabledPacks();
            }
            // Never soft-disable the default pack.
            $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== $default));
            Config::set('appearance', 'disabled_packs', implode(',', $ids));
        }
    }

    public static function disablePack(string $id): bool
    {
        $id = self::safeId($id);
        $default = self::defaultPack();
        if ($id === '' || $id === $default) {
            return false;
        }
        $list = self::disabledPacks();
        if (!in_array($id, $list, true)) {
            $list[] = $id;
        }
        Config::set('appearance', 'disabled_packs', implode(',', $list));
        return true;
    }

    public static function safeId(string $id): string
    {
        $id = strtolower(trim($id));
        if ($id === '' || $id === 'none' || $id === 'off' || $id === 'stock') {
            return '';
        }
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $id)) {
            return '';
        }
        return $id;
    }
}
