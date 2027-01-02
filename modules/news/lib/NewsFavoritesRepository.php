<?php
declare(strict_types=1);

/**
 * Staff favorites live on base_users.favorites (comma-separated news ids).
 * Schema stays in core history; runtime belongs to the news module.
 */
final class NewsFavoritesRepository
{
    /** @return list<int> */
    public static function favoriteIds(int $userId): array
    {
        if ($userId < 1 || !Database::tableExists('base_users') || !Database::columnExists('base_users', 'favorites')) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT favorites FROM base_users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $raw = (string)$st->fetchColumn();
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $p) {
            $n = (int)trim($p);
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        return $ids;
    }

    public static function setFavorites(int $userId, array $ids): void
    {
        if ($userId < 1 || !Database::columnExists('base_users', 'favorites')) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $st = Database::pdo()->prepare('UPDATE base_users SET favorites = ? WHERE id = ?');
        $st->execute([implode(',', $ids), $userId]);
    }

    public static function toggleFavorite(int $userId, int $newsId): bool
    {
        $fav = self::favoriteIds($userId);
        $set = array_flip($fav);
        if (isset($set[$newsId])) {
            unset($set[$newsId]);
            self::setFavorites($userId, array_keys($set));
            return false;
        }
        $set[$newsId] = true;
        self::setFavorites($userId, array_keys($set));
        return true;
    }
}
