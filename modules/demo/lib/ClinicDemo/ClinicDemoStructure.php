<?php
declare(strict_types=1);

require_once __DIR__ . '/ClinicDemoPlan.php';
require_once __DIR__ . '/ClinicDemoManifest.php';
require_once __DIR__ . '/ClinicDemoRng.php';

/**
 * Structure stage: roles, staff, cabinets, catalog, rates, shift windows, roster.
 * Every step is idempotent: an existing row with the same natural key is reused.
 */
final class ClinicDemoStructure
{
    private ClinicDemoManifest $m;
    private ClinicDemoRng $rng;

    public function __construct(ClinicDemoManifest $manifest)
    {
        $this->m = $manifest;
        $this->rng = new ClinicDemoRng('structure', (int)$manifest->get('seed', ClinicDemoPlan::SEED));
    }

    /** @return array<string,mixed> */
    public function run(): array
    {
        $this->ensureDocsOrg();
        $this->ensureShiftWindows();
        $typeIds = $this->ensureProcedureTypes();
        $catIds = $this->ensureCategories();
        $unitId = $this->ensureUnit();
        $productIds = $this->ensureProducts($typeIds, $catIds, $unitId);
        $materials = $this->ensureMaterials($catIds);
        $norms = $this->ensureNorms($productIds, $materials);
        $cabinetIds = $this->ensureCabinets();
        $statusIds = $this->ensureRoles();
        $staffIds = $this->ensureStaff($statusIds);
        $rates = $this->ensureRates($typeIds, $staffIds);
        $receipts = $this->ensureMaterialReceipts($materials, $staffIds);
        $shifts = $this->assignShifts($staffIds);

        return [
            'types' => $typeIds,
            'categories' => $catIds,
            'products' => $productIds,
            'materials' => $materials,
            'norms' => $norms,
            'cabinets' => $cabinetIds,
            'statuses' => $statusIds,
            'staff' => $staffIds,
            'rates' => $rates,
            'receipts' => $receipts,
            'shifts' => $shifts,
            'docs_org' => ClinicDemoPlan::org(),
        ];
    }

    /** Fill docs {org.*} requisites used by form 025/u and other print templates. */
    private function ensureDocsOrg(): void
    {
        if (!ModuleManager::isEnabled('docs')) {
            return;
        }
        require_once base_path('modules/docs/lib/DocsConfig.php');
        $org = ClinicDemoPlan::docsOrg();
        if ($org === []) {
            return;
        }
        DocsConfig::setOrg($org);
    }

    private function ensureShiftWindows(): void
    {
        require_once base_path('modules/workweeks/lib/WorkweeksRepository.php');
        $from = sprintf('%02d:00', ClinicDemoPlan::SHIFT_FROM_HOUR);
        $to = sprintf('%02d:00', ClinicDemoPlan::SHIFT_TO_HOUR);
        $current = WorkweeksRepository::shiftWindows();
        $lane1 = $current[1] ?? null;
        if (is_array($lane1)
            && (string)($lane1['start'] ?? '') === $from
            && (string)($lane1['end'] ?? '') === $to
        ) {
            return;
        }
        WorkweeksRepository::setShiftWindows([
            1 => ['start' => $from, 'end' => $to, 'label' => 'Смена'],
        ]);
        $this->m->log('shift_windows', ['lane' => 1, 'start' => $from, 'end' => $to]);
    }

    /** @return array<string,int> type key => id */
    private function ensureProcedureTypes(): array
    {
        require_once base_path('modules/procedures/lib/ProcedureTypesRepository.php');
        $out = [];
        $num = 10;
        foreach (ClinicDemoPlan::procedureTypes() as $key => $name) {
            $id = $this->findId('base_procedure_types', 'TYPE', $name);
            if ($id < 1) {
                $id = ProcedureTypesRepository::create([
                    'type' => $name,
                    'subtype' => 0,
                    'descr' => ClinicDemoPlan::copyStr('catalog_descr', ['org' => ClinicDemoPlan::org()]),
                    'bonus_procent' => 30,
                    'multiwork' => 0,
                    'is_medical' => in_array($key, ['consult_th', 'consult_cd', 'consult_nr', 'cosmo', 'dentistry'], true) ? 1 : 0,
                    'parallels' => 0,
                    'bonus_procent_out' => 0,
                    'site_amo_show' => 0,
                    'cons_req_amo' => 0,
                ]);
            }
            if ($id < 1) {
                throw new RuntimeException('procedure type create failed for ' . $key . ' / ' . $name);
            }
            $this->m->add('procedure_types', $id);
            $out[$key] = $id;
            $num += 10;
        }
        $this->m->set('index.types', $out);
        return $out;
    }

    /** @return array<string,int> category name => id */
    private function ensureCategories(): array
    {
        require_once base_path('modules/catalog/lib/CategoriesRepository.php');
        $out = [];
        $num = 10;
        foreach (array_keys($this->serviceCategories()) as $name) {
            $id = $this->findId('base_categories', 'name', $name);
            if ($id < 1) {
                $id = CategoriesRepository::create([
                    'name' => $name,
                    'name_short' => mb_substr($name, 0, 20),
                    'parent_id' => 0,
                    'num' => $num,
                    'hidden' => 0,
                    'no_cart' => 0,
                    'executors' => '',
                    'review' => '',
                ]);
            }
            $this->m->add('categories', $id);
            $out[$name] = $id;
            $num += 10;
        }
        $this->m->set('index.categories', $out);
        return $out;
    }

    /** @return array<string,true> category name (from the locale pack services + materials) */
    private function serviceCategories(): array
    {
        $out = [];
        foreach (ClinicDemoPlan::services() as $svc) {
            $name = (string)($svc['category'] ?? '');
            if ($name !== '') {
                $out[$name] = true;
            }
        }
        foreach (ClinicDemoPlan::materials() as $mat) {
            $name = (string)($mat['category'] ?? '');
            if ($name !== '') {
                $out[$name] = true;
            }
        }
        return $out;
    }

    private function ensureUnit(): int
    {
        require_once base_path('modules/units/lib/UnitsRepository.php');
        $id = $this->findId('base_units', 'NAME', 'услуга');
        if ($id < 1) {
            $id = UnitsRepository::create(['name' => 'услуга', 'weight_req' => 0]);
        }
        $this->m->add('units', $id);
        $this->m->set('index.unit', $id);
        return $id;
    }

    /** Ensure a named unit of measure; reuses by NAME. */
    private function ensureNamedUnit(string $name): int
    {
        require_once base_path('modules/units/lib/UnitsRepository.php');
        $id = $this->findId('base_units', 'NAME', $name);
        if ($id < 1) {
            $id = UnitsRepository::create(['name' => $name, 'weight_req' => 0]);
        }
        $this->m->add('units', $id);
        return $id;
    }

    /**
     * Material (is_material=1) catalog rows for dentistry / lab consumables.
     *
     * @param array<string,int> $catIds
     * @return array<string,int> material code => product id
     */
    private function ensureMaterials(array $catIds): array
    {
        $materials = ClinicDemoPlan::materials();
        if ($materials === []) {
            return [];
        }
        if (!class_exists('ProductsRepository', false)) {
            require_once base_path('modules/catalog/lib/ProductsRepository.php');
        }
        $out = [];
        $num = 500;
        foreach ($materials as $mat) {
            $code = (string)($mat['code'] ?? '');
            $name = (string)($mat['name'] ?? '');
            if ($code === '' || $name === '') {
                continue;
            }
            $id = $this->findId('base_products', 'name', $name);
            if ($id < 1) {
                $catId = (int)($catIds[(string)($mat['category'] ?? '')] ?? 0);
                if ($catId < 1) {
                    continue;
                }
                $unitId = $this->ensureNamedUnit((string)($mat['unit'] ?? 'шт'));
                $price = (float)($mat['price'] ?? 0);
                $id = ProductsRepository::create([
                    'category' => $catId,
                    'name' => $name,
                    'name_price' => $name,
                    'description' => (string)($mat['category'] ?? ''),
                    'enabled' => 1,
                    'num' => $num,
                    'price' => $price,
                    'price2' => $price,
                    'price3' => $price,
                    'price4' => $price,
                    'price5' => $price,
                    'is_material' => 1,
                    'type_id' => 0,
                    'time_sec' => 0,
                    'time_net' => 0,
                    'descr_proc' => '',
                    'unit_id' => $unitId,
                    'unit_use_id' => 0,
                    'supplier_id' => 0,
                    'stock_min' => (int)($mat['stock_min'] ?? 0),
                    'stock_max' => (int)($mat['stock_max'] ?? 0),
                    'hide_on_site' => 1,
                    'hide_in_history' => 0,
                    'dop_cat' => '',
                ]);
            }
            $this->m->add('products', $id);
            $out[$code] = $id;
            $num += 10;
        }
        $this->m->set('index.materials', $out);
        return $out;
    }

    /**
     * Default consumption norms linking service products to materials.
     *
     * @param array<string,int> $productIds
     * @param array<string,int> $materialIds
     * @return int norms created
     */
    private function ensureNorms(array $productIds, array $materialIds): int
    {
        if ($materialIds === [] || !ModuleManager::isEnabled('norms')) {
            return 0;
        }
        if (!class_exists('NormsRepository', false)) {
            require_once base_path('modules/norms/lib/NormsRepository.php');
        }
        if (!Database::tableExists('base_good_defaults')) {
            return 0;
        }
        $created = 0;
        foreach (ClinicDemoPlan::materialNorms() as $svcCode => $rows) {
            $procId = (int)($productIds[$svcCode] ?? 0);
            if ($procId < 1) {
                continue;
            }
            foreach ($rows as $row) {
                $matCode = (string)($row[0] ?? '');
                $qty = (float)($row[1] ?? 0);
                $goodId = (int)($materialIds[$matCode] ?? 0);
                if ($goodId < 1 || $qty <= 0) {
                    continue;
                }
                $exists = Database::pdo()->prepare(
                    'SELECT ID FROM base_good_defaults WHERE ID_PROC = ? AND ID_GOOD = ? LIMIT 1'
                );
                $exists->execute([$procId, $goodId]);
                $id = (int)$exists->fetchColumn();
                if ($id < 1) {
                    $id = NormsRepository::create([
                        'id_proc' => $procId,
                        'id_good' => $goodId,
                        'qtyu' => (int)round($qty),
                        'qtyu2' => $qty,
                    ]);
                    $created++;
                }
                if ($id > 0) {
                    $this->m->add('norms', $id);
                }
            }
        }
        return $created;
    }

    /**
     * @param array<string,int> $typeIds
     * @param array<string,int> $catIds
     * @return array<string,int> service code => product id
     */
    private function ensureProducts(array $typeIds, array $catIds, int $unitId): array
    {
        require_once base_path('modules/catalog/lib/ProductsRepository.php');
        $out = [];
        $num = 10;
        foreach (ClinicDemoPlan::services() as $svc) {
            $code = (string)$svc['code'];
            $name = (string)$svc['name'];
            $id = $this->findId('base_products', 'name', $name);
            if ($id < 1) {
                $typeKey = (string)$svc['type'];
                $catName = (string)$svc['category'];
                $typeId = (int)($typeIds[$typeKey] ?? 0);
                $catId = (int)($catIds[$catName] ?? 0);
                if ($typeId < 1 && $typeKey !== '') {
                    // Recover if procedureTypes()/ensureProcedureTypes drifted from services().
                    $typeName = (string)(ClinicDemoPlan::procedureTypes()[$typeKey] ?? '');
                    if ($typeName !== '') {
                        $typeId = $this->findId('base_procedure_types', 'TYPE', $typeName);
                    }
                }
                if ($catId < 1 && $catName !== '') {
                    $catId = $this->findId('base_categories', 'name', $catName);
                    if ($catId < 1) {
                        if (!class_exists('CategoriesRepository', false)) {
                            require_once base_path('modules/catalog/lib/CategoriesRepository.php');
                        }
                        $catId = CategoriesRepository::create([
                            'name' => $catName,
                            'name_short' => mb_substr($catName, 0, 20),
                            'parent_id' => 0,
                            'num' => 900 + $num,
                            'hidden' => 0,
                            'no_cart' => 0,
                            'executors' => '',
                            'review' => '',
                        ]);
                        if ($catId > 0) {
                            $this->m->add('categories', $catId);
                            $catIds[$catName] = $catId;
                        }
                    }
                }
                if ($typeId < 1 || $catId < 1) {
                    throw new RuntimeException(
                        "catalog wiring failed for {$code}: type={$typeKey}/{$typeId}, category={$catName}/{$catId}; "
                        . 'types=[' . implode(',', array_keys($typeIds)) . '] '
                        . 'cats=[' . implode(',', array_keys($catIds)) . ']'
                    );
                }
                $price = (float)$svc['price'];
                $id = ProductsRepository::create([
                    'category' => $catId,
                    'name' => $name,
                    'name_price' => $name,
                    'description' => (string)$svc['category'],
                    'enabled' => 1,
                    'num' => $num,
                    'price' => $price,
                    'price2' => $price,
                    'price3' => $price,
                    'price4' => $price,
                    'price5' => $price,
                    'is_material' => 0,
                    'type_id' => $typeId,
                    'time_sec' => (int)$svc['minutes'] * 60,
                    'time_net' => (int)$svc['minutes'] * 60,
                    'descr_proc' => '',
                    'unit_id' => $unitId,
                    'unit_use_id' => 0,
                    'supplier_id' => 0,
                    'stock_min' => 0,
                    'stock_max' => 0,
                    'hide_on_site' => 0,
                    'hide_in_history' => 0,
                    'dop_cat' => '',
                ]);
            }
            $this->m->add('products', $id);
            $out[$code] = $id;
            $num += 10;
        }
        $this->m->set('index.products', $out);
        return $out;
    }

    /** @return array<string,int> cabinet name => id */
    private function ensureCabinets(): array
    {
        require_once base_path('modules/cabinets/lib/CabinetsRepository.php');
        $out = [];
        foreach (ClinicDemoPlan::cabinets() as $c) {
            $id = $this->findId('base_cabinets', 'NAME', (string)$c['name']);
            if ($id < 1) {
                $id = CabinetsRepository::create([
                    'name' => (string)$c['name'],
                    'descr' => (string)$c['descr'],
                    'limit_min' => (int)$c['limit_min'],
                    'limit_max' => (int)$c['limit_max'],
                ]);
            }
            $this->m->add('cabinets', $id);
            $out[(string)$c['name']] = $id;
        }
        $this->m->set('index.cabinets', $out);
        return $out;
    }

    /** @return array<string,int> role key => status id */
    private function ensureRoles(): array
    {
        require_once base_path('modules/core/lib/StatusesRepository.php');
        $out = [];
        foreach (ClinicDemoPlan::roles() as $key => $def) {
            $name = (string)$def['name'];
            $id = $this->findId('base_admin_statuses', 'NAME', $name);
            $data = ['NAME' => $name, 'ENABLED' => 1];
            foreach ((array)$def['flags'] as $col => $val) {
                if (Database::columnExists('base_admin_statuses', $col)) {
                    $data[$col] = (int)$val;
                }
            }
            // Keep role screen-permission pack in sync (apply_role_pack / new hires).
            if (Database::columnExists('base_admin_statuses', 'PERMISSIONS')) {
                $data['PERMISSIONS'] = StatusesRepository::encodePermissions($this->permissionsFor($key));
            }
            if ($id < 1) {
                $id = StatusesRepository::create($data);
            }
            StatusesRepository::update($id, $data);
            $this->m->add('statuses', $id);
            $out[$key] = $id;
        }
        $this->m->set('index.statuses', $out);
        return $out;
    }

    /**
     * @param array<string,int> $statusIds
     * @return array<string,int> staff key => user id
     */
    private function ensureStaff(array $statusIds): array
    {
        require_once base_path('modules/core/lib/UsersRepository.php');
        require_once base_path('modules/core/lib/StatusesRepository.php');
        $out = [];
        $colors = ['#2563eb', '#7c3aed', '#0891b2', '#059669', '#d97706', '#dc2626', '#be185d'];
        $i = 0;
        foreach (ClinicDemoPlan::staff() as $person) {
            $key = (string)$person['key'];
            $login = (string)$person['login'];
            $role = (string)$person['role'];
            $blob = StatusesRepository::encodePermissions($this->permissionsFor($role));
            $existing = UsersRepository::findByLogin($login);
            $data = [
                'login' => $login,
                'name' => (string)$person['name'],
                'tel' => (string)$person['tel'],
                'enabled' => '1',
                'ID_STATUS' => (int)($statusIds[$role] ?? 0),
                'status_blob' => $blob,
                'color' => $colors[$i % count($colors)],
                'color_text' => '#ffffff',
                'password_plain' => ClinicDemoPlan::PASSWORD,
                'locale' => 'ru',
            ];
            $statusId = (int)($data['ID_STATUS'] ?? 0);
            if ($statusId < 1) {
                throw new RuntimeException('ClinicDemo: missing role status for staff key ' . $key . ' (role=' . $role . ')');
            }
            if ($existing === null) {
                $id = UsersRepository::create($data);
            } else {
                $id = (int)$existing['id'];
                UsersRepository::update($id, $data);
            }
            // Guard: some hosts left cosmo without ID_STATUS after partial re-seed.
            $fresh = UsersRepository::find($id);
            if ($fresh !== null && (int)($fresh['ID_STATUS'] ?? 0) !== $statusId) {
                UsersRepository::update($id, ['ID_STATUS' => $statusId]);
            }
            $this->m->add('users', $id);
            $out[$key] = $id;
            $i++;
        }
        $this->m->set('index.staff', $out);
        return $out;
    }

    /** @return array<string,bool> */
    private function permissionsFor(string $role): array
    {
        // Desk: book + print + own settlements. Cabin audio / BI / ledger — not for reception.
        // Clinical: fill procedures/medcards (no print). Raw /audio — director (SUPERADMIN) only.
        $doctor = [
            'core.home' => 1, 'core.news' => 1, 'calendar.view' => 1, 'calendar.edit' => 1,
            'clients.view' => 1, 'clients.edit' => 1,
            'procedures.view' => 1, 'procedures.edit' => 1,
            'workweeks.view' => 1, 'catalog.view' => 1,
            'docs.view' => 1, 'docs.edit' => 1, 'docs.medical' => 1,
            'audio_reports.view' => 1, 'staff_reports.view' => 1,
            'orders.view' => 1, 'crm.view' => 1,
            'medcard_audio.view' => 1,
        ];
        $admin = [
            'core.home' => 1, 'core.news' => 1,
            'calendar.view' => 1, 'calendar.edit' => 1, 'calendar.delete' => 1,
            'clients.view' => 1, 'clients.edit' => 1, 'clients.statuses' => 1, 'clients.tags' => 1,
            'workweeks.view' => 1, 'catalog.view' => 1, 'cabinets.view' => 1,
            'orders.view' => 1, 'orders.edit' => 1,
            'payments.view' => 1, 'payments.edit' => 1,
            // Own registration % (content_terminal) + month accruals on /payments.
            'procents.view' => 1,
            'docs.print' => 1,
            'booking.view' => 1, 'booking.edit' => 1,
            // Analytics calendars/ratings — not raw cabin /audio.
            'audio_reports.view' => 1, 'staff_reports.view' => 1,
        ];
        // Soft product modules: grant only when present on disk.
        if (ModuleManager::get('acquisition') !== null) {
            $admin['acquisition.view'] = 1;
            $admin['acquisition.edit'] = 1;
        }
        if (ModuleManager::get('certificates') !== null) {
            $admin['certificates.view'] = 1;
            $admin['certificates.apply'] = 1;
        }
        $manager = $admin + [
            'core.users' => 1, 'core.statuses' => 1, 'core.settings' => 1,
            'procedures.view' => 1,
            'docs.view' => 1, 'docs.print' => 1,
            'ledger.view' => 1, 'finance.view' => 1,
            'rates.view' => 1, 'rates.edit' => 1, 'procents.view' => 1,
            'stocks.view' => 1, 'stocks.edit' => 1, 'stickers.view' => 1,
            'suppliers.view' => 1, 'units.view' => 1, 'norms.view' => 1,
            'audio_dicts.view' => 1, 'audio_dicts.edit' => 1,
            'audio_pipeline.view' => 1, 'audio_reports.view' => 1,
            'staff_reports.view' => 1, 'crm.view' => 1, 'crm.edit' => 1, 'bitrix.view' => 1,
            'bi.manage' => 1, 'bots.view' => 1,
        ];
        if (ModuleManager::get('budget') !== null) {
            $manager['budget.view'] = 1;
            $manager['budget.edit'] = 1;
        }
        if (ModuleManager::get('abcd') !== null) {
            $manager['abcd.view'] = 1;
            $manager['abcd.manage'] = 1;
        }
        switch ($role) {
            case 'director':
                return $manager + [
                    'core.modules' => 1, 'core.db' => 1, 'ledger.edit' => 1, 'ledger.types' => 1,
                    'procedures.edit' => 1, 'docs.edit' => 1, 'docs.medical' => 1,
                    'audio.view' => 1, 'audio.edit' => 1,
                    'medcard_audio.view' => 1, 'medcard_audio.edit' => 1,
                ];
            case 'manager':
                return $manager;
            case 'admin':
                return $admin;
            case 'doctor':
                return $doctor;
            case 'nurse':
                return [
                    'core.home' => 1, 'core.news' => 1, 'calendar.view' => 1, 'calendar.edit' => 1,
                    'clients.view' => 1, 'procedures.view' => 1, 'procedures.edit' => 1,
                    'workweeks.view' => 1, 'docs.view' => 1, 'docs.edit' => 1,
                ];
        }
        return ['core.home' => 1];
    }

    /**
     * Ensure a rates profile at exact DT for an operator (idempotent by operator+DT).
     *
     * @param array<int,float> $content
     * @param array<string,mixed> $extra
     */
    private function ensureRateRow(
        int $operatorId,
        int $dt,
        string $descr,
        array $content,
        array $extra = []
    ): int {
        require_once base_path('modules/rates/lib/RatesRepository.php');
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_procent_history WHERE ID_OPERATOR = ? AND DT = ? ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([$operatorId, $dt]);
        $existing = (int)$st->fetchColumn();
        if ($existing > 0) {
            return $existing;
        }
        $id = RatesRepository::create([
            'operator_id' => $operatorId,
            'dt' => $dt,
            'descr' => $descr,
            'content' => $content,
            'content_sales' => $extra['content_sales'] ?? $content,
            'content_income' => $extra['content_income'] ?? [],
            'content_terminal' => $extra['content_terminal'] ?? $content,
            'ban_booking' => $extra['ban_booking'] ?? [],
            'ban_online' => $extra['ban_online'] ?? [],
            'ban_procs' => $extra['ban_procs'] ?? [],
            'loss' => 0.0,
            'loss_fix' => 0.0,
            'offers' => 0,
            'audio_hour_rate' => 0.0,
            'script_score_rate' => 0.0,
        ]);
        if ($id > 0) {
            $this->m->add('rates', $id);
        }
        return $id;
    }

    /**
     * @param array<string,int> $typeIds
     * @param array<string,int> $staffIds
     * @return array<string,int> staff key => latest rate id
     */
    private function ensureRates(array $typeIds, array $staffIds): array
    {
        $out = [];
        // Cover the whole clinical year: base from Jan 1 (or history start), raise from boost month.
        $baseFrom = ClinicDemoPlan::preHistoryFrom();
        $baseDt = (int)strtotime($baseFrom . ' 00:00:00');
        $boostDt = (int)strtotime(ClinicDemoPlan::boostMonthStart() . ' 00:00:00');
        $baseDescr = ClinicDemoPlan::copyStr('rates_descr', [
            'org' => ClinicDemoPlan::org(),
            'from' => $baseFrom,
        ]);
        $boostDescr = ClinicDemoPlan::copyStr('rates_boost_descr', [
            'org' => ClinicDemoPlan::org(),
            'from' => ClinicDemoPlan::boostMonthStart(),
        ]);
        $versions = [
            [$baseDt, $baseDescr, ClinicDemoPlan::rates()],
            [$boostDt, $boostDescr, ClinicDemoPlan::ratesBoost()],
        ];
        foreach ($versions as [$dt, $descr, $maps]) {
            foreach ($maps as $key => $map) {
                $operatorId = (int)($staffIds[$key] ?? 0);
                if ($operatorId < 1) {
                    continue;
                }
                $content = [];
                foreach ($map as $typeKey => $pct) {
                    $tid = (int)($typeIds[$typeKey] ?? 0);
                    if ($tid > 0) {
                        $content[$tid] = (float)$pct;
                    }
                }
                if ($content === []) {
                    continue;
                }
                $out[$key] = $this->ensureRateRow($operatorId, $dt, $descr, $content);
            }
        }

        // Reception: registration % only (content_terminal). Not bookable as operators.
        foreach (ClinicDemoPlan::adminTerminalRates() as $key => $pct) {
            $operatorId = (int)($staffIds[$key] ?? 0);
            if ($operatorId < 1) {
                continue;
            }
            $terminal = [];
            $ban = [];
            foreach (array_keys(ClinicDemoPlan::procedureTypes()) as $typeKey) {
                $tid = (int)($typeIds[$typeKey] ?? 0);
                if ($tid < 1) {
                    continue;
                }
                $terminal[$tid] = (float)$pct;
                $ban[$tid] = 1;
            }
            if ($terminal === []) {
                continue;
            }
            $out[$key] = $this->ensureRateRow($operatorId, $baseDt, $baseDescr, [], [
                'content_sales' => [],
                'content_income' => [],
                'content_terminal' => $terminal,
                'ban_booking' => $ban,
                'ban_online' => $ban,
            ]);
        }

        $this->m->set('index.rates', $out);
        return $out;
    }

    /**
     * Warehouse + supplier + dated receipt stickers so ABCD can resolve material unit cost.
     * Two dated batches: history start (base price) and boost month (+15%) for month-aware cost.
     *
     * @param array<string,int> $materialIds
     * @param array<string,int> $staffIds
     * @return array{stock_id:int,supplier_id:int,stickers:int}
     */
    private function ensureMaterialReceipts(array $materialIds, array $staffIds): array
    {
        $out = ['stock_id' => 0, 'supplier_id' => 0, 'stickers' => 0];
        if ($materialIds === [] || !ModuleManager::isEnabled('stickers') || !Database::tableExists('base_good_sticker_ins')) {
            return $out;
        }
        if (!ModuleManager::isEnabled('stocks') || !Database::tableExists('base_stocks')) {
            return $out;
        }
        require_once base_path('modules/stocks/lib/StocksRepository.php');
        if (ModuleManager::isEnabled('suppliers') && class_exists('SuppliersRepository', false) === false) {
            require_once base_path('modules/suppliers/lib/SuppliersRepository.php');
        }

        // base_stocks.NAME is varchar(20); org + " · main" does not fit.
        $stockName = ClinicDemoPlan::locale() === 'en' ? 'Clinic stock' : 'Склад клиники';
        $stockId = $this->findId('base_stocks', 'NAME', $stockName);
        if ($stockId < 1) {
            $stockId = StocksRepository::create([
                'name' => $stockName,
                'descr' => 'Clinic demo warehouse',
                'operative' => 1,
                'id_cabinet' => 0,
                'id_branch' => 0,
            ]);
        }
        $out['stock_id'] = $stockId;
        $this->m->kv('index.stock', $stockId);

        $supplierId = 0;
        if (Database::tableExists('base_suppliers')) {
            $supName = 'МедСнаб';
            if (ClinicDemoPlan::locale() === 'en') {
                $supName = 'MedSupply';
            }
            $supplierId = $this->findId('base_suppliers', 'NAME', $supName);
            if ($supplierId < 1 && class_exists('SuppliersRepository', false)) {
                $supplierId = SuppliersRepository::create([
                    'name' => $supName,
                    'descr' => 'Clinic demo consumables',
                    'enabled' => 1,
                    'dogovor' => '',
                    'ur_name' => $supName,
                    'inn' => '',
                    'kpp' => '',
                    'rs' => '',
                    'ks' => '',
                    'bik' => '',
                    'bank' => '',
                    'summ_free_deliv' => 0,
                    'contact_data' => '',
                    'is_goods_sup' => 1,
                ]);
            }
        }
        $out['supplier_id'] = $supplierId;
        $this->m->kv('index.supplier', $supplierId);

        $userId = (int)($staffIds['director'] ?? $staffIds['manager'] ?? 0);
        if ($userId < 1) {
            $userId = (int)(Database::pdo()->query('SELECT id FROM base_users ORDER BY id ASC LIMIT 1')->fetchColumn() ?: 0);
        }

        $prices = [];
        foreach (ClinicDemoPlan::materials() as $mat) {
            $code = (string)($mat['code'] ?? '');
            if ($code !== '' && isset($materialIds[$code])) {
                $prices[$materialIds[$code]] = (float)($mat['price'] ?? 0);
            }
        }

        $batches = [
            [(int)strtotime(ClinicDemoPlan::historyFrom() . ' 10:00:00'), 1.0, 'demo receipt base'],
            [(int)strtotime(ClinicDemoPlan::boostMonthStart() . ' 10:00:00'), 1.15, 'demo receipt boost'],
        ];
        $pdo = Database::pdo();
        $ins = $pdo->prepare(
            'INSERT INTO base_good_sticker_ins
             (ID_USER_CREATE, ID_ACT, ID_GOOD, ID_STOCK, ID_SUPPLIER, DT_CREATE, DT_EXPIRE,
              DT_REVISION, DT_MOVEMENT, DT_PRINT, DT_REPRINT, PIN, HASH, LOG, PRICE, QTY,
              QTYU_IN, QTYU_OUT, QTY_QTYU_RATE, DESCR_STOCK, DESCR, IS_STRANGE, WEIGHT_START, TOKEN)
             VALUES (?, 0, ?, ?, ?, ?, 0, 0, 0, ?, 0, ?, ?, ?, ?, 1, 1, 0, 1, ?, ?, \'\', 0, \'\')'
        );
        foreach ($batches as [$dt, $mult, $descr]) {
            foreach ($materialIds as $code => $goodId) {
                $base = (float)($prices[$goodId] ?? 0);
                if ($goodId < 1 || $base <= 0) {
                    continue;
                }
                $chk = $pdo->prepare(
                    'SELECT COUNT(*) FROM base_good_sticker_ins
                      WHERE ID_GOOD = ? AND ID_STOCK = ? AND DESCR = ? AND DT_CREATE = ?'
                );
                $chk->execute([$goodId, $stockId, $descr, $dt]);
                if ((int)$chk->fetchColumn() > 0) {
                    continue;
                }
                $price = round($base * $mult, 2);
                // A few twin units so AVG unit cost is stable.
                for ($i = 0; $i < 5; $i++) {
                    $pin = (string)random_int(1000, 9999);
                    $hash = md5($pin . '|' . $dt . '|' . $goodId . '|' . $i);
                    $ins->execute([
                        $userId,
                        $goodId,
                        $stockId,
                        $supplierId,
                        $dt,
                        $dt,
                        $pin,
                        $hash,
                        '',
                        $price,
                        $descr . ' · ' . $code,
                        $descr,
                    ]);
                    $sid = (int)$pdo->lastInsertId();
                    if ($sid > 0) {
                        $this->m->add('sticker_ins', $sid);
                        $out['stickers']++;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Assign a shift row for every roster day from history start to bookings end.
     *
     * @param array<string,int> $staffIds
     * @return array{rows:int,days:int}
     */
    private function assignShifts(array $staffIds): array
    {
        require_once base_path('modules/workweeks/lib/WorkweeksRepository.php');
        $from = (int)strtotime(ClinicDemoPlan::historyFrom() . ' 00:00:00');
        $to = (int)strtotime(ClinicDemoPlan::bookingTo() . ' 00:00:00');
        $rows = 0;
        $days = 0;
        for ($day = $from; $day <= $to; $day = (int)strtotime('+1 day', $day)) {
            $dow = (int)date('N', $day);
            if (!in_array($dow, ClinicDemoPlan::OPEN_WEEKDAYS, true)) {
                continue;
            }
            $days++;
            foreach (ClinicDemoPlan::roster() as $key => $dows) {
                if (!in_array($dow, $dows, true)) {
                    continue;
                }
                $operatorId = (int)($staffIds[$key] ?? 0);
                if ($operatorId < 1) {
                    continue;
                }
                if (WorkweeksRepository::findByDayOperator($day, $operatorId) !== null) {
                    continue;
                }
                $id = WorkweeksRepository::assign($day, $operatorId, 1, 1, 0);
                $this->m->add('workweeks', $id);
                $rows++;
            }
        }
        return ['rows' => $rows, 'days' => $days];
    }

    private function findId(string $table, string $column, string $value): int
    {
        $st = Database::pdo()->prepare("SELECT ID FROM {$table} WHERE {$column} = ? LIMIT 1");
        $st->execute([$value]);
        return (int)$st->fetchColumn();
    }
}
