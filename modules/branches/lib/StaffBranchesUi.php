<?php
declare(strict_types=1);

/**
 * Staff list / picker labels when the branches module is active.
 */
final class StaffBranchesUi
{
    public static function active(): bool
    {
        return class_exists('BranchContext', false)
            && BranchContext::isActive()
            && StaffBranchesRepository::tableReady();
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onUsersQuery($payload): array
    {
        if (!is_array($payload) || !self::active()) {
            return is_array($payload) ? $payload : [];
        }
        $get = is_array($payload['get'] ?? null) ? $payload['get'] : [];
        $raw = trim((string)($get['branch_id'] ?? ''));
        $opts = is_array($payload['opts'] ?? null) ? $payload['opts'] : [];
        $ids = null;
        if ($raw === 'none') {
            $ids = self::withoutNetwork(StaffBranchesRepository::unassignedUserIds());
        } elseif ($raw !== '' && ctype_digit($raw) && (int)$raw > 0) {
            $branchId = (int)$raw;
            if (BranchContext::canAccessBranch($branchId, false) || !Auth::check()) {
                $ids = StaffBranchesRepository::userIdsForBranch($branchId);
            } else {
                $ids = [];
            }
        }
        if (is_array($ids)) {
            $opts['ids'] = $ids;
            $payload['opts'] = $opts;
        }

        $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
        if ($raw !== '') {
            $filters['branch_id'] = $raw === 'none' ? 'none' : (string)(int)$raw;
        }
        $payload['filters'] = $filters;
        $payload['filters_html'] = (string)($payload['filters_html'] ?? '') . self::filterHtml($opts, $raw);
        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onUsersList($payload): array
    {
        if (!is_array($payload) || !self::active()) {
            return is_array($payload) ? $payload : [];
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $userIds = [];
        foreach ($items as $row) {
            if (is_array($row) && (int)($row['id'] ?? 0) > 0) {
                $userIds[] = (int)$row['id'];
            }
        }
        $map = StaffBranchesRepository::mapForUsers($userIds);
        $names = BranchesRepository::names(false);
        foreach ($items as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = (int)($row['id'] ?? 0);
            $items[$i]['branches_label'] = self::summaryForUser($uid, $map[$uid] ?? [], $names, (int)($row['ID_STATUS'] ?? 0));
        }
        $payload['items'] = $items;
        $cols = is_array($payload['extra_columns'] ?? null) ? $payload['extra_columns'] : [];
        $cols[] = [
            'key' => 'branches_label',
            'label' => t('branches.users.col'),
            'format' => 'text',
        ];
        $payload['extra_columns'] = $cols;
        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onStaffRows($payload): array
    {
        if (!is_array($payload) || !self::active()) {
            return is_array($payload) ? $payload : [];
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $userIds = [];
        foreach ($items as $row) {
            if (is_array($row) && (int)($row['id'] ?? 0) > 0) {
                $userIds[] = (int)$row['id'];
            }
        }
        $map = StaffBranchesRepository::mapForUsers($userIds);
        $names = BranchesRepository::names(false);
        foreach ($items as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $uid = (int)($row['id'] ?? 0);
            $base = UsersRepository::staffOptionLabel($row);
            $suffix = self::suffixForUser($uid, $map[$uid] ?? [], $names, (int)($row['status_id'] ?? $row['ID_STATUS'] ?? 0));
            $items[$i]['label'] = $suffix !== '' ? ($base . ' · ' . $suffix) : $base;
        }
        $payload['items'] = $items;
        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onStaffLabels($payload): array
    {
        if (!is_array($payload) || !self::active()) {
            return is_array($payload) ? $payload : [];
        }
        $labels = is_array($payload['labels'] ?? null) ? $payload['labels'] : [];
        $userIds = [];
        foreach ($labels as $id => $_label) {
            $id = (int)$id;
            if ($id > 0) {
                $userIds[] = $id;
            }
        }
        $map = StaffBranchesRepository::mapForUsers($userIds);
        $names = BranchesRepository::names(false);
        $statusByUser = self::statusIds($userIds);
        foreach ($labels as $id => $label) {
            $uid = (int)$id;
            if ($uid < 1) {
                continue;
            }
            $suffix = self::suffixForUser($uid, $map[$uid] ?? [], $names, $statusByUser[$uid] ?? 0);
            if ($suffix !== '') {
                $labels[$id] = (string)$label . ' · ' . $suffix;
            }
        }
        $payload['labels'] = $labels;
        return $payload;
    }

    /**
     * @param array<string,mixed> $opts
     */
    private static function filterHtml(array $opts, string $selected): string
    {
        // Same visibility as /users, ignore sibling filters (q, enabled, status, branch).
        $facetOpts = [
            'enabled' => null,
            'limit' => 0,
            'offset' => 0,
        ];
        $listed = UsersRepository::list($facetOpts);
        $userIds = [];
        foreach ($listed['items'] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $userIds[] = $id;
            }
        }
        $map = StaffBranchesRepository::mapForUsers($userIds);
        $present = [];
        $hasNone = false;
        $statusByUser = [];
        foreach ($listed['items'] as $row) {
            $uid = (int)($row['id'] ?? 0);
            $statusByUser[$uid] = (int)($row['ID_STATUS'] ?? 0);
        }
        foreach ($userIds as $uid) {
            $bids = $map[$uid] ?? [];
            if ($bids === []) {
                if (!self::statusHasNetwork($statusByUser[$uid] ?? 0)) {
                    $hasNone = true;
                }
                continue;
            }
            foreach ($bids as $bid) {
                $present[$bid] = $bid;
            }
        }
        $allowed = array_fill_keys(BranchContext::allowedBranchIds(), true);
        if (!BranchContext::hasNetworkAccess()) {
            foreach (array_keys($present) as $bid) {
                if (!isset($allowed[$bid])) {
                    unset($present[$bid]);
                }
            }
        }
        $selectedId = ($selected !== '' && $selected !== 'none') ? (int)$selected : 0;
        if ($selectedId > 0) {
            $present[$selectedId] = $selectedId;
        }
        $names = BranchesRepository::names(false);
        $options = [];
        foreach ($present as $bid) {
            if (isset($names[$bid])) {
                $options[$bid] = $names[$bid];
            }
        }
        asort($options, SORT_STRING | SORT_FLAG_CASE);

        $html = '<select name="branch_id" data-auto-submit>';
        $html .= '<option value="">' . e(t('branches.users.filter_all')) . '</option>';
        foreach ($options as $bid => $name) {
            $html .= '<option value="' . (int)$bid . '"' . ($selectedId === (int)$bid ? ' selected' : '') . '>'
                . e($name) . '</option>';
        }
        if ($hasNone || $selected === 'none') {
            $html .= '<option value="none"' . ($selected === 'none' ? ' selected' : '') . '>'
                . e(t('branches.user_edit.none')) . '</option>';
        }
        $html .= '</select>';
        return $html;
    }

    /**
     * @param list<int> $branchIds
     * @param array<int,string> $names
     */
    private static function summaryForUser(int $userId, array $branchIds, array $names, int $statusId): string
    {
        if (self::statusHasNetwork($statusId) || ($userId > 0 && $statusId < 1 && BranchContext::hasNetworkAccess($userId))) {
            return t('branches.user_edit.all_by_role');
        }
        $labels = [];
        foreach ($branchIds as $bid) {
            if (isset($names[$bid])) {
                $labels[] = $names[$bid];
            }
        }
        return $labels !== [] ? implode(', ', $labels) : t('branches.user_edit.none');
    }

    /**
     * @param list<int> $branchIds
     * @param array<int,string> $names
     */
    private static function suffixForUser(int $userId, array $branchIds, array $names, int $statusId): string
    {
        if (self::statusHasNetwork($statusId) || ($userId > 0 && $statusId < 1 && BranchContext::hasNetworkAccess($userId))) {
            return t('branches.users.suffix_all');
        }
        $labels = [];
        foreach ($branchIds as $bid) {
            if (isset($names[$bid])) {
                $labels[] = $names[$bid];
            }
        }
        return implode(', ', $labels);
    }

    /** @var array<int,bool>|null */
    private static $networkStatus = null;

    private static function statusHasNetwork(int $statusId): bool
    {
        if ($statusId < 1) {
            return false;
        }
        if (self::$networkStatus === null) {
            self::$networkStatus = [];
            if (Database::tableExists('base_admin_statuses')) {
                $cols = 'ID, SUPERADMIN_ACCESS';
                if (Database::columnExists('base_admin_statuses', 'BRANCHES_ALL')) {
                    $cols .= ', BRANCHES_ALL';
                }
                $rows = Database::pdo()->query("SELECT {$cols} FROM base_admin_statuses")->fetchAll(PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $r) {
                    $id = (int)($r['ID'] ?? 0);
                    $all = !empty($r['SUPERADMIN_ACCESS']) || !empty($r['BRANCHES_ALL']);
                    if ($id > 0) {
                        self::$networkStatus[$id] = $all;
                    }
                }
            }
        }
        return !empty(self::$networkStatus[$statusId]);
    }

    /**
     * @param list<int> $userIds
     * @return array<int,int>
     */
    private static function statusIds(array $userIds): array
    {
        $want = [];
        foreach ($userIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $want[$id] = $id;
            }
        }
        if ($want === [] || !Database::tableExists('base_users') || !Database::columnExists('base_users', 'ID_STATUS')) {
            return [];
        }
        $in = implode(',', $want);
        $rows = Database::pdo()->query("SELECT id, ID_STATUS FROM base_users WHERE id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['id']] = (int)($r['ID_STATUS'] ?? 0);
        }
        return $out;
    }

    /**
     * @param list<int> $userIds
     * @return list<int>
     */
    private static function withoutNetwork(array $userIds): array
    {
        $statusByUser = self::statusIds($userIds);
        $out = [];
        foreach ($userIds as $id) {
            if (!self::statusHasNetwork($statusByUser[$id] ?? 0)) {
                $out[] = $id;
            }
        }
        return $out;
    }
}
