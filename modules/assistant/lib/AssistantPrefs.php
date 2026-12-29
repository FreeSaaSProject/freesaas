<?php
declare(strict_types=1);

/**
 * Per-user FAB prefs in base_user_prefs (not instance-wide).
 */
final class AssistantPrefs
{
    public const KEY_FAB_OFF = 'assistant.fab_off';

    public const KEY_HIDDEN_PATHS = 'assistant.fab_hidden_paths';

    public const KEY_BOT_AUTO_CONFIRM = 'assistant.bot_auto_confirm';

    public const KEY_BOT_AUTO_OPS = 'assistant.bot_auto_ops';

    public static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        $parsed = parse_url($path, PHP_URL_PATH);
        if (is_string($parsed) && $parsed !== '') {
            $path = $parsed;
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    public static function isFabOff(int $userId): bool
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return false;
        }
        return UserPrefsRepository::get($userId, self::KEY_FAB_OFF) === '1';
    }

    public static function setFabOff(int $userId, bool $off): void
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return;
        }
        if ($off) {
            UserPrefsRepository::set($userId, self::KEY_FAB_OFF, '1');
            return;
        }
        UserPrefsRepository::delete($userId, self::KEY_FAB_OFF);
    }

    /**
     * Write ops this user allowed the personal bot to run without asking.
     *
     * @return list<string>
     */
    public static function listBotAutoOps(int $userId): array
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return [];
        }
        self::dropLegacyBotAutoConfirm($userId);
        $raw = UserPrefsRepository::getJson($userId, self::KEY_BOT_AUTO_OPS);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $id) {
            $n = self::normalizeOpId((string)$id);
            if ($n === '' || isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $out[] = $n;
        }
        sort($out);
        return $out;
    }

    public static function isBotAutoOp(int $userId, string $opId): bool
    {
        $n = self::normalizeOpId($opId);
        return $n !== '' && in_array($n, self::listBotAutoOps($userId), true);
    }

    /**
     * True when every pending write is an op this user already allowed.
     *
     * @param list<mixed> $pending
     */
    public static function pendingBotAutoAllowed(int $userId, array $pending): bool
    {
        $ids = self::pendingOpIds($pending);
        if ($ids === []) {
            return false;
        }
        foreach ($ids as $id) {
            if (!self::isBotAutoOp($userId, $id)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string> $opIds
     */
    public static function allowBotAutoOps(int $userId, array $opIds): void
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return;
        }
        $list = self::listBotAutoOps($userId);
        $seen = array_fill_keys($list, true);
        foreach ($opIds as $id) {
            $n = self::normalizeOpId((string)$id);
            if ($n === '' || isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $list[] = $n;
        }
        sort($list);
        if ($list === []) {
            UserPrefsRepository::delete($userId, self::KEY_BOT_AUTO_OPS);
            return;
        }
        UserPrefsRepository::setJson($userId, self::KEY_BOT_AUTO_OPS, $list);
    }

    /**
     * @param list<string> $opIds
     */
    public static function revokeBotAutoOps(int $userId, array $opIds): void
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return;
        }
        $drop = [];
        foreach ($opIds as $id) {
            $n = self::normalizeOpId((string)$id);
            if ($n !== '') {
                $drop[$n] = true;
            }
        }
        $list = array_values(array_filter(
            self::listBotAutoOps($userId),
            static function (string $id) use ($drop): bool {
                return !isset($drop[$id]);
            }
        ));
        if ($list === []) {
            UserPrefsRepository::delete($userId, self::KEY_BOT_AUTO_OPS);
            return;
        }
        UserPrefsRepository::setJson($userId, self::KEY_BOT_AUTO_OPS, $list);
    }

    /**
     * @param list<mixed> $pending
     * @return list<string>
     */
    public static function pendingOpIds(array $pending): array
    {
        $out = [];
        $seen = [];
        foreach ($pending as $p) {
            if (!is_array($p)) {
                continue;
            }
            $n = self::normalizeOpId((string)($p['op_id'] ?? ''));
            if ($n === '' || isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $out[] = $n;
        }
        return $out;
    }

    public static function normalizeOpId(string $opId): string
    {
        $opId = trim($opId);
        if ($opId === '' || !preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $opId)) {
            return '';
        }
        return $opId;
    }

    private static function dropLegacyBotAutoConfirm(int $userId): void
    {
        if (UserPrefsRepository::get($userId, self::KEY_BOT_AUTO_CONFIRM) !== null) {
            UserPrefsRepository::delete($userId, self::KEY_BOT_AUTO_CONFIRM);
        }
    }

    /**
     * @return list<string>
     */
    public static function listHiddenPaths(int $userId): array
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return [];
        }
        $raw = UserPrefsRepository::getJson($userId, self::KEY_HIDDEN_PATHS);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $p) {
            $n = self::normalizePath((string)$p);
            if ($n === '' || isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            $out[] = $n;
        }
        sort($out);
        return $out;
    }

    public static function isPathHidden(int $userId, string $path): bool
    {
        $n = self::normalizePath($path);
        if ($n === '') {
            return false;
        }
        return in_array($n, self::listHiddenPaths($userId), true);
    }

    public static function hidePath(int $userId, string $path): void
    {
        $n = self::normalizePath($path);
        if ($userId < 1 || $n === '' || !class_exists('UserPrefsRepository', false)) {
            return;
        }
        $list = self::listHiddenPaths($userId);
        if (!in_array($n, $list, true)) {
            $list[] = $n;
            sort($list);
        }
        UserPrefsRepository::setJson($userId, self::KEY_HIDDEN_PATHS, $list);
    }

    public static function unhidePath(int $userId, string $path): void
    {
        $n = self::normalizePath($path);
        if ($userId < 1 || $n === '' || !class_exists('UserPrefsRepository', false)) {
            return;
        }
        $list = array_values(array_filter(
            self::listHiddenPaths($userId),
            static function (string $p) use ($n): bool {
                return $p !== $n;
            }
        ));
        if ($list === []) {
            UserPrefsRepository::delete($userId, self::KEY_HIDDEN_PATHS);
            return;
        }
        UserPrefsRepository::setJson($userId, self::KEY_HIDDEN_PATHS, $list);
    }

    /**
     * @param list<string> $paths
     */
    public static function unhidePaths(int $userId, array $paths): void
    {
        foreach ($paths as $p) {
            self::unhidePath($userId, (string)$p);
        }
    }

    /**
     * Full-page /assistant never gets a FAB; respect personal off + per-path hide.
     */
    public static function shouldShowFab(int $userId, string $path): bool
    {
        $n = self::normalizePath($path);
        if ($n === '/assistant' || strpos($n, '/assistant/') === 0) {
            return false;
        }
        if (self::isFabOff($userId)) {
            return false;
        }
        if (self::isPathHidden($userId, $n)) {
            return false;
        }
        return true;
    }
}
