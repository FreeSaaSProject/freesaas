<?php
declare(strict_types=1);

final class SocialHashtagsRepository
{
    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_hashtags')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
             FROM base_social_hashtags WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['id'] = (int)$row['id'];
        $row['dt_create'] = (int)$row['dt_create'];

        return $row;
    }

    /** @return array<string,mixed>|null */
    public static function findBySlug(string $slug): ?array
    {
        $slug = self::slugify($slug);
        if ($slug === '' || !Database::tableExists('base_social_hashtags')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
             FROM base_social_hashtags WHERE SLUG = ? LIMIT 1'
        );
        $st->execute([$slug]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['id'] = (int)$row['id'];
        $row['dt_create'] = (int)$row['dt_create'];

        return $row;
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(): array
    {
        if (!Database::tableExists('base_social_hashtags')) {
            return [];
        }
        $st = Database::pdo()->query(
            'SELECT ID AS id, NAME AS name, SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
             FROM base_social_hashtags ORDER BY NAME ASC'
        );
        $out = [];
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $row['id'] = (int)$row['id'];
            $row['dt_create'] = (int)$row['dt_create'];
            $out[] = $row;
        }

        return $out;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $name = trim((string)($data['name'] ?? ''));
        $slug = trim((string)($data['slug'] ?? ''));
        if ($slug === '') {
            $slug = self::slugify($name);
        } else {
            $slug = self::slugify($slug);
        }
        Database::pdo()->prepare(
            'INSERT INTO base_social_hashtags (NAME, SLUG, NOTES, DT_CREATE) VALUES (?,?,?,?)'
        )->execute([
            substr($name, 0, 128),
            substr($slug, 0, 128),
            (string)($data['notes'] ?? ''),
            time(),
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        SocialJournal::log('hashtag.create', 'hashtag', $id, []);

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('hashtag not found');
        }
        $name = array_key_exists('name', $data) ? trim((string)$data['name']) : (string)$row['name'];
        $slug = array_key_exists('slug', $data) ? trim((string)$data['slug']) : (string)$row['slug'];
        if ($slug === '') {
            $slug = self::slugify($name);
        } else {
            $slug = self::slugify($slug);
        }
        Database::pdo()->prepare(
            'UPDATE base_social_hashtags SET NAME=?, SLUG=?, NOTES=? WHERE ID=?'
        )->execute([
            substr($name, 0, 128),
            substr($slug, 0, 128),
            (string)($data['notes'] ?? $row['notes']),
            $id,
        ]);
        SocialJournal::log('hashtag.update', 'hashtag', $id, []);
    }

    public static function delete(int $id): void
    {
        if ($id < 1) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_social_post_hashtags WHERE HASHTAG_ID = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM base_social_hashtags WHERE ID = ?')->execute([$id]);
        SocialJournal::log('hashtag.delete', 'hashtag', $id, []);
    }

    public static function slugify(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? '';
        $s = trim($s, '-');

        return $s !== '' ? $s : 'tag';
    }
}
