<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$date = trim((string)($_GET['date'] ?? ''));
if ($date === '') {
    $date = date('Y-m-d');
}
$rawProducts = $_GET['product_ids'] ?? $_GET['products'] ?? '';
$productIds = [];
if (is_array($rawProducts)) {
    foreach ($rawProducts as $part) {
        $id = (int)$part;
        if ($id > 0) {
            $productIds[] = $id;
        }
    }
} else {
    $rawIds = trim((string)$rawProducts);
    if ($rawIds !== '') {
        foreach (preg_split('/[,\s]+/', $rawIds) ?: [] as $part) {
            $id = (int)$part;
            if ($id > 0) {
                $productIds[] = $id;
            }
        }
    }
}
$operatorId = isset($_GET['operator_id']) ? (int)$_GET['operator_id'] : 0;
$availOpts = [];
if (isset($_GET['branch_id']) && $_GET['branch_id'] !== '') {
    $reqBranch = max(0, (int)$_GET['branch_id']);
    if ($reqBranch > 0 && class_exists('BranchContext', false) && BranchContext::isActive()) {
        BranchContext::assertBranchAccess($reqBranch);
    }
    $availOpts['branch_id'] = $reqBranch;
}

try {
    $data = BookingAvailability::forDay(
        $date,
        $productIds,
        $operatorId > 0 ? $operatorId : null,
        null,
        false,
        null,
        null,
        $availOpts
    );
} catch (InvalidArgumentException $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
    }
    http_response_code(400);
    echo e($e->getMessage());
    return;
}

// Listing: thin to 15-min + first + after gap. Assert stays dense via BookingValidate.
foreach ($data['operators'] as $i => $op) {
    $slots = BookingSlots::filterListSlots(array_map('intval', $op['slots'] ?? []));
    $hhmm = [];
    foreach ($slots as $ts) {
        $hhmm[] = date('H:i', $ts);
    }
    $data['operators'][$i]['slots'] = $slots;
    $data['operators'][$i]['slots_hhmm'] = $hhmm;
    $data['operators'][$i]['available'] = $slots !== [];
}

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'availability' => $data]);
}

View::render('availability', [
    'title' => t('booking.module.name'),
    'availability' => $data,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('booking.module.name'), 'current' => true],
    ]),
], 'layout', 'booking');
