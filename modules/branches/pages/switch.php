<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $target = isset($_POST['branch_id']) ? (int)$_POST['branch_id'] : 0;
        $active = BranchContext::switchBranch($target);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'active_branch_id' => $active,
                'can_view_all' => BranchContext::canViewAll(),
                'allowed_branch_ids' => BranchContext::allowedBranchIds(),
            ]);
            return;
        }
        $ret = trim((string)($_POST['return_to'] ?? ''));
        if ($ret === '' || $ret[0] !== '/' || strpos($ret, '//') === 0) {
            $ret = '/';
        }
        redirect($ret);
        return;
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 403);
            return;
        }
        flash_set('warn', $e->getMessage());
        redirect('/');
        return;
    }
}

$names = BranchesRepository::names(true);
$allowed = [];
foreach (BranchContext::allowedBranchIds() as $bid) {
    if (isset($names[$bid])) {
        $allowed[] = ['id' => $bid, 'name' => $names[$bid]];
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'is_active' => BranchContext::isActive(),
        'active_branch_id' => BranchContext::currentBranchId(),
        'can_view_all' => BranchContext::canViewAll(),
        'has_network_access' => BranchContext::hasNetworkAccess(),
        'allowed_branches' => $allowed,
    ]);
    return;
}

redirect('/branches');
