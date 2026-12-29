<?php
declare(strict_types=1);

/** People, groups and roles by name for the notify screens: nobody has to know an id. */
final class NotifyPick
{
    /** @return array<string,string> id => name */
    public static function staff(array $keep = []): array
    {
        if (!class_exists('UsersRepository', false)) {
            return [];
        }
        $out = [];
        foreach (UsersRepository::staffNamesIncluding(array_map('intval', $keep)) as $id => $name) {
            $out[(string)$id] = (string)$name;
        }
        return $out;
    }

    /** @return array<string,string> role id => name */
    public static function roles(int $keep = 0): array
    {
        $out = [];
        if (class_exists('StatusesRepository', false)) {
            foreach (StatusesRepository::listAll() as $s) {
                if ((int)$s['ENABLED'] === 1 || (int)$s['ID'] === $keep) {
                    $out[(string)(int)$s['ID']] = (string)$s['NAME'];
                }
            }
        }
        if ($keep > 0 && !isset($out[(string)$keep])) {
            $out[(string)$keep] = '#' . $keep;
        }
        return $out;
    }

    /** @return array<string,string> role flag => label */
    public static function flags(string $keep = ''): array
    {
        $out = [];
        if (class_exists('StatusesRepository', false)) {
            foreach (StatusesRepository::visibleFieldGroups() as $g) {
                if ((string)$g['title'] === 'core.statuses.group.main') {
                    continue; // name, enabled, staff kind: not rights
                }
                foreach ($g['fields'] as $f) {
                    if ((string)($f['type'] ?? '') === 'checkbox') {
                        $out[(string)$f['key']] = t((string)$f['label']);
                    }
                }
            }
            if ($keep !== '' && !isset($out[$keep])) {
                $out[$keep] = StatusesRepository::capabilityLabel($keep);
            }
        }
        return $out;
    }

    /**
     * Messenger groups the bots know. Key: "#<id of base_bot_chats>".
     *
     * @return array<string,string>
     */
    public static function chats(): array
    {
        $out = [];
        if (class_exists('BotChatsRepository', false) && BotChatsRepository::tableReady()) {
            foreach (BotChatsRepository::list(['enabled' => 1, 'limit' => 200])['items'] as $c) {
                $out['#' . (int)$c['id']] = self::chatLabel($c);
            }
        }
        return $out;
    }

    /**
     * Select value for a stored chat target: a raw chat id is matched with the known group when there is one.
     *
     * @param array<string,mixed> $t
     */
    public static function chatValue(array $t): string
    {
        $id = (int)($t['bot_chat_id'] ?? 0);
        if ($id > 0) {
            return '#' . $id;
        }
        $chatId = trim((string)($t['chat_id'] ?? ''));
        if ($chatId === '') {
            return '';
        }
        $row = self::chatRow($chatId, (string)($t['platform'] ?? ''));
        return $row !== null ? '#' . (int)$row['id'] : $chatId;
    }

    /** @param array<string,mixed> $t chat target */
    public static function chatName(array $t): string
    {
        $value = self::chatValue($t);
        if ($value === '') {
            return '';
        }
        if ($value[0] === '#' && class_exists('BotChatsRepository', false)) {
            $row = BotChatsRepository::find((int)substr($value, 1));
            return $row !== null ? self::chatLabel($row) : t('notify.pick.chat_gone');
        }
        $platform = (string)($t['platform'] ?? '') !== '' ? (string)$t['platform'] : NotifyConfig::get('default_platform');
        return self::chatLabel(['platform' => $platform, 'chat_id' => $value, 'title' => '']);
    }

    /** @return array<string,mixed>|null */
    private static function chatRow(string $chatId, string $platform): ?array
    {
        if (!class_exists('BotChatsRepository', false)) {
            return null;
        }
        return BotChatsRepository::findByChat($platform !== '' ? $platform : NotifyConfig::get('default_platform'), $chatId);
    }

    /** @param array<string,mixed> $c */
    private static function chatLabel(array $c): string
    {
        $title = trim((string)($c['title'] ?? ''));
        if ($title === '') {
            $title = trim((string)($c['description'] ?? ''));
        }
        if ($title === '') {
            $title = t('notify.pick.chat_untitled', ['id' => (string)$c['chat_id']]);
        }
        return $title . ' (' . NotifyText::channel((string)$c['platform']) . ')';
    }

    public static function canSearchClients(): bool
    {
        return class_exists('ClientsRepository', false) && Auth::can('clients.view');
    }

    /**
     * Search by name, phone or mail within what this user may see on /clients.
     *
     * @return array<string,string> id => "name · phone"
     */
    public static function clients(string $q, int $limit = 10): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2 || !self::canSearchClients()) {
            return [];
        }
        // Phones are stored as digits: "+7 (906) 123" must find 7906123.
        if (preg_match('/^[\d\s()+\-]+$/', $q) === 1) {
            $q = preg_replace('/\D+/', '', $q) ?? $q;
        }
        $out = [];
        foreach (ClientsRepository::list(['q' => $q, 'enabled' => '1', 'limit' => $limit])['items'] as $row) {
            $out[(string)(int)$row['id']] = self::clientLabel($row);
        }
        return $out;
    }

    /** Empty string when the client does not exist or this user may not see them. */
    public static function clientName(int $id): string
    {
        if ($id < 1 || !self::canSearchClients() || !ClientsRepository::canAccessClient($id)) {
            return '';
        }
        $row = ClientsRepository::find($id);
        return $row !== null ? self::clientLabel($row) : '';
    }

    /** @param array<string,mixed> $row */
    private static function clientLabel(array $row): string
    {
        $row = ClientsRepository::maskPiiRow($row, ClientsRepository::canViewPii());
        $name = trim((string)($row['name'] ?? ''));
        $tel = trim((string)($row['tel'] ?? ''));
        return ($name !== '' ? $name : '#' . (int)$row['id']) . ($tel !== '' && $tel !== $name ? ' · ' . $tel : '');
    }

    /**
     * Shared option lists for event conditions (EventBus `notify.options`).
     *
     * @return array<string,string>
     */
    public static function options(string $key): array
    {
        if ($key === 'notify.staff') {
            return self::staff();
        }
        if ($key === 'notify.weekdays') {
            $out = [];
            for ($i = 1; $i <= 7; $i++) {
                $out[(string)$i] = t('notify.weekday.' . $i);
            }
            return $out;
        }
        $out = [];
        if ($key === 'notify.branches' && class_exists('BranchesRepository', false)) {
            foreach (BranchesRepository::names() as $id => $name) {
                $out[(string)$id] = (string)$name;
            }
        }
        if ($key === 'catalog.categories' && class_exists('CategoriesRepository', false)) {
            foreach (CategoriesRepository::names() as $id => $name) {
                $out[(string)$id] = (string)$name;
            }
        }
        return $out;
    }
}
