<?php
declare(strict_types=1);

/**
 * Optional import entities beyond the core five (client, staff, service, procedure, cash_move).
 * Each one writes into a sibling module and is available only while that module is enabled and booted.
 *
 * Catalogue entities (branch, unit, procedure_type, category, cabinet, stock, promo_source, norm, price) keep their plain
 * external id in the pseudonymized mode, like services. Operational entities (shift, appointment, certificate,
 * accrual, call) are tokenised and purged by ImportPseudoExit.
 *
 * References are resolved through the id map: `client_external_id`, `staff_external_id`, `service_external_id`,
 * `material_external_id`, `branch_external_id`, `promo_source_external_id`.
 */
final class ImportExtensions
{
    /**
     * entity => [module, repository class, table, catalogue?, allowlist]
     * Order is the dependency order.
     */
    private const DEFS = [
        'branch' => ['branches', 'BranchesRepository', 'base_branches', true, ['title', 'code', 'enabled', 'num']],
        'unit' => ['units', 'UnitsRepository', 'base_units', true, ['title']],
        'procedure_type' => ['procedures', 'ProcedureTypesRepository', 'base_procedure_types', true, ['title', 'is_medical']],
        'category' => ['catalog', 'CategoriesRepository', 'base_categories', true, ['title', 'parent_external_id', 'hidden']],
        'cabinet' => ['cabinets', 'CabinetsRepository', 'base_cabinets', true, ['title', 'code', 'branch_external_id']],
        'stock' => ['stocks', 'StocksRepository', 'base_stocks', true, ['title', 'code', 'branch_external_id']],
        'promo_source' => ['acquisition', 'PromoSourcesRepository', 'base_promo_sources', true, ['title', 'enabled']],
        'price' => ['catalog', 'ProductsRepository', 'base_products', true, ['price', 'service_external_id', 'material_only']],
        'norm' => ['norms', 'NormsRepository', 'base_good_defaults', true, ['service_external_id', 'material_external_id', 'qty']],
        'shift' => ['workweeks', 'WorkweeksRepository', 'base_workweeks', false, ['dtstart', 'dtend', 'branch_external_id', 'cancelled']],
        'appointment' => ['orders', 'OrdersRepository', 'base_orders', false, [
            'dtstart', 'dtend', 'dt_create', 'status', 'state_title', 'summ', 'service_external_id', 'branch_external_id',
        ]],
        'certificate' => ['certificates', 'CertificatesRepository', 'base_certificates', false, [
            'kind', 'title', 'sale_amount', 'face_value', 'used_amount', 'qty', 'used_qty', 'dt_create', 'dt_expire',
            'archived', 'service_external_id',
        ]],
        'accrual' => ['payments', 'PaymentsRepository', 'base_payments', false, ['dt', 'summ', 'direction', 'period']],
        'call' => ['acquisition', 'CallsRepository', 'base_calls', false, [
            'dt', 'direction', 'result', 'branch_external_id', 'promo_source_external_id',
        ]],
        'ins_kind' => ['insurance', 'InsuranceKindsRepository', 'base_insurance_kinds', true, [
            'title', 'kind_type', 'agreement_external_id', 'has_limits', 'has_letters', 'enabled',
        ]],
        'ins_agree' => ['insurance', 'InsuranceAgreementsRepository', 'base_insurance_agreements', true, [
            'title', 'number', 'date_from', 'date_to', 'enabled',
        ]],
        'ins_policy' => ['insurance', 'InsurancePoliciesRepository', 'base_insurance_policies', false, [
            'kind_external_id', 'series', 'number', 'date_from', 'date_to', 'invalid', 'enabled',
        ]],
        'ins_visit' => ['insurance', 'InsuranceVisitsRepository', 'base_insurance_visits', false, [
            'dt', 'summ', 'pay_company', 'counterparty_key', 'not_by_policy', 'not_by_policy_sum',
            'branch_external_id', 'cancelled',
        ]],
    ];

    /** @var array<int,array<string,mixed>|null> */
    private static array $products = [];

    /** @return list<string> */
    public static function entities(): array
    {
        return array_keys(self::DEFS);
    }

    public static function has(string $entity): bool
    {
        return isset(self::DEFS[$entity]);
    }

    public static function module(string $entity): string
    {
        return self::DEFS[$entity][0] ?? '';
    }

    public static function isCatalogue(string $entity): bool
    {
        return (bool)(self::DEFS[$entity][3] ?? false);
    }

    /** @return list<string> */
    public static function allowlist(string $entity): array
    {
        return self::DEFS[$entity][4] ?? [];
    }

    /** The id-map entity that holds rows of this sink (prices patch services). */
    public static function mapEntity(string $entity): string
    {
        return $entity === 'price' ? 'service' : $entity;
    }

    public static function available(string $entity): bool
    {
        $d = self::DEFS[$entity] ?? null;
        if ($d === null) {
            return false;
        }
        return Config::moduleEnabled($d[0]) && class_exists($d[1], false) && Database::tableExists($d[2]);
    }

    /**
     * Purge targets of the operational entities (ImportPseudoExit).
     *
     * @param callable(list<string>):string $map
     * @return list<array{0:string,1:string,2:int}>
     */
    public static function purgeTargets(callable $map): array
    {
        return [
            ['base_certificate_ledger', 'ID_CERT IN (' . $map(['certificate']) . ')', 40],
            ['base_certificates', 'ID IN (' . $map(['certificate']) . ')', 45],
            ['base_payment_move_links', 'ID_PAYMENT IN (' . $map(['accrual']) . ')', 40],
            ['base_payments', 'ID IN (' . $map(['accrual']) . ')', 50],
            ['base_workweeks', 'ID IN (' . $map(['shift']) . ')', 50],
            ['base_orders', 'ID IN (' . $map(['appointment']) . ')', 50],
            ['base_calls', 'ID IN (' . $map(['call']) . ')', 50],
            ['base_insurance_visits', 'ID IN (' . $map(['ins_visit']) . ')', 50],
            ['base_insurance_policies', 'ID IN (' . $map(['ins_policy']) . ')', 50],
            ['base_staff_branches', 'USER_ID IN (' . $map(['staff']) . ')', 40],
        ];
    }

    /**
     * @param list<mixed> $rows
     * @return list<mixed>
     */
    public static function parentsFirst(array $rows): array
    {
        $parent = [];
        foreach ($rows as $r) {
            if (is_array($r)) {
                $parent[(string)($r['external_id'] ?? '')] = (string)($r['parent_external_id'] ?? '');
            }
        }
        $depth = static function ($r) use ($parent): int {
            $d = 0;
            $p = is_array($r) ? (string)($r['parent_external_id'] ?? '') : '';
            while ($p !== '' && isset($parent[$p]) && $d < 20) {
                $p = $parent[$p];
                $d++;
            }
            return $d;
        };
        usort($rows, static fn ($a, $b): int => $depth($a) <=> $depth($b));
        return $rows;
    }

    public static function ref(string $source, string $tenant, string $entity, $ext): int
    {
        $ext = is_scalar($ext) ? trim((string)$ext) : '';
        if ($ext === '' || $ext === '0') {
            return 0;
        }
        return (int)(ImportIdMapRepository::findLocalId($source, $tenant, $entity, $ext) ?? 0);
    }

    /** Remember that a staff member works in a branch (adds, never removes). */
    public static function linkStaffBranch(int $staffId, int $branchId): void
    {
        if ($staffId < 1 || $branchId < 1 || !self::available('branch') || !class_exists('StaffBranchesRepository', false)) {
            return;
        }
        $have = StaffBranchesRepository::branchIdsForUser($staffId);
        if (in_array($branchId, $have, true)) {
            return;
        }
        $default = StaffBranchesRepository::defaultBranchIdForUser($staffId);
        $have[] = $branchId;
        StaffBranchesRepository::saveForUser($staffId, $have, $default > 0 ? $default : $branchId);
    }

    /** First-touch acquisition source of a client; an existing source is kept. */
    public static function linkClientSource(int $clientId, int $sourceId): void
    {
        if ($clientId < 1 || $sourceId < 1 || !self::available('promo_source') || !Database::columnExists('base_clients', 'source_id')) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_clients SET source_id = ? WHERE id = ? AND source_id = 0')->execute([$sourceId, $clientId]);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string}
     */
    public static function apply(string $entity, string $source, string $tenant, array $row, bool $dryRun): array
    {
        $ext = trim((string)($row['external_id'] ?? ''));
        $res = static fn (string $action, int $id = 0, string $error = ''): array => ['action' => $action, 'external_id' => $ext, 'local_id' => $id, 'error' => $error];
        if ($ext === '') {
            return $res('error', 0, $entity . '.external_id required');
        }
        if (!self::available($entity)) {
            return $res('skip', 0, 'module_off');
        }
        $ref = static fn (string $e, string $key): int => self::ref($source, $tenant, $e, $row[$key] ?? '');
        $pseudo = !empty($row['_ps']);

        if ($entity === 'price') {
            $id = $ref('service', 'service_external_id') ?: self::ref($source, $tenant, 'service', $ext);
            $price = round((float)($row['price'] ?? 0), 4);
            $p = $id > 0 ? ProductsRepository::find($id) : null;
            if ($p === null || $price <= 0) {
                return $res('skip', 0, 'no_service');
            }
            if (!empty($row['material_only']) && empty($p['is_material'])) {
                return $res('skip', $id, 'not_material');
            }
            if (abs((float)$p['price'] - $price) < 0.005) {
                return $res('skip', $id);
            }
            if (!$dryRun) {
                Database::pdo()->prepare('UPDATE base_products SET price = ? WHERE id = ?')->execute([$price, $id]);
                unset(self::$products[$id]);
            }
            return $res('updated', $id);
        }

        $mapped = self::ref($source, $tenant, $entity, $ext);
        $repo = self::DEFS[$entity][1];
        $existing = $mapped > 0 ? $repo::find($mapped) : null;
        if ($existing === null) {
            $mapped = 0;
        }
        $title = trim((string)($row['title'] ?? ''));
        $branch = $ref('branch', 'branch_external_id');
        $staff = $ref('staff', 'staff_external_id');
        $client = $ref('client', 'client_external_id');

        $save = static function (callable $create, callable $update, bool $changed = true) use ($mapped, $dryRun, $res, $source, $tenant, $entity, $ext, $pseudo): array {
            if ($mapped > 0) {
                if (!$changed) {
                    return $res('skip', $mapped);
                }
                if (!$dryRun) {
                    $update($mapped);
                }
                return $res('updated', $mapped);
            }
            if ($dryRun) {
                return $res('created');
            }
            $id = (int)$create();
            ImportIdMapRepository::upsert($source, $tenant, $entity, $ext, $id, $pseudo && !self::isCatalogue($entity));
            return $res('created', $id);
        };

        switch ($entity) {
            case 'branch':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $enabled = isset($row['enabled']) ? (int)!empty($row['enabled']) : 1;
                $data = BranchesRepository::dataFromPost(['name' => $title, 'enabled' => $enabled], $existing);
                if ($existing === null) {
                    $data['num'] = (int)($row['num'] ?? 0);
                }
                return $save(
                    static fn () => BranchesRepository::create($data),
                    static fn (int $id) => BranchesRepository::update($id, $data),
                    $existing === null || (string)$existing['name'] !== $data['name'] || (int)$existing['enabled'] !== $enabled
                );

            case 'unit':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $data = UnitsRepository::dataFromPost(['name' => mb_substr($title, 0, 10), 'weight_req' => (int)($existing['weight_req'] ?? 0)]);
                return $save(
                    static fn () => UnitsRepository::create($data),
                    static fn (int $id) => UnitsRepository::update($id, $data),
                    $existing === null || (string)$existing['name'] !== $data['name']
                );

            case 'procedure_type':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $data = ProcedureTypesRepository::dataFromPost(['type' => $title] + ($existing ?? ['is_medical' => !empty($row['is_medical']) ? 1 : 0]));
                return $save(
                    static fn () => ProcedureTypesRepository::create($data),
                    static fn (int $id) => ProcedureTypesRepository::update($id, $data),
                    $existing === null || (string)$existing['type'] !== $data['type']
                );

            case 'category':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $parent = $ref('category', 'parent_external_id');
                $base = $existing ?? ['hidden' => !empty($row['hidden']) ? 1 : 0, 'name_short' => $title];
                $data = CategoriesRepository::dataFromPost(['name' => $title, 'parent_id' => $parent > 0 && $parent !== $mapped ? $parent : (int)($existing['parent_id'] ?? 0)] + $base);
                return $save(
                    static fn () => CategoriesRepository::create($data),
                    static fn (int $id) => CategoriesRepository::update($id, $data),
                    $existing === null || (string)$existing['name'] !== $data['name'] || (int)$existing['parent_id'] !== $data['parent_id']
                );

            case 'stock':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $branchId = $branch > 0 ? $branch : (int)($existing['id_branch'] ?? 0);
                $name = mb_substr($title, 0, 20);
                $data = StocksRepository::dataFromPost([
                    'name' => $name,
                    'descr' => mb_substr($title, 0, 255),
                    'operative' => (int)($existing['operative'] ?? 0),
                    'id_cabinet' => (int)($existing['id_cabinet'] ?? 0),
                    'id_branch' => $branchId,
                ]);
                return $save(
                    static fn () => StocksRepository::create($data),
                    static fn (int $id) => StocksRepository::update($id, $data),
                    $existing === null || (string)$existing['name'] !== $data['name'] || (string)$existing['descr'] !== $data['descr']
                        || (int)$existing['id_branch'] !== (int)$data['id_branch']
                );

            case 'cabinet':
                $code = trim((string)($row['code'] ?? ''));
                if ($pseudo && !ImportDataMode::keepStaffNames()) {
                    $title = '';
                }
                if ($title === '') {
                    $title = '#' . ($code !== '' ? $code : substr(md5($ext), 0, 6));
                }
                $branchId = $branch > 0 ? $branch : (int)($existing['id_branch'] ?? 0);
                if ($branchId < 1 && class_exists('BranchContext', false) && BranchContext::isActive()) {
                    return $res('skip', $mapped, 'no_branch');
                }
                $data = CabinetsRepository::dataFromPost(['name' => mb_substr($title, 0, 255), 'id_branch' => $branchId] + ($existing ?? []));
                return $save(
                    static fn () => CabinetsRepository::create($data),
                    static fn (int $id) => CabinetsRepository::update($id, $data),
                    $existing === null || (string)$existing['name'] !== $data['name'] || (int)$existing['id_branch'] !== (int)$data['id_branch']
                );

            case 'promo_source':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $data = ['name' => mb_substr($title, 0, 100), 'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1] + ($existing ?? ['src_enabled' => 1]);
                return $save(
                    static fn () => PromoSourcesRepository::save(null, $data),
                    static fn (int $id) => PromoSourcesRepository::save($id, $data),
                    $existing === null || (string)$existing['name'] !== $data['name'] || (int)$existing['enabled'] !== $data['enabled']
                );

            case 'norm':
                $service = $ref('service', 'service_external_id');
                $material = $ref('service', 'material_external_id');
                $qty = round((float)($row['qty'] ?? 0), 4);
                if ($service < 1 || $material < 1 || $qty <= 0) {
                    return $res('skip', $mapped, 'no_service');
                }
                $data = NormsRepository::dataFromPost(['id_proc' => $service, 'id_good' => $material, 'qtyu2' => $qty]);
                return $save(
                    static fn () => NormsRepository::create($data),
                    static fn (int $id) => NormsRepository::update($id, $data),
                    $existing === null || abs((float)$existing['qtyu2'] - $qty) > 0.0001 || (int)$existing['id_proc'] !== $service || (int)$existing['id_good'] !== $material
                );

            case 'shift':
                if ($staff < 1) {
                    return $res('skip', 0, 'no_staff');
                }
                if (!empty($row['cancelled'])) {
                    if ($existing === null || ($branch > 0 && (int)$existing['id_branch'] !== $branch)) {
                        return $res('skip', $mapped);
                    }
                    if (!$dryRun) {
                        WorkweeksRepository::delete($mapped);
                        ImportIdMapRepository::deleteByLocal($source, $tenant, 'shift', $mapped);
                    }
                    return $res('updated', 0);
                }
                $start = (int)($row['dtstart'] ?? 0);
                $end = (int)($row['dtend'] ?? 0);
                if ($start < 1 || $end <= $start) {
                    return $res('skip', $mapped, 'bad_time');
                }
                $day = (int)strtotime(date('Y-m-d 00:00:00', $start));
                $lane = self::shiftLane($start, $end);
                if ($existing === null && WorkweeksRepository::findByDayOperator($day, $staff) !== null) {
                    return $res('skip', 0, 'day_taken');
                }
                $branchId = $branch > 0 ? $branch : (int)($existing['id_branch'] ?? 0);
                if ($branchId < 1 && class_exists('BranchContext', false) && BranchContext::isActive()) {
                    return $res('skip', $mapped, 'no_branch');
                }
                if (!$dryRun) {
                    self::linkStaffBranch($staff, $branchId);
                }
                return $save(
                    static fn () => WorkweeksRepository::assign($day, $staff, $lane, 1, 0, $branchId),
                    static fn (int $id) => WorkweeksRepository::update($id, $lane, (int)$existing['mas_max'], (int)$existing['id_table'], $branchId),
                    $existing === null || (int)$existing['price_col'] !== $lane || (int)$existing['id_branch'] !== $branchId
                );

            case 'appointment':
                $start = (int)($row['dtstart'] ?? 0);
                if ($start < 1) {
                    return $res('skip', $mapped, 'bad_time');
                }
                $status = match ((string)($row['status'] ?? '')) {
                    'done' => 'complete',
                    'cancelled' => 'userCancelPay',
                    default => 'cashComplete',
                };
                $service = $ref('service', 'service_external_id');
                $lines = [];
                $summ = max(0.0, (float)($row['summ'] ?? 0));
                $p = $service > 0 ? self::product($service) : null;
                if ($p !== null) {
                    $lines[] = ['id' => $service, 'name' => (string)$p['name'], 'price' => (float)$p['price']];
                    $summ = $summ > 0 ? $summ : (float)$p['price'];
                }
                $phone = '';
                if (!$pseudo && $client > 0 && class_exists('ClientsRepository', false)) {
                    $c = ClientsRepository::find($client);
                    $phone = (string)(ImportPhone::normalize((string)($c['tel'] ?? '')) ?? '');
                }
                $end = (int)($row['dtend'] ?? 0);
                $comment = trim((string)($row['state_title'] ?? ''));
                if ($end > $start) {
                    $comment = trim(date('H:i', $start) . '–' . date('H:i', $end) . ($comment !== '' ? ' · ' . $comment : ''));
                }
                $data = [
                    'dt_create' => (int)($row['dt_create'] ?? 0) ?: $start,
                    'dt_event' => $start,
                    'id_user' => $client,
                    'id_cosmetolog' => $staff,
                    'cart_lines' => $lines,
                    'phone' => $phone,
                    'status' => $status,
                    'comment' => mb_substr($comment, 0, 255),
                    'summ' => $summ,
                    'id_branch' => $branch > 0 ? $branch : (int)($existing['id_branch'] ?? 0),
                ];
                if (!$dryRun) {
                    self::linkStaffBranch($staff, $data['id_branch']);
                }
                $changed = $existing === null
                    || (int)$existing['dt_event'] !== $start || (int)$existing['id_user'] !== $client
                    || (int)$existing['id_cosmetolog'] !== $staff || (string)$existing['status'] !== $status
                    || (string)$existing['comment'] !== $data['comment'] || (int)$existing['id_branch'] !== $data['id_branch']
                    || (int)($existing['cart_lines'][0]['id'] ?? 0) !== ($p !== null ? $service : 0);
                return $save(
                    static fn () => OrdersRepository::saveMirror(0, $data),
                    static fn (int $id) => OrdersRepository::saveMirror($id, $data),
                    $changed
                );

            case 'certificate':
                return self::certificate($row, $existing, $client, $ref('service', 'service_external_id'), $save, $res);

            case 'accrual':
                $sum = round(abs((float)($row['summ'] ?? 0)), 2);
                $dt = (int)($row['dt'] ?? 0);
                if ($staff < 1 || $sum <= 0 || $dt < 1) {
                    return $res('skip', $mapped, 'no_staff');
                }
                $dir = (int)($row['direction'] ?? 1) < 0 ? -1 : 1;
                $period = preg_match('/^\d{4}-\d{2}$/', (string)($row['period'] ?? '')) === 1 ? (string)$row['period'] : date('Y-m', $dt);
                $data = [
                    'user_id' => $staff, 'dt' => $dt, 'descr' => '[import:' . $source . '] ' . $period,
                    'direction' => $dir, 'sum' => $sum, 'account' => 0, 'dt_create' => time(), 'user_signed' => 0,
                    'comment_id' => 0, 'is_partner' => 0, 'admin_inworked' => 0, 'dt_admin_inworked' => 0,
                    'admin_signed' => 0, 'dt_admin_signed' => 0, 'accept_user' => 0, 'dt_accept' => 0, 'movement_linked' => 0,
                ];
                return $save(
                    static fn () => PaymentsRepository::create($data),
                    static fn (int $id) => PaymentsRepository::update($id, ['user_id' => $staff, 'dt' => $dt, 'direction' => $dir, 'sum' => $sum] + $existing),
                    $existing === null || abs((float)$existing['sum'] - $sum) > 0.005 || (int)$existing['user_id'] !== $staff || (int)$existing['direction'] !== $dir
                );

            case 'ins_agree':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $data = [
                    'title' => mb_substr($title, 0, 255),
                    'number' => mb_substr(trim((string)($row['number'] ?? '')), 0, 64),
                    'date_from' => is_string($row['date_from'] ?? null) ? $row['date_from'] : null,
                    'date_to' => is_string($row['date_to'] ?? null) ? $row['date_to'] : null,
                    'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
                ];
                return $save(
                    static fn () => InsuranceAgreementsRepository::create($data),
                    static fn (int $id) => InsuranceAgreementsRepository::update($id, $data),
                    $existing === null || (string)$existing['title'] !== $data['title'] || (string)$existing['number'] !== $data['number']
                        || (string)($existing['date_from'] ?? '') !== (string)($data['date_from'] ?? '')
                        || (string)($existing['date_to'] ?? '') !== (string)($data['date_to'] ?? '')
                        || (int)$existing['enabled'] !== $data['enabled']
                );

            case 'ins_kind':
                if ($title === '') {
                    return $res('skip', 0, 'no_title');
                }
                $agree = $ref('ins_agree', 'agreement_external_id');
                $data = [
                    'title' => mb_substr($title, 0, 255),
                    'kind_type' => mb_substr(trim((string)($row['kind_type'] ?? '')), 0, 64),
                    'id_agreement' => $agree,
                    'has_limits' => !empty($row['has_limits']) ? 1 : 0,
                    'has_letters' => !empty($row['has_letters']) ? 1 : 0,
                    'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
                ];
                return $save(
                    static fn () => InsuranceKindsRepository::create($data),
                    static fn (int $id) => InsuranceKindsRepository::update($id, $data),
                    $existing === null || (string)$existing['title'] !== $data['title'] || (string)$existing['kind_type'] !== $data['kind_type']
                        || (int)$existing['id_agreement'] !== $data['id_agreement'] || (int)$existing['enabled'] !== $data['enabled']
                        || (int)$existing['has_limits'] !== $data['has_limits'] || (int)$existing['has_letters'] !== $data['has_letters']
                );

            case 'ins_policy':
                $number = trim((string)($row['number'] ?? ''));
                $series = trim((string)($row['series'] ?? ''));
                if ($number === '' && $series === '') {
                    return $res('skip', 0, 'no_number');
                }
                if ($number === '') {
                    $number = $series;
                }
                $data = [
                    'id_kind' => $ref('ins_kind', 'kind_external_id'),
                    'id_client' => $client,
                    'series' => mb_substr($series, 0, 32),
                    'number' => mb_substr($number, 0, 64),
                    'date_from' => is_string($row['date_from'] ?? null) ? $row['date_from'] : null,
                    'date_to' => is_string($row['date_to'] ?? null) ? $row['date_to'] : null,
                    'invalid' => !empty($row['invalid']) ? 1 : 0,
                    'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
                ];
                return $save(
                    static fn () => InsurancePoliciesRepository::create($data),
                    static fn (int $id) => InsurancePoliciesRepository::update($id, $data),
                    $existing === null || (string)$existing['number'] !== $data['number'] || (string)$existing['series'] !== $data['series']
                        || (int)$existing['id_kind'] !== $data['id_kind'] || (int)$existing['id_client'] !== $data['id_client']
                        || (int)$existing['invalid'] !== $data['invalid'] || (int)$existing['enabled'] !== $data['enabled']
                        || (string)($existing['date_from'] ?? '') !== (string)($data['date_from'] ?? '')
                        || (string)($existing['date_to'] ?? '') !== (string)($data['date_to'] ?? '')
                );

            case 'ins_visit':
                $dt = (int)($row['dt'] ?? 0);
                if ($dt < 1 && empty($row['cancelled'])) {
                    return $res('skip', $mapped, 'bad_time');
                }
                $data = [
                    'dt' => $dt > 0 ? $dt : (int)($existing['dt'] ?? time()),
                    'id_client' => $client,
                    'id_branch' => $branch,
                    'summ' => round((float)($row['summ'] ?? 0), 2),
                    'pay_company' => round((float)($row['pay_company'] ?? 0), 2),
                    'counterparty_key' => mb_substr(trim((string)($row['counterparty_key'] ?? '')), 0, 36),
                    'not_by_policy' => !empty($row['not_by_policy']) ? 1 : 0,
                    'not_by_policy_sum' => round((float)($row['not_by_policy_sum'] ?? 0), 2),
                    'cancelled' => !empty($row['cancelled']) ? 1 : 0,
                ];
                return $save(
                    static fn () => InsuranceVisitsRepository::create($data),
                    static fn (int $id) => InsuranceVisitsRepository::update($id, $data),
                    $existing === null || (int)$existing['dt'] !== $data['dt'] || abs((float)$existing['summ'] - $data['summ']) > 0.005
                        || (int)$existing['cancelled'] !== $data['cancelled'] || (string)$existing['counterparty_key'] !== $data['counterparty_key']
                        || (int)$existing['id_client'] !== $data['id_client'] || (int)$existing['id_branch'] !== $data['id_branch']
                        || abs((float)$existing['pay_company'] - $data['pay_company']) > 0.005
                        || (int)$existing['not_by_policy'] !== $data['not_by_policy']
                        || abs((float)$existing['not_by_policy_sum'] - $data['not_by_policy_sum']) > 0.005
                );

            case 'call':
                $dt = (int)($row['dt'] ?? 0);
                if ($dt < 1) {
                    return $res('skip', $mapped, 'bad_time');
                }
                $result = match ((string)($row['result'] ?? '')) {
                    'booked' => CallsRepository::RESULT_BOOKED,
                    'lost' => CallsRepository::RESULT_LOST,
                    'no_answer' => CallsRepository::RESULT_NO_ANSWER,
                    default => CallsRepository::RESULT_NA,
                };
                $data = [
                    'admin_id' => $staff, 'client_id' => $client, 'result_id' => $result, 'dt_call' => $dt,
                    'phone' => $pseudo ? '' : (string)(ImportPhone::normalize((string)($row['phone'] ?? '')) ?? ''),
                    'direction' => (int)($row['direction'] ?? 1) === 2 ? CallsRepository::TYPE_OUT : CallsRepository::TYPE_IN,
                    'channel' => 'import', 'provider' => substr('import_' . $source, 0, 32), 'provider_call_id' => substr($ext, 0, 64),
                ];
                $src = $ref('promo_source', 'promo_source_external_id');
                $after = static function (int $id) use ($branch, $client, $src): int {
                    if ($branch > 0 && class_exists('BranchesSchema', false) && BranchesSchema::hasBranchColumn('base_calls')) {
                        Database::pdo()->prepare('UPDATE base_calls SET ID_BRANCH = ? WHERE ID = ?')->execute([$branch, $id]);
                    }
                    self::linkClientSource($client, $src);
                    return $id;
                };
                return $save(
                    static fn () => $after(CallsRepository::create($data)),
                    static function (int $id) use ($data, $after): void {
                        CallsRepository::update($id, $data);
                        $after($id);
                    },
                    $existing === null || (int)$existing['result_id'] !== $result || (int)$existing['client_id'] !== $client
                );
        }

        return $res('skip', 0, 'unknown entity');
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed>|null $existing
     * @return array{action:string,external_id:string,local_id:int,error?:string}
     */
    private static function certificate(array $row, ?array $existing, int $client, int $service, callable $save, callable $res): array
    {
        $sale = round(max(0.0, (float)($row['sale_amount'] ?? 0)), 2);
        $face = round(max(0.0, (float)($row['face_value'] ?? 0)), 2) ?: $sale;
        if ($face <= 0) {
            return $res('skip', 0, 'no_value');
        }
        $qty = max(0, (int)($row['qty'] ?? 0));
        $abon = (string)($row['kind'] ?? '') === 'abon' && $qty > 0 && $service > 0;
        $content = [];
        $usedQty = 0;
        if ($abon) {
            $p = self::product($service);
            $content[] = ['product_id' => $service, 'qty' => $qty, 'price' => round($face / $qty, 2), 'name' => (string)($p['name'] ?? ('#' . $service))];
            $usedQty = min($qty, max(0, (int)($row['used_qty'] ?? 0)));
            $used = $usedQty >= $qty ? $face : round($face * $usedQty / $qty, 2);
        } else {
            $used = min($face, round(max(0.0, (float)($row['used_amount'] ?? 0)), 2));
        }
        $created = (int)($row['dt_create'] ?? 0) ?: (int)($existing['dt_create'] ?? time());
        $expire = max(0, (int)($row['dt_expire'] ?? 0));
        $archived = !empty($row['archived']);
        $data = [
            'code' => $existing !== null ? (string)$existing['code'] : '',
            'id_operator' => 0, 'id_buyer' => $client, 'id_holder' => $client, 'id_event_create' => 0,
            'kind' => $abon ? CertificatesRepository::KIND_ABON : CertificatesRepository::KIND_MONEY,
            'sale_amount' => $sale, 'face_value' => $face, 'dt_create' => $created,
            'dt_activation_expire' => $expire, 'dt_use_expire' => $expire, 'expired' => 0,
            'partial_forbidden' => 0, 'bonus_forbidden' => 0, 'use_limit_pct' => 0,
            'type_ids' => [], 'product_ids' => $abon ? [$service] : [], 'content' => $content,
            'descr' => mb_substr(trim((string)($row['title'] ?? '')), 0, 255),
        ];
        $usage = static function (int $id) use ($face, $used, $client, $created, $abon, $usedQty, $service, $archived): int {
            $balance = CertificateLedgerRepository::balance($id);
            if (!CertificateLedgerRepository::hasIssue($id)) {
                CertificateLedgerRepository::insert([
                    'id_cert' => $id, 'id_client' => $client, 'direction' => CertificateLedgerRepository::DIR_CREDIT,
                    'amount' => $face, 'reason' => CertificateLedgerRepository::REASON_ISSUE, 'dt_create' => $created,
                ]);
                $balance += $face;
            }
            $delta = round(($face - $used) - $balance, 2);
            if (abs($delta) >= 0.01) {
                CertificateLedgerRepository::insert([
                    'id_cert' => $id, 'id_client' => $client,
                    'direction' => $delta < 0 ? CertificateLedgerRepository::DIR_DEBIT : CertificateLedgerRepository::DIR_CREDIT,
                    'amount' => abs($delta),
                    'reason' => $delta < 0 ? CertificateLedgerRepository::REASON_SPEND : CertificateLedgerRepository::REASON_ADJUST,
                ]);
            }
            $contentUsed = $abon && $usedQty > 0 ? [['ts' => time(), 'admin_id' => 0, 'goods' => [$service => $usedQty]]] : [];
            CertificatesRepository::updateUsage($id, $used, 0, $contentUsed);
            if ($archived) {
                CertificateProcessor::expireOne($id, 0);
            }
            return $id;
        };
        if ($existing !== null && !empty($existing['expired'])) {
            return $res('skip', (int)$existing['id']);
        }
        $changed = $existing === null || abs((float)$existing['used_amount'] - $used) >= 0.01
            || abs((float)$existing['face_value'] - $face) >= 0.01 || (int)$existing['id_holder'] !== $client || $archived;
        return $save(
            static function () use ($data, $usage): int {
                $data['code'] = CertificatesRepository::ensureUniqueCode();
                return $usage(CertificatesRepository::create($data));
            },
            static function (int $id) use ($data, $usage): void {
                CertificatesRepository::update($id, $data);
                $usage($id);
            },
            $changed
        );
    }

    public static function rollback(string $entity, int $id): void
    {
        if (!self::available($entity) || $id < 1) {
            return;
        }
        match ($entity) {
            'branch' => BranchesRepository::deleteByIds([$id]),
            'unit' => UnitsRepository::deleteByIds([$id]),
            'procedure_type' => ProcedureTypesRepository::deleteByIds([$id]),
            'category' => CategoriesRepository::deleteByIds([$id]),
            'cabinet' => CabinetsRepository::deleteByIds([$id]),
            'stock' => StocksRepository::deleteByIds([$id]),
            'promo_source' => PromoSourcesRepository::delete($id),
            'norm' => NormsRepository::deleteByIds([$id]),
            'shift' => WorkweeksRepository::delete($id),
            'appointment' => OrdersRepository::deleteByIds([$id]),
            'certificate' => CertificatesRepository::deleteByIds([$id]),
            'accrual' => PaymentsRepository::forceDelete($id),
            'call' => Database::pdo()->prepare('DELETE FROM base_calls WHERE ID = ?')->execute([$id]),
            'ins_kind' => InsuranceKindsRepository::deleteByIds([$id]),
            'ins_agree' => InsuranceAgreementsRepository::deleteByIds([$id]),
            'ins_policy' => InsurancePoliciesRepository::deleteByIds([$id]),
            'ins_visit' => InsuranceVisitsRepository::deleteByIds([$id]),
            default => null,
        };
    }

    /** The configured shift lane closest to [start, end]. */
    public static function shiftLane(int $start, int $end): int
    {
        $min = static fn (int $ts): int => (int)date('G', $ts) * 60 + (int)date('i', $ts);
        $hm = static function (string $v): int {
            [$h, $m] = array_map('intval', explode(':', $v . ':0'));
            return $h * 60 + $m;
        };
        $s = $min($start);
        $e = date('Y-m-d', $end) > date('Y-m-d', $start) ? 1440 : $min($end);
        $best = 0;
        $bestDist = PHP_INT_MAX;
        foreach (WorkweeksRepository::shiftWindows() as $lane => $w) {
            $dist = abs($hm((string)$w['start']) - $s) + abs($hm((string)$w['end']) - $e);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = (int)$lane;
            }
        }
        return $best > 0 ? $best : 1;
    }

    /** @return array<string,mixed>|null */
    private static function product(int $id): ?array
    {
        if (!array_key_exists($id, self::$products)) {
            self::$products[$id] = class_exists('ProductsRepository', false) ? ProductsRepository::find($id) : null;
        }
        return self::$products[$id];
    }

    public static function resetCache(): void
    {
        self::$products = [];
    }
}
