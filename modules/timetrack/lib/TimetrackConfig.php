<?php
declare(strict_types=1);

final class TimetrackConfig
{
    public static function idleGapMinutes(): int
    {
        $v = (int)Config::get('timetrack', 'idle_gap_min', '30');
        return max(1, min(180, $v));
    }

    public static function rawRetentionDays(): int
    {
        $v = (int)Config::get('timetrack', 'raw_retention_days', '90');
        return max(7, min(3650, $v));
    }

    public static function saveGlobal(int $idleGapMin, int $rawRetentionDays): void
    {
        Config::set('timetrack', 'idle_gap_min', (string)max(1, min(180, $idleGapMin)));
        Config::set('timetrack', 'raw_retention_days', (string)max(7, min(3650, $rawRetentionDays)));
    }

    public static function timezone(): string
    {
        $default = (string)Config::get('app', 'timezone', 'UTC');
        return in_array($default, DateTimeZone::listIdentifiers(), true) ? $default : 'UTC';
    }

    /**
     * @return list<string>
     */
    public static function getProjectFolderRules(int $projectId): array
    {
        if ($projectId <= 0) {
            return [];
        }
        $stmt = Database::pdo()->prepare('SELECT FOLDER_RULES_JSON FROM base_timetrack_project_settings WHERE PROJECT_ID = ? LIMIT 1');
        $stmt->execute([$projectId]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $dec = json_decode($raw, true);
        if (!is_array($dec)) {
            return [];
        }
        return array_values(array_filter(array_map('strval', $dec), static fn (string $s): bool => trim($s) !== ''));
    }

    /**
     * @param list<string> $rules
     */
    public static function saveProjectFolderRules(int $projectId, array $rules): void
    {
        if ($projectId <= 0) {
            return;
        }
        $clean = [];
        foreach ($rules as $r) {
            $v = rtrim(trim((string)$r), '/\\');
            if ($v !== '' && !in_array($v, $clean, true)) {
                $clean[] = $v;
            }
        }
        $now = gmdate('Y-m-d H:i:s');
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
        $stmt = Database::pdo()->prepare(
            'INSERT INTO base_timetrack_project_settings (PROJECT_ID, FOLDER_RULES_JSON, UPDATED_AT)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE FOLDER_RULES_JSON = VALUES(FOLDER_RULES_JSON), UPDATED_AT = VALUES(UPDATED_AT)'
        );
        $stmt->execute([$projectId, $json, $now]);
    }

    /**
     * @return array<int,list<string>> project_id => rules
     */
    public static function listAllFolderRules(): array
    {
        $stmt = Database::pdo()->query('SELECT PROJECT_ID, FOLDER_RULES_JSON FROM base_timetrack_project_settings ORDER BY PROJECT_ID ASC');
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $dec = is_string($row['FOLDER_RULES_JSON'] ?? null) ? json_decode((string)$row['FOLDER_RULES_JSON'], true) : [];
            if (is_array($dec) && !empty($dec)) {
                $out[(int)$row['PROJECT_ID']] = array_values(array_map('strval', $dec));
            }
        }
        return $out;
    }
}
