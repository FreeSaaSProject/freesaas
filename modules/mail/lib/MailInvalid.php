<?php
declare(strict_types=1);

/**
 * Permanent delivery failures: block further proactive enqueue for an address.
 * History is kept; addresses can be cleared after investigation.
 */
final class MailInvalid
{
    public const REASON_BOUNCE = 'bounce_permanent';
    public const REASON_MX = 'mx_invalid';
    public const REASON_MANUAL = 'manual';

    public static function tableReady(): bool
    {
        return Database::tableExists('base_mail_invalid');
    }

    public static function isBlocked(string $addr): bool
    {
        $addr = SmtpClient::cleanAddr($addr);
        if ($addr === '' || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_mail_invalid WHERE ADDR = ? AND CLEARED_AT = 0 LIMIT 1'
        );
        $st->execute([$addr]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function find(string $addr): ?array
    {
        $addr = SmtpClient::cleanAddr($addr);
        if ($addr === '' || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_mail_invalid WHERE ADDR = ? LIMIT 1');
        $st->execute([$addr]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function mark(
        string $addr,
        string $reason,
        int $sendId = 0,
        string $detail = '',
        int $inboundMsgId = 0
    ): void {
        $addr = SmtpClient::cleanAddr($addr);
        if ($addr === '' || !self::tableReady()) {
            return;
        }
        $now = time();
        $detail = mb_substr(trim($detail), 0, 512);
        $pdo = Database::pdo();
        $existing = self::find($addr);
        if ($existing !== null) {
            $pdo->prepare(
                'UPDATE base_mail_invalid SET REASON = ?, DETAIL = ?, SEND_ID = ?, INBOUND_MSG_ID = ?,
                 UPDATED_AT = ?, CLEARED_AT = 0 WHERE ID = ?'
            )->execute([
                substr($reason, 0, 64),
                $detail !== '' ? $detail : null,
                max(0, $sendId),
                max(0, $inboundMsgId),
                $now,
                (int)$existing['ID'],
            ]);
            return;
        }
        $pdo->prepare(
            'INSERT INTO base_mail_invalid
             (ADDR, REASON, DETAIL, SEND_ID, INBOUND_MSG_ID, CREATED_AT, UPDATED_AT, CLEARED_AT)
             VALUES (?,?,?,?,?,?,?,0)'
        )->execute([
            $addr,
            substr($reason, 0, 64),
            $detail !== '' ? $detail : null,
            max(0, $sendId),
            max(0, $inboundMsgId),
            $now,
            $now,
        ]);
    }

    public static function clear(string $addr): bool
    {
        $addr = SmtpClient::cleanAddr($addr);
        if ($addr === '' || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_mail_invalid SET CLEARED_AT = ?, UPDATED_AT = ? WHERE ADDR = ? AND CLEARED_AT = 0'
        );
        $st->execute([time(), time(), $addr]);
        return $st->rowCount() > 0;
    }
}
