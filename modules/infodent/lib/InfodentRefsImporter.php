<?php
declare(strict_types=1);

/** Pull filials, doctors (map-only), price list and departments. */
final class InfodentRefsImporter
{
    /**
     * @return array<string,mixed>
     */
    public static function run(bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'filials' => 0,
            'doctors_linked' => 0,
            'doctors_skipped' => 0,
            'services' => 0,
            'departments' => 0,
            'sample_errors' => [],
        ];
        if (!InfodentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            InfodentSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!InfodentConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            InfodentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!InfodentImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            InfodentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        InfodentSyncContext::begin('infodent');
        try {
            $filials = InfodentApiClient::call('GET_FILIAL_LIST', ['FILLIST' => '-1', 'VIEWINWEB' => '-1']);
            if (!$filials['ok']) {
                $stats['error'] = (string)($filials['error'] ?? 'GET_FILIAL_LIST failed');
                InfodentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($filials['rows'] as $row) {
                $fid = trim((string)($row['FILIAL'] ?? ''));
                if ($fid === '') {
                    continue;
                }
                $stats['filials']++;
                if (!$dryRun) {
                    self::mapFilial($fid, $row);
                }
            }

            $deps = InfodentApiClient::call('GET_DEPARTMENT_LIST', ['VIEWINWEB' => '-1']);
            if ($deps['ok']) {
                foreach ($deps['rows'] as $row) {
                    $dep = trim((string)($row['DEPNUM'] ?? ''));
                    if ($dep === '') {
                        continue;
                    }
                    $stats['departments']++;
                    if (!$dryRun) {
                        self::mapDepartment($dep, $row);
                    }
                }
            }

            $services = [];
            $price = InfodentApiClient::call('PRICE_LIST', ['VIEWTYPE' => '2']);
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'PRICE_LIST failed');
                InfodentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($price['rows'] as $row) {
                $sid = trim((string)($row['SCHID'] ?? ''));
                $name = trim((string)($row['SCHNAME'] ?? ''));
                if ($sid === '' || $name === '') {
                    continue;
                }
                $services[] = [
                    'external_id' => $sid,
                    'name' => $name,
                    'price' => (float)($row['SPRICE'] ?? 0),
                ];
            }
            $apply = InfodentImportHub::apply([
                'external_batch_id' => 'infodent-refs-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $filialIds = [];
            foreach ($filials['rows'] as $row) {
                $fid = (int)($row['FILIAL'] ?? 0);
                if ($fid > 0) {
                    $filialIds[$fid] = true;
                }
            }
            if ($filialIds === []) {
                $filialIds[1] = true;
            }
            foreach (array_keys($filialIds) as $fid) {
                $docs = InfodentApiClient::call('GET_DOCTOR_LIST', [
                    'FILLIST' => (string)$fid,
                    'VIEWINWEB' => '-1',
                    'FIRSTROW' => '1',
                    'LASTROW' => '500',
                ], $fid);
                if (!$docs['ok']) {
                    $stats['sample_errors'][] = (string)($docs['error'] ?? 'GET_DOCTOR_LIST failed');
                    continue;
                }
                foreach ($docs['rows'] as $row) {
                    $r = self::linkDoctor($row, $dryRun);
                    if ($r === 'linked') {
                        $stats['doctors_linked']++;
                    } else {
                        $stats['doctors_skipped']++;
                    }
                }
            }

            $stats['ok'] = true;
            InfodentSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            InfodentSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            InfodentSyncContext::end();
        }
    }

    /** @param array<string,string> $row */
    private static function mapFilial(string $fid, array $row): void
    {
        $existing = InfodentIdMapRepository::findLocalId('filial', $fid);
        if ($existing !== null && $existing > 0) {
            return;
        }
        if (!Config::moduleEnabled('branches') || !class_exists('BranchesRepository', false)) {
            InfodentIdMapRepository::upsert('filial', $fid, 1);
            return;
        }
        $name = trim((string)($row['FNAME'] ?? ('Filial ' . $fid)));
        $code = 'infodent-' . $fid;
        $local = 0;
        if (method_exists('BranchesRepository', 'findByCode')) {
            $found = BranchesRepository::findByCode($code);
            if (is_array($found)) {
                $local = (int)($found['id'] ?? $found['ID'] ?? 0);
            }
        }
        if ($local < 1) {
            foreach (self::branchList() as $b) {
                if (mb_strtolower(trim((string)($b['name'] ?? $b['NAME'] ?? ''))) === mb_strtolower($name)) {
                    $local = (int)($b['id'] ?? $b['ID'] ?? 0);
                    break;
                }
            }
        }
        if ($local < 1) {
            try {
                $local = BranchesRepository::create([
                    'name' => $name,
                    'code' => $code,
                    'address' => (string)($row['FADDR'] ?? ''),
                    'tel' => (string)($row['FPHONE'] ?? ''),
                    'hour_start' => 9,
                    'minute_start' => 0,
                    'hour_end' => 21,
                    'minute_end' => 0,
                    'catalog_root_ids' => [],
                    'price_field' => 'price',
                    'enabled' => 1,
                    'num' => (int)$fid,
                ]);
            } catch (Throwable $e) {
                $local = 0;
            }
        }
        if ($local > 0) {
            InfodentIdMapRepository::upsert('filial', $fid, $local);
        }
    }

    /** @return list<array<string,mixed>> */
    private static function branchList(): array
    {
        if (!class_exists('BranchesRepository', false)) {
            return [];
        }
        if (method_exists('BranchesRepository', 'all')) {
            $rows = BranchesRepository::all();
            return is_array($rows) ? $rows : [];
        }
        return [];
    }

    /** @param array<string,string> $row */
    private static function mapDepartment(string $dep, array $row): void
    {
        if (InfodentIdMapRepository::findLocalId('department', $dep) !== null) {
            return;
        }
        $name = mb_strtolower(trim((string)($row['DEPNAME'] ?? '')));
        if ($name === '' || !Config::moduleEnabled('cabinets') || !class_exists('CabinetsRepository', false)) {
            return;
        }
        $listed = CabinetsRepository::list();
        $list = is_array($listed['items'] ?? null) ? $listed['items'] : (is_array($listed) ? $listed : []);
        foreach ($list as $cab) {
            if (!is_array($cab)) {
                continue;
            }
            $cabName = mb_strtolower(trim((string)($cab['name'] ?? $cab['NAME'] ?? '')));
            if ($cabName === $name) {
                $id = (int)($cab['id'] ?? $cab['ID'] ?? 0);
                if ($id > 0) {
                    InfodentIdMapRepository::upsert('department', $dep, $id);
                }
                return;
            }
        }
    }

    /**
     * @param array<string,string> $row
     * @return 'linked'|'skipped'
     */
    private static function linkDoctor(array $row, bool $dryRun): string
    {
        $extId = trim((string)($row['DCODE'] ?? ''));
        if ($extId === '' || $extId === '0') {
            return 'skipped';
        }
        $mapped = InfodentIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(trim((string)($row['DNAME'] ?? '')));
        $localId = 0;
        if ($name !== '' && class_exists('UsersRepository', false)) {
            foreach (UsersRepository::listEnabledStaff() as $u) {
                if (mb_strtolower(trim((string)($u['name'] ?? ''))) === $name) {
                    $localId = (int)$u['id'];
                    break;
                }
            }
        }
        if ($localId < 1) {
            return 'skipped';
        }
        if (!$dryRun) {
            InfodentIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }
}
