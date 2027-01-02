<?php
declare(strict_types=1);

/** Pull buildings, departments, rooms, doctors (map-only), services and talon statuses. */
final class ArchimedRefsImporter
{
    /**
     * @return array<string,mixed>
     */
    public static function run(bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'buildings' => 0,
            'branchs' => 0,
            'rooms' => 0,
            'doctors_linked' => 0,
            'doctors_skipped' => 0,
            'services' => 0,
            'groups' => 0,
            'doctor_services' => 0,
            'statuses' => 0,
            'sample_errors' => [],
        ];
        if (!ArchimedConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ArchimedSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ArchimedConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            ArchimedSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!ArchimedImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            ArchimedSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        ArchimedSyncContext::begin('archimed');
        try {
            $buildings = ArchimedApiClient::listAll('buildings', ['id', 'name', 'address']);
            if (!$buildings['ok']) {
                $stats['error'] = (string)($buildings['error'] ?? 'buildings failed');
                ArchimedSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($buildings['rows'] as $row) {
                $fid = trim((string)($row['id'] ?? ''));
                if ($fid === '') {
                    continue;
                }
                $stats['buildings']++;
                if (!$dryRun) {
                    self::mapBuilding($fid, $row);
                }
            }

            $branchs = ArchimedApiClient::listAll('branchs', ['id', 'name']);
            if ($branchs['ok']) {
                foreach ($branchs['rows'] as $row) {
                    $dep = trim((string)($row['id'] ?? ''));
                    if ($dep === '') {
                        continue;
                    }
                    $stats['branchs']++;
                    if (!$dryRun) {
                        self::mapNamed('department', $dep, (string)($row['name'] ?? ''));
                    }
                }
            }

            $rooms = ArchimedApiClient::listAll('rooms', ['id', 'name', 'build_id']);
            if ($rooms['ok']) {
                foreach ($rooms['rows'] as $row) {
                    $rid = trim((string)($row['id'] ?? ''));
                    if ($rid === '') {
                        continue;
                    }
                    $stats['rooms']++;
                    if (!$dryRun) {
                        self::mapNamed('room', $rid, (string)($row['name'] ?? ''));
                    }
                }
            }

            $groups = ArchimedApiClient::listAll('groupservices', ['id', 'name', 'owner']);
            if ($groups['ok']) {
                $stats['groups'] = count($groups['rows']);
            }

            $services = [];
            $price = ArchimedApiClient::listAll('services', ['id', 'kind', 'name', 'base_cost', 'group_id', 'duration']);
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'services failed');
                ArchimedSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($price['rows'] as $row) {
                $kind = (int)($row['kind'] ?? 0);
                if ($kind !== 0) {
                    continue;
                }
                $sid = trim((string)($row['id'] ?? ''));
                $name = trim((string)($row['name'] ?? ''));
                if ($sid === '' || $name === '') {
                    continue;
                }
                $services[] = [
                    'external_id' => $sid,
                    'name' => $name,
                    'price' => (float)($row['base_cost'] ?? 0),
                ];
            }
            $apply = ArchimedImportHub::apply([
                'external_batch_id' => 'archimed-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $ds = ArchimedApiClient::listAll('doctor-services', []);
            if ($ds['ok']) {
                $stats['doctor_services'] = count($ds['rows']);
            }

            $st = ArchimedApiClient::listAll('talonstatuses', ['id', 'name']);
            if ($st['ok']) {
                foreach ($st['rows'] as $row) {
                    $sid = trim((string)($row['id'] ?? ''));
                    if ($sid === '') {
                        continue;
                    }
                    $stats['statuses']++;
                    if (!$dryRun) {
                        ArchimedIdMapRepository::upsert('talon_status', $sid, max(1, (int)$sid));
                    }
                }
            }

            $docs = ArchimedApiClient::listAll('doctors', ['id', 'name', 'name1', 'name2', 'phone', 'branch_id']);
            if (!$docs['ok']) {
                $stats['sample_errors'][] = (string)($docs['error'] ?? 'doctors failed');
            } else {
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
            ArchimedSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            ArchimedSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            ArchimedSyncContext::end();
        }
    }

    /** @param array<string,mixed> $row */
    private static function mapBuilding(string $fid, array $row): void
    {
        $existing = ArchimedIdMapRepository::findLocalId('filial', $fid);
        if ($existing !== null && $existing > 0) {
            return;
        }
        if (!Config::moduleEnabled('branches') || !class_exists('BranchesRepository', false)) {
            ArchimedIdMapRepository::upsert('filial', $fid, 1);
            return;
        }
        $name = trim((string)($row['name'] ?? ('Building ' . $fid)));
        $code = 'archimed-' . $fid;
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
                    'address' => (string)($row['address'] ?? ''),
                    'tel' => '',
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
            ArchimedIdMapRepository::upsert('filial', $fid, $local);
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

    private static function mapNamed(string $entity, string $extId, string $name): void
    {
        if (ArchimedIdMapRepository::findLocalId($entity, $extId) !== null) {
            return;
        }
        $name = mb_strtolower(trim($name));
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
                    ArchimedIdMapRepository::upsert($entity, $extId, $id);
                }
                return;
            }
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'linked'|'skipped'
     */
    private static function linkDoctor(array $row, bool $dryRun): string
    {
        $extId = trim((string)($row['id'] ?? ''));
        if ($extId === '' || $extId === '0') {
            return 'skipped';
        }
        $mapped = ArchimedIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(trim(
            (string)($row['name'] ?? '') . ' ' . (string)($row['name1'] ?? '') . ' ' . (string)($row['name2'] ?? '')
        ));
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
            ArchimedIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }
}
