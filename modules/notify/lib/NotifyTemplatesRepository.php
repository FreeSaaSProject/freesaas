<?php
declare(strict_types=1);

/** CRUD for base_notify_templates. */
final class NotifyTemplatesRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_notify_templates');
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $rows = Database::pdo()->query('SELECT * FROM base_notify_templates ORDER BY NAME ASC, ID ASC')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map([self::class, 'hydrate'], $rows);
    }

    /** @return array<int,string> */
    public static function names(bool $enabledOnly = true): array
    {
        $out = [];
        foreach (self::listAll() as $row) {
            if ($enabledOnly && empty($row['enabled'])) {
                continue;
            }
            $out[(int)$row['id']] = (string)$row['name'];
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_notify_templates WHERE ID = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @param array<string,mixed> $in
     */
    public static function save(int $id, array $in): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('notify.err.table'));
        }
        $d = self::normalize($in);
        $now = time();
        if ($id > 0) {
            if (self::find($id) === null) {
                throw new InvalidArgumentException(t('notify.err.template_not_found'));
            }
            Database::pdo()->prepare(
                'UPDATE base_notify_templates SET NAME=?, DESCR=?, ENABLED=?, TEXT_BOT=?, TEXT_EMAIL=?, TEXT_SMS=?, SUBJECT=?, DTUPDATE=? WHERE ID=?'
            )->execute([$d['name'], $d['descr'], $d['enabled'], $d['text_bot'], $d['text_email'], $d['text_sms'], $d['subject'], $now, $id]);
            return $id;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_notify_templates (NAME, DESCR, ENABLED, TEXT_BOT, TEXT_EMAIL, TEXT_SMS, SUBJECT, DTCREATE, DTUPDATE)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([$d['name'], $d['descr'], $d['enabled'], $d['text_bot'], $d['text_email'], $d['text_sms'], $d['subject'], $now, $now]);
        return (int)Database::pdo()->lastInsertId();
    }

    public static function delete(int $id): bool
    {
        if ($id < 1 || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_notify_templates WHERE ID = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function normalize(array $in): array
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('notify.err.template_name'));
        }
        $sms = (string)($in['text_sms'] ?? '');
        if (trim($sms) !== '' && $sms !== NotifyTemplate::toPlain($sms)) {
            throw new InvalidArgumentException(t('notify.err.sms_html'));
        }
        return [
            'name' => mb_substr($name, 0, 255),
            'descr' => mb_substr(trim((string)($in['descr'] ?? '')), 0, 512),
            'enabled' => !array_key_exists('enabled', $in) || !empty($in['enabled']) ? 1 : 0,
            'text_bot' => (string)($in['text_bot'] ?? ''),
            'text_email' => (string)($in['text_email'] ?? ''),
            'text_sms' => NotifyTemplate::toPlain($sms),
            'subject' => mb_substr(trim((string)($in['subject'] ?? '')), 0, 255),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function hydrate(array $row): array
    {
        return [
            'id' => (int)$row['ID'],
            'name' => (string)$row['NAME'],
            'descr' => (string)$row['DESCR'],
            'enabled' => (int)$row['ENABLED'],
            'text_bot' => (string)($row['TEXT_BOT'] ?? ''),
            'text_email' => (string)($row['TEXT_EMAIL'] ?? ''),
            'text_sms' => (string)($row['TEXT_SMS'] ?? ''),
            'subject' => (string)($row['SUBJECT'] ?? ''),
            'dtcreate' => (int)$row['DTCREATE'],
            'dtupdate' => (int)$row['DTUPDATE'],
        ];
    }
}
