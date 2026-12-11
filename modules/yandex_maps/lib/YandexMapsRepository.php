<?php
declare(strict_types=1);

final class YandexMapsRepository
{
    public static function listBranches(): array
    {
        if (!Database::tableExists('base_yandex_maps_branches')) {
            return [];
        }
        return Database::fetchAll('SELECT * FROM base_yandex_maps_branches ORDER BY ID_BRANCH ASC');
    }

    public static function getBranch(int $branchId): ?array
    {
        if (!Database::tableExists('base_yandex_maps_branches')) {
            return null;
        }
        $row = Database::fetchOne(
            'SELECT * FROM base_yandex_maps_branches WHERE ID_BRANCH = :b LIMIT 1',
            [':b' => $branchId]
        );
        return is_array($row) ? $row : null;
    }

    public static function upsertBranch(int $branchId, array $data): void
    {
        if (!Database::tableExists('base_yandex_maps_branches')) {
            return;
        }
        $now = time();
        Database::execute(
            'INSERT INTO base_yandex_maps_branches (ID_BRANCH, ORG_ID, MAP_URL, WIDGET_HTML, BOOKING_URL_OVERRIDE, ENABLED, UPDATED_AT)
             VALUES (:b, :org, :url, :w, :bo, :en, :ts)
             ON DUPLICATE KEY UPDATE
                ORG_ID = VALUES(ORG_ID),
                MAP_URL = VALUES(MAP_URL),
                WIDGET_HTML = VALUES(WIDGET_HTML),
                BOOKING_URL_OVERRIDE = VALUES(BOOKING_URL_OVERRIDE),
                ENABLED = VALUES(ENABLED),
                UPDATED_AT = VALUES(UPDATED_AT)',
            [
                ':b' => max(0, $branchId),
                ':org' => mb_substr(trim((string)($data['ORG_ID'] ?? '')), 0, 64),
                ':url' => mb_substr(trim((string)($data['MAP_URL'] ?? '')), 0, 512),
                ':w' => (string)($data['WIDGET_HTML'] ?? ''),
                ':bo' => mb_substr(trim((string)($data['BOOKING_URL_OVERRIDE'] ?? '')), 0, 512),
                ':en' => !empty($data['ENABLED']) ? 1 : 0,
                ':ts' => $now,
            ]
        );
    }

    public static function serviceMap(): array
    {
        if (!Database::tableExists('base_yandex_maps_services')) {
            return [];
        }
        $rows = Database::fetchAll('SELECT * FROM base_yandex_maps_services');
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['ID_PRODUCT']] = $r;
        }
        return $out;
    }

    public static function upsertService(int $productId, array $data): void
    {
        if ($productId < 1 || !Database::tableExists('base_yandex_maps_services')) {
            return;
        }
        $now = time();
        Database::execute(
            'INSERT INTO base_yandex_maps_services (ID_PRODUCT, EXPORT_ENABLED, CUSTOM_TITLE, CUSTOM_DESC, EXTERNAL_SERVICE_ID, UPDATED_AT)
             VALUES (:p, :en, :t, :d, :ext, :ts)
             ON DUPLICATE KEY UPDATE
                EXPORT_ENABLED = VALUES(EXPORT_ENABLED),
                CUSTOM_TITLE = VALUES(CUSTOM_TITLE),
                CUSTOM_DESC = VALUES(CUSTOM_DESC),
                EXTERNAL_SERVICE_ID = VALUES(EXTERNAL_SERVICE_ID),
                UPDATED_AT = VALUES(UPDATED_AT)',
            [
                ':p' => $productId,
                ':en' => !empty($data['EXPORT_ENABLED']) ? 1 : 0,
                ':t' => mb_substr(trim((string)($data['CUSTOM_TITLE'] ?? '')), 0, 255),
                ':d' => (string)($data['CUSTOM_DESC'] ?? ''),
                ':ext' => mb_substr(trim((string)($data['EXTERNAL_SERVICE_ID'] ?? '')), 0, 128),
                ':ts' => $now,
            ]
        );
    }

    public static function findAppointment(string $externalId): ?array
    {
        if ($externalId === '' || !Database::tableExists('base_yandex_maps_appointments')) {
            return null;
        }
        $row = Database::fetchOne(
            'SELECT * FROM base_yandex_maps_appointments WHERE EXTERNAL_APPOINTMENT_ID = :e LIMIT 1',
            [':e' => $externalId]
        );
        return is_array($row) ? $row : null;
    }

    public static function saveAppointment(string $externalId, int $orderId, string $status, array $payload = []): void
    {
        if ($externalId === '' || !Database::tableExists('base_yandex_maps_appointments')) {
            return;
        }
        $now = time();
        Database::execute(
            'INSERT INTO base_yandex_maps_appointments (EXTERNAL_APPOINTMENT_ID, ID_ORDER, STATUS, PAYLOAD_JSON, CREATED_AT, UPDATED_AT)
             VALUES (:e, :o, :s, :p, :c, :u)
             ON DUPLICATE KEY UPDATE
                ID_ORDER = VALUES(ID_ORDER),
                STATUS = VALUES(STATUS),
                PAYLOAD_JSON = VALUES(PAYLOAD_JSON),
                UPDATED_AT = VALUES(UPDATED_AT)',
            [
                ':e' => mb_substr($externalId, 0, 128),
                ':o' => $orderId,
                ':s' => mb_substr($status, 0, 32),
                ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                ':c' => $now,
                ':u' => $now,
            ]
        );
    }

    public static function log(string $kind, bool $ok, string $message, array $meta = []): void
    {
        if (!Database::tableExists('base_yandex_maps_sync_log')) {
            return;
        }
        Database::execute(
            'INSERT INTO base_yandex_maps_sync_log (KIND, OK, MESSAGE, META_JSON, CREATED_AT)
             VALUES (:k, :ok, :m, :meta, :ts)',
            [
                ':k' => mb_substr($kind, 0, 32),
                ':ok' => $ok ? 1 : 0,
                ':m' => mb_substr($message, 0, 512),
                ':meta' => $meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                ':ts' => time(),
            ]
        );
    }

    public static function recentLogs(int $limit = 20): array
    {
        if (!Database::tableExists('base_yandex_maps_sync_log')) {
            return [];
        }
        $lim = max(1, min(100, $limit));
        return Database::fetchAll('SELECT * FROM base_yandex_maps_sync_log ORDER BY ID DESC LIMIT ' . $lim);
    }
}
