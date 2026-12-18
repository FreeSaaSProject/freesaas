<?php
declare(strict_types=1);

final class SocialChannelsRepository
{
    public const DRIVERS = ['manual', 'telegram', 'max', 'sites', 'instagram', 'threads'];
    public const APPROVAL_MODES = ['manual_place', 'auto_after_approve', 'full_auto'];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_channels')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, DRIVER AS driver, NAME AS name, LOCALE AS locale, ENABLED AS enabled,
                    APPROVAL_MODE AS approval_mode, SETTINGS_JSON AS settings_json,
                    POLICY_OVERRIDE AS policy_override, NUM AS num,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_social_channels WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(bool $enabledOnly = false): array
    {
        if (!Database::tableExists('base_social_channels')) {
            return [];
        }
        $sql = 'SELECT ID AS id, DRIVER AS driver, NAME AS name, LOCALE AS locale, ENABLED AS enabled,
                       APPROVAL_MODE AS approval_mode, SETTINGS_JSON AS settings_json,
                       POLICY_OVERRIDE AS policy_override, NUM AS num,
                       DT_CREATE AS dt_create, DT_UPDATE AS dt_update
                FROM base_social_channels';
        if ($enabledOnly) {
            $sql .= ' WHERE ENABLED = 1';
        }
        $sql .= ' ORDER BY NUM ASC, ID ASC';
        $st = Database::pdo()->query($sql);
        $out = [];
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $out[] = self::normalize($row);
        }

        return $out;
    }

    /**
     * Public DTO without secrets.
     *
     * @return array<string,mixed>|null
     */
    public static function publicDto(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $id = (int)$row['id'];

        return [
            'id' => $id,
            'driver' => (string)$row['driver'],
            'name' => (string)$row['name'],
            'locale' => (string)$row['locale'],
            'enabled' => !empty($row['enabled']),
            'approval_mode' => (string)$row['approval_mode'],
            'settings' => is_array($row['settings'] ?? null) ? $row['settings'] : [],
            'policy_override' => (string)($row['policy_override'] ?? ''),
            'num' => (int)($row['num'] ?? 0),
            'secrets_configured' => SocialConfig::channelSecretsConfigured($id),
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $driver = (string)($data['driver'] ?? 'manual');
        if (!in_array($driver, self::DRIVERS, true)) {
            $driver = 'manual';
        }
        // Sites delivery is automatic (mount/cms); default full_auto so outbox does not wait for Mark.
        $defaultMode = $driver === 'sites' ? 'full_auto' : 'manual_place';
        $mode = array_key_exists('approval_mode', $data) ? (string)$data['approval_mode'] : $defaultMode;
        if (!in_array($mode, self::APPROVAL_MODES, true)) {
            $mode = $defaultMode;
        }
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_social_channels
                (DRIVER, NAME, LOCALE, ENABLED, APPROVAL_MODE, SETTINGS_JSON, POLICY_OVERRIDE, NUM, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $driver,
            substr(trim((string)($data['name'] ?? '')), 0, 255),
            substr(trim((string)($data['locale'] ?? '')), 0, 16),
            !empty($data['enabled']) ? 1 : 0,
            $mode,
            self::encodeSettings($data['settings'] ?? ($data['settings_json'] ?? [])),
            (string)($data['policy_override'] ?? ''),
            (int)($data['num'] ?? 0),
            $now,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        if (!empty($data['secrets']) && is_array($data['secrets'])) {
            SocialConfig::saveChannelSecrets($id, $data['secrets']);
        }
        SocialJournal::log('channel.create', 'channel', $id, ['driver' => $driver]);

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('channel not found');
        }
        $driver = array_key_exists('driver', $data) ? (string)$data['driver'] : (string)$row['driver'];
        if (!in_array($driver, self::DRIVERS, true)) {
            $driver = (string)$row['driver'];
        }
        $mode = array_key_exists('approval_mode', $data) ? (string)$data['approval_mode'] : (string)$row['approval_mode'];
        if (!in_array($mode, self::APPROVAL_MODES, true)) {
            $mode = (string)$row['approval_mode'];
        }
        $enabled = array_key_exists('enabled', $data) ? (!empty($data['enabled']) ? 1 : 0) : ((int)$row['enabled']);
        Database::pdo()->prepare(
            'UPDATE base_social_channels SET
                DRIVER=?, NAME=?, LOCALE=?, ENABLED=?, APPROVAL_MODE=?, SETTINGS_JSON=?, POLICY_OVERRIDE=?, NUM=?, DT_UPDATE=?
             WHERE ID=?'
        )->execute([
            $driver,
            substr(trim((string)($data['name'] ?? $row['name'])), 0, 255),
            substr(trim((string)($data['locale'] ?? $row['locale'])), 0, 16),
            $enabled,
            $mode,
            self::encodeSettings($data['settings'] ?? ($data['settings_json'] ?? $row['settings'])),
            (string)($data['policy_override'] ?? $row['policy_override']),
            (int)($data['num'] ?? $row['num']),
            time(),
            $id,
        ]);
        if (!empty($data['secrets']) && is_array($data['secrets'])) {
            SocialConfig::saveChannelSecrets($id, $data['secrets']);
        }
        SocialJournal::log('channel.update', 'channel', $id, ['driver' => $driver]);
    }

    public static function delete(int $id): void
    {
        if ($id < 1) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_social_channels WHERE ID = ?')->execute([$id]);
        SocialJournal::log('channel.delete', 'channel', $id, []);
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['enabled'] = (int)$row['enabled'];
        $row['num'] = (int)$row['num'];
        $row['dt_create'] = (int)$row['dt_create'];
        $row['dt_update'] = (int)$row['dt_update'];
        $settings = [];
        if (!empty($row['settings_json'])) {
            $decoded = json_decode((string)$row['settings_json'], true);
            if (is_array($decoded)) {
                $settings = $decoded;
            }
        }
        $row['settings'] = $settings;
        unset($row['settings_json']);

        return $row;
    }

    private static function encodeSettings(mixed $settings): ?string
    {
        if ($settings === null || $settings === '') {
            return null;
        }
        if (is_string($settings)) {
            $trim = trim($settings);
            if ($trim === '') {
                return null;
            }
            $decoded = json_decode($trim, true);

            return is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_UNICODE) : $trim;
        }
        if (is_array($settings)) {
            return json_encode($settings, JSON_UNESCAPED_UNICODE);
        }

        return null;
    }
}
