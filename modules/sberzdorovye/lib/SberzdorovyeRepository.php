<?php
declare(strict_types=1);

final class SberzdorovyeRepository
{
    public static function tablesReady(): bool
    {
        return Database::tableExists('base_sberzdorovye_doctors')
            && Database::tableExists('base_sberzdorovye_services')
            && Database::tableExists('base_sberzdorovye_appointments')
            && Database::tableExists('base_sberzdorovye_sync_log');
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getDoctorByUserId(int $userId): ?array
    {
        if ($userId < 1 || !Database::tableExists('base_sberzdorovye_doctors')) {
            return null;
        }
        $row = Database::fetchOne(
            'SELECT * FROM base_sberzdorovye_doctors WHERE USER_ID = ? LIMIT 1',
            [$userId]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getDoctorByExternalId(string $externalId): ?array
    {
        $externalId = trim($externalId);
        if ($externalId === '' || !Database::tableExists('base_sberzdorovye_doctors')) {
            return null;
        }
        $row = Database::fetchOne(
            'SELECT * FROM base_sberzdorovye_doctors WHERE EXTERNAL_ID = ? LIMIT 1',
            [$externalId]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listDoctors(bool $onlyBookingEnabled = false): array
    {
        if (!Database::tableExists('base_sberzdorovye_doctors')) {
            return [];
        }
        $sql = 'SELECT * FROM base_sberzdorovye_doctors';
        if ($onlyBookingEnabled) {
            $sql .= ' WHERE BOOKING_ENABLED = 1';
        }
        $sql .= ' ORDER BY USER_ID ASC';
        return Database::fetchAll($sql);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function upsertDoctor(int $userId, array $data): void
    {
        if ($userId < 1 || !Database::tableExists('base_sberzdorovye_doctors')) {
            return;
        }
        $branchId = max(0, (int)($data['BRANCH_ID'] ?? 0));
        $externalId = trim((string)($data['EXTERNAL_ID'] ?? ''));
        $profileUrl = trim((string)($data['PROFILE_URL'] ?? ''));
        if ($profileUrl !== '' && !preg_match('#^https?://#i', $profileUrl)) {
            $profileUrl = '';
        }
        $bookingEnabled = !empty($data['BOOKING_ENABLED']) ? 1 : 0;
        $specialty = trim((string)($data['SPECIALTY'] ?? ''));
        $primaryProductId = max(0, (int)($data['PRIMARY_PRODUCT_ID'] ?? 0));

        Database::exec(
            'INSERT INTO base_sberzdorovye_doctors
                (USER_ID, BRANCH_ID, EXTERNAL_ID, PROFILE_URL, BOOKING_ENABLED, SPECIALTY, PRIMARY_PRODUCT_ID, SYNCED_AT)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                BRANCH_ID = VALUES(BRANCH_ID),
                EXTERNAL_ID = VALUES(EXTERNAL_ID),
                PROFILE_URL = VALUES(PROFILE_URL),
                BOOKING_ENABLED = VALUES(BOOKING_ENABLED),
                SPECIALTY = VALUES(SPECIALTY),
                PRIMARY_PRODUCT_ID = VALUES(PRIMARY_PRODUCT_ID),
                SYNCED_AT = VALUES(SYNCED_AT)',
            [$userId, $branchId, $externalId, $profileUrl, $bookingEnabled, $specialty, $primaryProductId, time()]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listServices(bool $onlyBookingEnabled = false): array
    {
        if (!Database::tableExists('base_sberzdorovye_services')) {
            return [];
        }
        $sql = 'SELECT * FROM base_sberzdorovye_services';
        if ($onlyBookingEnabled) {
            $sql .= ' WHERE BOOKING_ENABLED = 1';
        }
        $sql .= ' ORDER BY PRODUCT_ID ASC';
        return Database::fetchAll($sql);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getServiceByExternalId(string $externalId): ?array
    {
        $externalId = trim($externalId);
        if ($externalId === '' || !Database::tableExists('base_sberzdorovye_services')) {
            return null;
        }
        $row = Database::fetchOne(
            'SELECT * FROM base_sberzdorovye_services WHERE EXTERNAL_ID = ? LIMIT 1',
            [$externalId]
        );
        return is_array($row) ? $row : null;
    }

    public static function upsertService(int $productId, string $externalId, bool $bookingEnabled): void
    {
        if ($productId < 1 || !Database::tableExists('base_sberzdorovye_services')) {
            return;
        }
        Database::exec(
            'INSERT INTO base_sberzdorovye_services (PRODUCT_ID, EXTERNAL_ID, BOOKING_ENABLED, SYNCED_AT)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                EXTERNAL_ID = VALUES(EXTERNAL_ID),
                BOOKING_ENABLED = VALUES(BOOKING_ENABLED),
                SYNCED_AT = VALUES(SYNCED_AT)',
            [$productId, trim($externalId), $bookingEnabled ? 1 : 0, time()]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getAppointmentByExternalId(string $externalId): ?array
    {
        $externalId = trim($externalId);
        if ($externalId === '' || !Database::tableExists('base_sberzdorovye_appointments')) {
            return null;
        }
        $row = Database::fetchOne(
            'SELECT * FROM base_sberzdorovye_appointments WHERE EXTERNAL_APPOINTMENT_ID = ? LIMIT 1',
            [$externalId]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function saveAppointment(
        string $externalId,
        int $orderId,
        int $userId,
        int $clientId,
        string $status,
        array $payload
    ): void {
        if ($externalId === '' || !Database::tableExists('base_sberzdorovye_appointments')) {
            return;
        }
        $now = time();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        Database::exec(
            'INSERT INTO base_sberzdorovye_appointments
                (EXTERNAL_APPOINTMENT_ID, ORDER_ID, USER_ID, CLIENT_ID, STATUS, PAYLOAD_JSON, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                ORDER_ID = VALUES(ORDER_ID),
                USER_ID = VALUES(USER_ID),
                CLIENT_ID = VALUES(CLIENT_ID),
                STATUS = VALUES(STATUS),
                PAYLOAD_JSON = VALUES(PAYLOAD_JSON),
                UPDATED_AT = VALUES(UPDATED_AT)',
            [$externalId, $orderId, $userId, $clientId, $status, $json, $now, $now]
        );
    }

    public static function countAppointments(): int
    {
        if (!Database::tableExists('base_sberzdorovye_appointments')) {
            return 0;
        }
        $row = Database::fetchOne('SELECT COUNT(*) AS cnt FROM base_sberzdorovye_appointments');
        return (int)($row['cnt'] ?? 0);
    }

    public static function addLog(string $action, string $status, string $details): void
    {
        if (!Database::tableExists('base_sberzdorovye_sync_log')) {
            return;
        }
        Database::exec(
            'INSERT INTO base_sberzdorovye_sync_log (ACTION, STATUS, DETAILS, CREATED_AT) VALUES (?, ?, ?, ?)',
            [substr($action, 0, 64), substr($status, 0, 16), $details, time()]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function recentLogs(int $limit = 20): array
    {
        if (!Database::tableExists('base_sberzdorovye_sync_log')) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        return Database::fetchAll(
            'SELECT * FROM base_sberzdorovye_sync_log ORDER BY ID DESC LIMIT ' . $limit
        );
    }
}
