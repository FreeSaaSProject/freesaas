<?php
declare(strict_types=1);

/** Phone normalize + staff/client messenger link via base_bot_links. */
final class BotIdentity
{
    public static function normalizePhone(string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', $input);
        if ($digits === null || $digits === '') {
            return null;
        }
        if (strlen($digits) === 10) {
            return '7' . $digits;
        }
        if (strlen($digits) === 11 && ($digits[0] === '7' || $digits[0] === '8')) {
            return '7' . substr($digits, 1);
        }
        if (strlen($digits) >= 10) {
            return '7' . substr($digits, -10);
        }
        return null;
    }

    public static function chatIdValue($raw): string
    {
        if ($raw === null || $raw === '' || $raw === false) {
            return '';
        }
        $s = trim((string)$raw);
        if ($s === '' || $s === '0') {
            return '';
        }
        return $s;
    }

    /**
     * Stored staff/client phones are often 10 digits (927…) while Max/Telegram
     * verify as 11-digit 7… — match both exact and normalized forms.
     *
     * @return array<string,mixed>|null
     */
    public static function findStaffByPhone(string $tel): ?array
    {
        $row = self::findEnabledByPhone('base_users', $tel);
        if ($row === null) {
            return null;
        }
        return BotLinksRepository::mergeOnto($row, BotLinksRepository::SOURCE_STAFF);
    }

    /** @return array<string,mixed>|null */
    public static function findStaffByChat(string $platform, string $chatId): ?array
    {
        return BotLinksRepository::findEntityByChat(
            BotLinksRepository::SOURCE_STAFF,
            $platform,
            $chatId
        );
    }

    /** @return 'ok'|'conflict'|'fail' */
    public static function bindStaff(int $userId, string $platform, string $chatId): string
    {
        return BotLinksRepository::bindPlatform(
            BotLinksRepository::SOURCE_STAFF,
            $userId,
            $platform,
            $chatId
        );
    }

    public static function unbindStaff(int $userId, string $platform = ''): bool
    {
        return BotLinksRepository::unbindPlatform(
            BotLinksRepository::SOURCE_STAFF,
            $userId,
            $platform
        );
    }

    /** @return array<string,mixed>|null */
    public static function findClientByPhone(string $tel): ?array
    {
        $row = self::findEnabledByPhone('base_clients', $tel);
        if ($row === null) {
            return null;
        }
        return BotLinksRepository::mergeOnto($row, BotLinksRepository::SOURCE_CLIENT);
    }

    /**
     * @return list<string>
     */
    public static function phoneLookupVariants(string $tel): array
    {
        $norm = self::normalizePhone($tel);
        if ($norm === null || $norm === '') {
            $raw = preg_replace('/\D+/', '', $tel);
            return $raw !== null && $raw !== '' ? [$raw] : [];
        }
        $out = [$norm];
        if (strlen($norm) === 11 && $norm[0] === '7') {
            $local10 = substr($norm, 1);
            $out[] = $local10;
            $out[] = '8' . $local10;
        }
        return array_values(array_unique($out));
    }

    /** @return array<string,mixed>|null */
    private static function findEnabledByPhone(string $table, string $tel): ?array
    {
        if ($tel === '' || !Database::tableExists($table)) {
            return null;
        }
        $want = self::normalizePhone($tel) ?? $tel;
        $variants = self::phoneLookupVariants($want);
        if ($variants === []) {
            return null;
        }
        $pdo = Database::pdo();
        $placeholders = implode(',', array_fill(0, count($variants), '?'));
        $st = $pdo->prepare(
            "SELECT id, name, tel, enabled FROM `{$table}`
             WHERE tel IN ({$placeholders}) AND enabled = '1'
             ORDER BY id ASC LIMIT 1"
        );
        $st->execute($variants);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
        // Soft: same last 10 digits but stored with spaces/punctuation / odd prefix.
        $last10 = strlen($want) >= 10 ? substr($want, -10) : $want;
        if ($last10 === '') {
            return null;
        }
        $st = $pdo->prepare(
            "SELECT id, name, tel, enabled FROM `{$table}`
             WHERE enabled = '1' AND tel LIKE ?
             ORDER BY id ASC LIMIT 20"
        );
        $st->execute(['%' . $last10 . '%']);
        while ($cand = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($cand)) {
                continue;
            }
            $norm = self::normalizePhone((string)($cand['tel'] ?? ''));
            if ($norm !== null && $norm === $want) {
                return $cand;
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    public static function findClientByChat(string $platform, string $chatId): ?array
    {
        return BotLinksRepository::findEntityByChat(
            BotLinksRepository::SOURCE_CLIENT,
            $platform,
            $chatId
        );
    }

    /** @return 'ok'|'conflict'|'fail' */
    public static function bindClient(int $clientId, string $platform, string $chatId): string
    {
        $result = BotLinksRepository::bindPlatform(
            BotLinksRepository::SOURCE_CLIENT,
            $clientId,
            $platform,
            $chatId
        );
        if ($result === 'ok' && class_exists('ClientIdentity', false)) {
            // Channel type = transport platform id (extensible; clients does not hardcode messengers).
            ClientIdentity::syncChannel($clientId, $platform, $chatId);
        }
        return $result;
    }

    public static function unbindClient(int $clientId, string $platform = ''): bool
    {
        return BotLinksRepository::unbindPlatform(
            BotLinksRepository::SOURCE_CLIENT,
            $clientId,
            $platform
        );
    }

    /** @return array{telegram:string,max:string,bot_no_send:bool} */
    public static function staffTargets(int $userId): array
    {
        return BotLinksRepository::targets(BotLinksRepository::SOURCE_STAFF, $userId);
    }

    /** @return array{telegram:string,max:string,bot_no_send:bool} */
    public static function clientTargets(int $clientId): array
    {
        return BotLinksRepository::targets(BotLinksRepository::SOURCE_CLIENT, $clientId);
    }
}
