<?php
declare(strict_types=1);

/** IMAP + per-mailbox SMTP / From identity (base_mail_accounts). */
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
        return is_array($row) ? self::openAcc($row) : null;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function openAcc(array $row): array
    {
        return Secrets::openRow($row, 'base_mail_accounts', ['IMAP_PASS' => 'IMAP_PASS', 'SMTP_PASS' => 'SMTP_PASS']);
    }

    private static function sealPass(string $column, string $value): string
    {
        return (string)Secrets::protectDb($value, 'base_mail_accounts', $column, 512);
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
        return array_map([self::class, 'openAcc'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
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
        return $st ? array_map([self::class, 'openAcc'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    public static function hasAnySmtp(): bool
    {
        return self::findDefaultOutbound() !== null;
    }

    /**
     * Prefer shared (EMPLOYEE_ID=0) enabled mailbox with SMTP; else any enabled with SMTP.
     *
     * @return array<string,mixed>|null
     */
    public static function findDefaultOutbound(): ?array
    {
        if (!self::tableReady() || !Database::columnExists('base_mail_accounts', 'SMTP_HOST')) {
            return null;
        }
        $st = Database::pdo()->query(
            "SELECT * FROM base_mail_accounts
             WHERE ENABLED = 1 AND SMTP_HOST <> ''
             ORDER BY (EMPLOYEE_ID = 0) DESC, ID ASC
             LIMIT 1"
        );
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
        return is_array($row) ? self::openAcc($row) : null;
    }

    /**
     * Resolve SMTP transport for a mailbox. No global mail.ini fallback.
     *
     * @param array<string,mixed>|null $acc
     * @return array{
     *   host:string,port:int,encryption:string,user:string,pass:string,
     *   from_default:string,from_name:string,reply_to_default:string,source:string,
     *   configured:bool,account_id:int
     * }
     */
    public static function resolveSmtp(?array $acc): array
    {
        if ($acc === null || trim((string)($acc['SMTP_HOST'] ?? '')) === '') {
            return [
                'host' => '',
                'port' => 587,
                'encryption' => 'tls',
                'user' => '',
                'pass' => '',
                'from_default' => '',
                'from_name' => '',
                'reply_to_default' => '',
                'source' => 'none',
                'configured' => false,
                'account_id' => $acc !== null ? (int)($acc['ID'] ?? 0) : 0,
            ];
        }
        $enc = strtolower(trim((string)($acc['SMTP_ENCRYPTION'] ?? 'tls')));
        if (!in_array($enc, MailConfig::ENCRYPTIONS, true)) {
            $enc = 'tls';
        }
        $user = trim((string)($acc['SMTP_USER'] ?? ''));
        if ($user === '') {
            $user = trim((string)($acc['IMAP_USER'] ?? ''));
        }
        $pass = (string)($acc['SMTP_PASS'] ?? '');
        if ($pass === '') {
            $pass = (string)($acc['IMAP_PASS'] ?? '');
        }
        $from = trim((string)($acc['FROM_EMAIL'] ?? ''));
        if ($from === '') {
            $from = $user;
        }
        $port = (int)($acc['SMTP_PORT'] ?? 587);
        if ($port < 1 || $port > 65535) {
            $port = 587;
        }

        return [
            'host' => trim((string)$acc['SMTP_HOST']),
            'port' => $port,
            'encryption' => $enc,
            'user' => $user,
            'pass' => $pass,
            'from_default' => $from,
            'from_name' => trim((string)($acc['FROM_NAME'] ?? '')),
            'reply_to_default' => $from,
            'source' => 'account',
            'configured' => MailConfig::validEmail($from),
            'account_id' => (int)($acc['ID'] ?? 0),
        ];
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

        $smtpHost = trim((string)($data['smtp_host'] ?? ''));
        $smtpPort = max(1, min(65535, (int)($data['smtp_port'] ?? 587)));
        $smtpEnc = strtolower(trim((string)($data['smtp_encryption'] ?? 'tls')));
        if (!in_array($smtpEnc, MailConfig::ENCRYPTIONS, true)) {
            $smtpEnc = 'tls';
        }
        $smtpUser = trim((string)($data['smtp_user'] ?? ''));
        $smtpPassIn = array_key_exists('smtp_pass', $data) ? (string)$data['smtp_pass'] : null;
        $hasSmtpCols = Database::columnExists('base_mail_accounts', 'SMTP_HOST');

        if ($id > 0) {
            $row = self::find($id);
            if ($row === null) {
                throw new InvalidArgumentException(t('mail.err.account_not_found'));
            }
            $pass = (string)$row['IMAP_PASS'];
            if ($passIn !== null) {
                if ($passIn === '' || self::isMasked($passIn)) {
                    if ($passIn === '') {
                        $pass = '';
                    }
                } else {
                    $pass = $passIn;
                }
            }
            $smtpPass = $hasSmtpCols ? (string)($row['SMTP_PASS'] ?? '') : '';
            if ($smtpPassIn !== null) {
                if ($smtpPassIn === '' || self::isMasked($smtpPassIn)) {
                    if ($smtpPassIn === '') {
                        $smtpPass = '';
                    }
                } else {
                    $smtpPass = $smtpPassIn;
                }
            }

            $pass = self::sealPass('IMAP_PASS', $pass);
            $smtpPass = self::sealPass('SMTP_PASS', $smtpPass);
            if ($hasSmtpCols) {
                Database::pdo()->prepare(
                    'UPDATE base_mail_accounts SET EMPLOYEE_ID=?, NAME=?, FROM_EMAIL=?, FROM_NAME=?,
                     IMAP_HOST=?, IMAP_PORT=?, IMAP_ENCRYPTION=?, IMAP_USER=?, IMAP_PASS=?, IMAP_FOLDER=?,
                     SMTP_HOST=?, SMTP_PORT=?, SMTP_ENCRYPTION=?, SMTP_USER=?, SMTP_PASS=?,
                     ENABLED=?, UPDATED_AT=? WHERE ID=?'
                )->execute([
                    $employeeId, $name, $fromEmail, $fromName,
                    $imapHost, $imapPort, $enc, $imapUser, $pass, mb_substr($imapFolder, 0, 191),
                    $smtpHost, $smtpPort, $smtpEnc, $smtpUser, $smtpPass,
                    $enabled, $now, $id,
                ]);
            } else {
                Database::pdo()->prepare(
                    'UPDATE base_mail_accounts SET EMPLOYEE_ID=?, NAME=?, FROM_EMAIL=?, FROM_NAME=?,
                     IMAP_HOST=?, IMAP_PORT=?, IMAP_ENCRYPTION=?, IMAP_USER=?, IMAP_PASS=?, IMAP_FOLDER=?,
                     ENABLED=?, UPDATED_AT=? WHERE ID=?'
                )->execute([
                    $employeeId, $name, $fromEmail, $fromName,
                    $imapHost, $imapPort, $enc, $imapUser, $pass, mb_substr($imapFolder, 0, 191),
                    $enabled, $now, $id,
                ]);
            }
            return $id;
        }

        $pass = ($passIn !== null && !self::isMasked($passIn)) ? $passIn : '';
        $smtpPass = ($smtpPassIn !== null && !self::isMasked($smtpPassIn)) ? $smtpPassIn : '';
        $pass = self::sealPass('IMAP_PASS', $pass);
        $smtpPass = self::sealPass('SMTP_PASS', $smtpPass);
        if ($hasSmtpCols) {
            Database::pdo()->prepare(
                'INSERT INTO base_mail_accounts
                 (EMPLOYEE_ID, NAME, FROM_EMAIL, FROM_NAME, IMAP_HOST, IMAP_PORT, IMAP_ENCRYPTION, IMAP_USER, IMAP_PASS,
                  IMAP_FOLDER, SMTP_HOST, SMTP_PORT, SMTP_ENCRYPTION, SMTP_USER, SMTP_PASS,
                  ENABLED, CREATED_AT, UPDATED_AT)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $employeeId, $name, $fromEmail, $fromName, $imapHost, $imapPort, $enc, $imapUser, $pass,
                mb_substr($imapFolder, 0, 191), $smtpHost, $smtpPort, $smtpEnc, $smtpUser, $smtpPass,
                $enabled, $now, $now,
            ]);
        } else {
            Database::pdo()->prepare(
                'INSERT INTO base_mail_accounts
                 (EMPLOYEE_ID, NAME, FROM_EMAIL, FROM_NAME, IMAP_HOST, IMAP_PORT, IMAP_ENCRYPTION, IMAP_USER, IMAP_PASS,
                  IMAP_FOLDER, ENABLED, CREATED_AT, UPDATED_AT)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $employeeId, $name, $fromEmail, $fromName, $imapHost, $imapPort, $enc, $imapUser, $pass,
                mb_substr($imapFolder, 0, 191), $enabled, $now, $now,
            ]);
        }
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

    /** Public card without passwords. @param array<string,mixed> $row @return array<string,mixed> */
    public static function publicRow(array $row): array
    {
        $hasSmtp = array_key_exists('SMTP_HOST', $row);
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
            'smtp_host' => $hasSmtp ? (string)$row['SMTP_HOST'] : '',
            'smtp_port' => $hasSmtp ? (int)$row['SMTP_PORT'] : 587,
            'smtp_encryption' => $hasSmtp ? (string)$row['SMTP_ENCRYPTION'] : 'tls',
            'smtp_user' => $hasSmtp ? (string)$row['SMTP_USER'] : '',
            'smtp_pass_masked' => $hasSmtp ? self::mask((string)($row['SMTP_PASS'] ?? '')) : '',
            'has_smtp_pass' => $hasSmtp && (string)($row['SMTP_PASS'] ?? '') !== '',
            'has_smtp' => $hasSmtp && trim((string)$row['SMTP_HOST']) !== '',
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
