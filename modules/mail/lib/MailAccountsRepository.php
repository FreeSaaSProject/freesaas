<?php
declare(strict_types=1);

/** IMAP / From identity accounts (base_mail_accounts). */
final class MailAccountsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_mail_accounts');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_mail_accounts WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $employeeId = -1, bool $enabledOnly = false): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $where = ['1=1'];
        $params = [];
        if ($employeeId >= 0) {
            $where[] = 'EMPLOYEE_ID = ?';
            $params[] = $employeeId;
        }
        if ($enabledOnly) {
            $where[] = 'ENABLED = 1';
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_mail_accounts WHERE ' . implode(' AND ', $where)
            . ' ORDER BY EMPLOYEE_ID ASC, ID ASC'
        );
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function listEnabledForPoll(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->query(
            "SELECT * FROM base_mail_accounts WHERE ENABLED = 1 AND IMAP_HOST <> '' AND IMAP_USER <> '' ORDER BY ID ASC"
        );
        return $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function save(int $id, array $data): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('mail.err.table_accounts'));
        }
        $now = time();
        $name = mb_substr(trim((string)($data['name'] ?? '')), 0, 191);
        $fromEmail = trim((string)($data['from_email'] ?? ''));
        $fromName = mb_substr(trim((string)($data['from_name'] ?? '')), 0, 255);
        $imapHost = trim((string)($data['imap_host'] ?? ''));
        $imapPort = max(1, min(65535, (int)($data['imap_port'] ?? 993)));
        $enc = strtolower(trim((string)($data['imap_encryption'] ?? 'ssl')));
        if (!in_array($enc, ['ssl', 'tls', 'none'], true)) {
            $enc = 'ssl';
        }
        $imapUser = trim((string)($data['imap_user'] ?? ''));
        $imapFolder = trim((string)($data['imap_folder'] ?? 'INBOX'));
        if ($imapFolder === '') {
            $imapFolder = 'INBOX';
        }
        $employeeId = max(0, (int)($data['employee_id'] ?? 0));
        $enabled = !empty($data['enabled']) ? 1 : 0;
        $passIn = array_key_exists('imap_pass', $data) ? (string)$data['imap_pass'] : null;

        if ($id > 0) {
            $row = self::find($id);
            if ($row === null) {
                throw new InvalidArgumentException(t('mail.err.account_not_found'));
            }
            $pass = (string)$row['IMAP_PASS'];
            if ($passIn !== null) {
                if ($passIn === '' || self::isMasked($passIn)) {
                    // empty clears; masked keeps
                    if ($passIn === '') {
                        $pass = '';
                    }
                } else {
                    $pass = $passIn;
                }
            }
            Database::pdo()->prepare(
                'UPDATE base_mail_accounts SET EMPLOYEE_ID=?, NAME=?, FROM_EMAIL=?, FROM_NAME=?,
                 IMAP_HOST=?, IMAP_PORT=?, IMAP_ENCRYPTION=?, IMAP_USER=?, IMAP_PASS=?, IMAP_FOLDER=?,
                 ENABLED=?, UPDATED_AT=? WHERE ID=?'
            )->execute([
                $employeeId, $name, $fromEmail, $fromName,
                $imapHost, $imapPort, $enc, $imapUser, $pass, mb_substr($imapFolder, 0, 191),
                $enabled, $now, $id,
            ]);
            return $id;
        }

        $pass = ($passIn !== null && !self::isMasked($passIn)) ? $passIn : '';
        Database::pdo()->prepare(
            'INSERT INTO base_mail_accounts
             (EMPLOYEE_ID, NAME, FROM_EMAIL, FROM_NAME, IMAP_HOST, IMAP_PORT, IMAP_ENCRYPTION, IMAP_USER, IMAP_PASS,
              IMAP_FOLDER, ENABLED, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $employeeId, $name, $fromEmail, $fromName, $imapHost, $imapPort, $enc, $imapUser, $pass,
            mb_substr($imapFolder, 0, 191), $enabled, $now, $now,
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    public static function delete(int $id): bool
    {
        if ($id < 1 || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_mail_accounts WHERE ID = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    public static function touchPoll(int $id, int $lastUid, string $error = ''): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_mail_accounts SET LAST_UID = ?, LAST_POLL_AT = ?, LAST_ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([max(0, $lastUid), time(), mb_substr($error, 0, 512), time(), $id]);
    }

    /** Public card without password. @param array<string,mixed> $row @return array<string,mixed> */
    public static function publicRow(array $row): array
    {
        return [
            'id' => (int)$row['ID'],
            'employee_id' => (int)$row['EMPLOYEE_ID'],
            'name' => (string)$row['NAME'],
            'from_email' => (string)$row['FROM_EMAIL'],
            'from_name' => (string)$row['FROM_NAME'],
            'imap_host' => (string)$row['IMAP_HOST'],
            'imap_port' => (int)$row['IMAP_PORT'],
            'imap_encryption' => (string)$row['IMAP_ENCRYPTION'],
            'imap_user' => (string)$row['IMAP_USER'],
            'imap_pass_masked' => self::mask((string)$row['IMAP_PASS']),
            'has_imap_pass' => (string)$row['IMAP_PASS'] !== '',
            'imap_folder' => (string)$row['IMAP_FOLDER'],
            'enabled' => (int)$row['ENABLED'] === 1,
            'last_uid' => (int)$row['LAST_UID'],
            'last_poll_at' => (int)$row['LAST_POLL_AT'],
            'last_error' => (string)$row['LAST_ERROR'],
        ];
    }

    public static function mask(string $pass): string
    {
        if ($pass === '') {
            return '';
        }
        return str_repeat('•', min(12, max(8, strlen($pass))));
    }

    public static function isMasked(string $pass): bool
    {
        return $pass !== '' && (bool)preg_match('/^•+$/u', $pass);
    }
}
