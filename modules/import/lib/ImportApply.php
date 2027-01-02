<?php
declare(strict_types=1);

/**
 * Shared apply layer for POS ingest, TabularIngest, and bridge normalizers (RM-12/21).
 * Soft-requires clients / catalog / procedures / ledger modules.
 */
final class ImportApply
{
    /**
     * @param array{
     *   source:string,
     *   tenant?:string,
     *   external_batch_id?:string,
     *   dry_run?:bool,
     *   user_id?:int,
     *   schema_version?:string|int,
     *   clients?:list<array<string,mixed>>,
     *   staff?:list<array<string,mixed>>,
     *   services?:list<array<string,mixed>>,
     *   procedures?:list<array<string,mixed>>,
     *   cash_moves?:list<array<string,mixed>>,
     *   refunds?:list<array<string,mixed>>,
     *   meta?:array<string,mixed>
     * } $payload
     * @return array{
     *   ok:bool,
     *   batch_id:int,
     *   status:string,
     *   created:int,
     *   updated:int,
     *   skipped:int,
     *   errors:int,
     *   error?:string,
     *   items?:list<array<string,mixed>>
     * }
     */
    public static function apply(array $payload): array
    {
        $source = trim((string)($payload['source'] ?? ''));
        if ($source === '') {
            return self::fail(0, 'source required');
        }
        if (!ImportBatchesRepository::tableReady() || !ImportIdMapRepository::tableReady()) {
            return self::fail(0, 'import tables missing — run migrate');
        }
        self::bootSoftDeps();

        // Pseudonymized data mode: every row is rebuilt from an allowlist before any repository or journal sees it.
        $pseudo = ImportDataMode::isPseudonymized();
        if ($pseudo) {
            try {
                Pseudonymizer::ensureKey();
            } catch (Throwable $e) {
                return self::fail(0, 'pseudonymization key unavailable');
            }
        }

        $tenant = trim((string)($payload['tenant'] ?? ''));
        $externalBatchId = trim((string)($payload['external_batch_id'] ?? ''));
        if ($externalBatchId === '') {
            $externalBatchId = 'auto-' . bin2hex(random_bytes(8));
        }
        $dryRun = !empty($payload['dry_run']);

        $existing = ImportBatchesRepository::findByExternal($source, $externalBatchId);
        if ($existing !== null
            && (string)($existing['STATUS'] ?? '') === ImportBatchesRepository::STATUS_APPLIED
            && !$dryRun
        ) {
            return [
                'ok' => true,
                'batch_id' => (int)$existing['ID'],
                'status' => ImportBatchesRepository::STATUS_APPLIED,
                'created' => (int)($existing['CREATED'] ?? 0),
                'updated' => (int)($existing['UPDATED'] ?? 0),
                'skipped' => (int)($existing['SKIPPED'] ?? 0),
                'errors' => (int)($existing['ERRORS'] ?? 0),
                'idempotent' => true,
            ];
        }

        $batchId = 0;
        if ($existing !== null && $dryRun) {
            $batchId = (int)$existing['ID'];
        } elseif ($existing !== null
            && in_array((string)$existing['STATUS'], [
                ImportBatchesRepository::STATUS_DRY_RUN,
                ImportBatchesRepository::STATUS_FAILED,
                ImportBatchesRepository::STATUS_ROLLED_BACK,
            ], true)
        ) {
            $batchId = (int)$existing['ID'];
            if (!$dryRun) {
                Database::pdo()->prepare('DELETE FROM base_import_batch_items WHERE ID_BATCH = ?')
                    ->execute([$batchId]);
            }
        } else {
            $batchId = ImportBatchesRepository::create([
                'source' => $source,
                'tenant' => $tenant,
                'external_batch_id' => $externalBatchId,
                'status' => $dryRun
                    ? ImportBatchesRepository::STATUS_DRY_RUN
                    : ImportBatchesRepository::STATUS_APPLIED,
                'user_id' => (int)($payload['user_id'] ?? Auth::userId()),
                'pseudo' => $pseudo,
                'meta' => array_merge(
                    is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
                    ['schema_version' => (string)($payload['schema_version'] ?? '1')]
                ),
            ]);
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = 0;
        $itemRows = [];

        $sections = [
            'client' => is_array($payload['clients'] ?? null) ? $payload['clients'] : [],
            'staff' => is_array($payload['staff'] ?? null) ? $payload['staff'] : [],
            'service' => is_array($payload['services'] ?? null) ? $payload['services'] : [],
            'procedure' => is_array($payload['procedures'] ?? null) ? $payload['procedures'] : [],
            'cash_move' => array_merge(
                is_array($payload['cash_moves'] ?? null) ? $payload['cash_moves'] : [],
                is_array($payload['refunds'] ?? null)
                    ? array_map(static function (array $r): array {
                        $r['_refund'] = true;
                        return $r;
                    }, $payload['refunds'])
                    : []
            ),
        ];

        foreach ($sections as $entity => $rows) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    $skipped++;
                    continue;
                }
                try {
                    if ($pseudo) {
                        $row = ImportMinimizer::row($entity, $row, $source, $tenant);
                    }
                    $result = match ($entity) {
                        'client' => self::applyClient($source, $tenant, $row, $dryRun),
                        'staff' => self::applyStaff($source, $tenant, $row, $dryRun),
                        'service' => self::applyService($source, $tenant, $row, $dryRun),
                        'procedure' => self::applyProcedure($source, $tenant, $row, $dryRun),
                        'cash_move' => self::applyCashMove($source, $tenant, $row, $dryRun),
                        default => ['action' => 'skip', 'error' => 'unknown entity'],
                    };
                } catch (Throwable $e) {
                    // Pseudonymized mode: the message may quote a value of the row (SQL errors do); keep only the class.
                    $result = [
                        'action' => 'error',
                        'external_id' => $pseudo ? '' : (string)($row['external_id'] ?? ''),
                        'local_id' => 0,
                        'error' => $pseudo ? ImportMinimizer::redactError($e) : $e->getMessage(),
                        'payload' => $pseudo ? [] : $row,
                    ];
                }

                $action = (string)($result['action'] ?? 'skip');
                if ($action === 'created') {
                    $created++;
                } elseif ($action === 'updated' || $action === 'linked') {
                    $updated++;
                } elseif ($action === 'error') {
                    $errors++;
                } else {
                    $skipped++;
                }

                $item = [
                    'entity' => $entity,
                    'external_id' => (string)($result['external_id'] ?? $row['external_id'] ?? ''),
                    'local_id' => (int)($result['local_id'] ?? 0),
                    'action' => $action === 'linked' ? 'updated' : $action,
                    'payload' => $result['payload'] ?? $row,
                    'error' => (string)($result['error'] ?? ''),
                ];
                $itemRows[] = $item;
                if (!$dryRun) {
                    ImportBatchesRepository::addItem($batchId, $item);
                }
            }
        }

        $status = $dryRun
            ? ImportBatchesRepository::STATUS_DRY_RUN
            : ($errors > 0 && $created === 0 && $updated === 0
                ? ImportBatchesRepository::STATUS_FAILED
                : ImportBatchesRepository::STATUS_APPLIED);

        ImportBatchesRepository::updateStats($batchId, [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
            'status' => $status,
        ]);

        if (!$dryRun && $status === ImportBatchesRepository::STATUS_APPLIED) {
            EventBus::emit('import.batch.applied', [
                'batch_id' => $batchId,
                'source' => $source,
                'tenant' => $tenant,
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors' => $errors,
            ]);
        }

        return [
            'ok' => $errors === 0 || $created > 0 || $updated > 0 || $dryRun,
            'batch_id' => $batchId,
            'status' => $status,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
            'items' => $itemRows,
        ];
    }

    /**
     * Best-effort rollback of an applied batch (created rows only).
     *
     * @return array{ok:bool,batch_id:int,rolled_back:int,skipped:int,error?:string}
     */
    public static function rollback(int $batchId): array
    {
        self::bootSoftDeps();
        $batch = ImportBatchesRepository::find($batchId);
        if ($batch === null) {
            return ['ok' => false, 'batch_id' => $batchId, 'rolled_back' => 0, 'skipped' => 0, 'error' => 'batch not found'];
        }
        if ((string)($batch['STATUS'] ?? '') !== ImportBatchesRepository::STATUS_APPLIED) {
            return [
                'ok' => false,
                'batch_id' => $batchId,
                'rolled_back' => 0,
                'skipped' => 0,
                'error' => 'batch status is ' . (string)($batch['STATUS'] ?? ''),
            ];
        }

        $source = (string)($batch['SOURCE'] ?? '');
        $tenant = (string)($batch['TENANT'] ?? '');
        $rolled = 0;
        $skipped = 0;

        $items = ImportBatchesRepository::items($batchId);
        // Reverse order so dependents (procedures) go before clients/services.
        for ($i = count($items) - 1; $i >= 0; $i--) {
            $item = $items[$i];
            $action = (string)($item['ACTION'] ?? '');
            $entity = (string)($item['ENTITY'] ?? '');
            $localId = (int)($item['LOCAL_ID'] ?? 0);
            $extId = (string)($item['EXTERNAL_ID'] ?? '');
            if ($action !== 'created' || $localId < 1) {
                $skipped++;
                continue;
            }
            try {
                self::rollbackOne($source, $tenant, $entity, $extId, $localId);
                $rolled++;
            } catch (Throwable $e) {
                $skipped++;
            }
        }

        ImportBatchesRepository::updateStats($batchId, [
            'status' => ImportBatchesRepository::STATUS_ROLLED_BACK,
            'meta' => ['rolled_back' => $rolled, 'rollback_skipped' => $skipped],
        ]);

        return [
            'ok' => true,
            'batch_id' => $batchId,
            'rolled_back' => $rolled,
            'skipped' => $skipped,
        ];
    }

    private static function rollbackOne(
        string $source,
        string $tenant,
        string $entity,
        string $extId,
        int $localId
    ): void {
        if ($entity === 'procedure' && Config::moduleEnabled('procedures') && class_exists('ProceduresRepository', false)) {
            ProceduresRepository::deleteByIds([$localId]);
        } elseif ($entity === 'cash_move' && Config::moduleEnabled('ledger') && class_exists('LedgerMovesRepository', false)) {
            LedgerMovesRepository::softDeleteByIds([$localId]);
        } elseif ($entity === 'client' && Config::moduleEnabled('clients') && class_exists('ClientsRepository', false)) {
            $existing = ClientsRepository::find($localId);
            if ($existing !== null) {
                $existing['enabled'] = 0;
                ClientsRepository::update($localId, $existing);
            }
        } elseif ($entity === 'staff' && class_exists('UsersRepository', false)) {
            UsersRepository::update($localId, ['enabled' => '0']);
        } elseif ($entity === 'service' && Config::moduleEnabled('catalog') && class_exists('ProductsRepository', false)) {
            $row = ProductsRepository::find($localId);
            if ($row !== null) {
                $data = ProductsRepository::dataFromPost([
                    'category' => (int)($row['category'] ?? 0),
                    'name' => (string)($row['name'] ?? ''),
                    'name_price' => (string)($row['name_price'] ?? $row['name'] ?? ''),
                    'description' => (string)($row['description'] ?? ''),
                    'enabled' => 0,
                    'num' => (int)($row['num'] ?? 0),
                    'price' => (float)($row['price'] ?? 0),
                    'price2' => (float)($row['price2'] ?? 0),
                    'price3' => (float)($row['price3'] ?? 0),
                    'price4' => (float)($row['price4'] ?? 0),
                    'price5' => (float)($row['price5'] ?? 0),
                    'is_material' => (int)($row['is_material'] ?? 0),
                    'type_id' => (int)($row['type_id'] ?? 0),
                    'time_sec' => (int)($row['time_sec'] ?? 0),
                    'time_net' => (int)($row['time_net'] ?? 0),
                    'descr_proc' => (string)($row['descr_proc'] ?? ''),
                    'unit_id' => (int)($row['unit_id'] ?? 0),
                    'unit_use_id' => (int)($row['unit_use_id'] ?? 0),
                    'supplier_id' => (int)($row['supplier_id'] ?? 0),
                    'stock_min' => (float)($row['stock_min'] ?? 0),
                    'stock_max' => (float)($row['stock_max'] ?? 0),
                    'hide_on_site' => (int)($row['hide_on_site'] ?? 0),
                    'hide_in_history' => (int)($row['hide_in_history'] ?? 0),
                    'dop_cat' => (int)($row['dop_cat'] ?? 0),
                ]);
                ProductsRepository::update($localId, $data);
            }
        }
        if ($extId !== '') {
            ImportIdMapRepository::deleteByLocal($source, $tenant, $entity, $localId);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string,payload?:array}
     */
    private static function applyClient(string $source, string $tenant, array $row, bool $dryRun): array
    {
        $extId = trim((string)($row['external_id'] ?? ''));
        if ($extId === '') {
            return ['action' => 'error', 'external_id' => '', 'local_id' => 0, 'error' => 'client.external_id required'];
        }
        if (!Config::moduleEnabled('clients') || !class_exists('ClientsRepository', false)) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'clients module required'];
        }
        if (!empty($row['_ps'])) {
            return self::applyClientPseudo($source, $tenant, $row, $dryRun);
        }

        $tel = ImportPhone::normalize((string)($row['phone'] ?? $row['tel'] ?? ''));
        if ($tel === null) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'client phone invalid'];
        }
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            $name = $tel;
        }

        $mapped = ImportIdMapRepository::findLocalId($source, $tenant, 'client', $extId);
        $existing = $mapped !== null ? ClientsRepository::find($mapped) : null;
        if ($existing === null) {
            $existing = ClientsRepository::findByTel($tel);
        }

        $data = [
            'name' => $name,
            'tel' => $tel,
            'mail' => trim((string)($row['email'] ?? $row['mail'] ?? '')),
            'birthday' => self::nullableDate($row['birthday'] ?? null),
            'gender' => isset($row['gender']) ? (int)$row['gender'] : null,
            'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
            'status_id' => (int)($existing['status_id'] ?? $row['status_id'] ?? 0),
            'staff_user_id' => isset($existing['staff_user_id']) && (int)$existing['staff_user_id'] > 0
                ? (int)$existing['staff_user_id']
                : null,
            'surname' => self::nullableStr($row['surname'] ?? null),
            'pname' => self::nullableStr($row['pname'] ?? $row['firstname'] ?? null),
            'patronymic' => self::nullableStr($row['patronymic'] ?? null),
            'passport_serie' => self::incomingOrExisting($row, $existing, 'passport_serie'),
            'passport_number' => self::incomingOrExisting($row, $existing, 'passport_number'),
            'passport_issued_by' => self::incomingOrExisting($row, $existing, 'passport_issued_by'),
            'passport_issued_at' => self::incomingOrExisting($row, $existing, 'passport_issued_at', true),
            'passport_birthday' => self::incomingOrExisting($row, $existing, 'passport_birthday', true),
            'address_passport' => self::incomingOrExisting($row, $existing, 'address_passport'),
            'address_fact' => self::incomingOrExisting($row, $existing, 'address_fact'),
            'subscribe' => (int)($existing['subscribe'] ?? 1),
            'notes' => self::nullableStr($row['notes'] ?? $row['comment'] ?? null) ?? ($existing['notes'] ?? null),
        ];

        if ($dryRun) {
            return [
                'action' => $existing !== null ? 'updated' : 'created',
                'external_id' => $extId,
                'local_id' => $existing !== null ? (int)$existing['id'] : 0,
                'payload' => $row,
            ];
        }

        if ($existing !== null) {
            $localId = (int)$existing['id'];
            ClientsRepository::update($localId, $data);
            ImportIdMapRepository::upsert($source, $tenant, 'client', $extId, $localId);
            return ['action' => $mapped === $localId ? 'updated' : 'linked', 'external_id' => $extId, 'local_id' => $localId];
        }

        $localId = ClientsRepository::create($data);
        ImportIdMapRepository::upsert($source, $tenant, 'client', $extId, $localId);
        return ['action' => 'created', 'external_id' => $extId, 'local_id' => $localId];
    }

    /**
     * Pseudonymized data mode: the row is already minimised (ImportMinimizer). The client lands in the ordinary
     * `base_clients` as `ps_<hex>` with a `ps:` token in `tel`; one person from two sources stays one row because
     * the token is keyed on the normalised phone. No identifying column is written.
     *
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string,payload?:array}
     */
    private static function applyClientPseudo(string $source, string $tenant, array $row, bool $dryRun): array
    {
        $extId = trim((string)($row['external_id'] ?? ''));
        $tel = (string)($row['tel_token'] ?? '');
        if (!Pseudonymizer::isToken($tel)) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'client pseudonym missing'];
        }
        $mapped = ImportIdMapRepository::findLocalId($source, $tenant, 'client', $extId);
        $existing = $mapped !== null ? ClientsRepository::find($mapped) : null;
        if ($existing === null) {
            foreach ((array)($row['phone_tokens'] ?? [$tel]) as $candidate) {
                $existing = ClientsRepository::findByTel((string)$candidate);
                if ($existing !== null) {
                    break;
                }
            }
        }

        $data = [
            'name' => 'ps_' . Pseudonymizer::shortLabel((string)($existing['tel'] ?? $tel)),
            'tel' => (string)($existing['tel'] ?? $tel),
            'mail' => '',
            'birthday' => $row['birthday'] ?? ($existing['birthday'] ?? null),
            'gender' => isset($row['gender']) ? (int)$row['gender'] : ($existing['gender'] ?? null),
            'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
            'status_id' => (int)($existing['status_id'] ?? 0),
            'staff_user_id' => null,
            'surname' => null,
            'pname' => null,
            'patronymic' => null,
            'passport_serie' => null,
            'passport_number' => null,
            'passport_issued_by' => null,
            'passport_issued_at' => null,
            'passport_birthday' => null,
            'address_passport' => null,
            'address_fact' => null,
            'subscribe' => 0,
            'notes' => null,
        ];

        if ($dryRun) {
            return [
                'action' => $existing !== null ? 'updated' : 'created',
                'external_id' => $extId,
                'local_id' => $existing !== null ? (int)$existing['id'] : 0,
                'payload' => $row,
            ];
        }
        if ($existing !== null) {
            $localId = (int)$existing['id'];
            ClientsRepository::update($localId, $data);
            ImportIdMapRepository::upsert($source, $tenant, 'client', $extId, $localId, true);
            return ['action' => $mapped === $localId ? 'updated' : 'linked', 'external_id' => $extId, 'local_id' => $localId];
        }
        $localId = ClientsRepository::create($data);
        ImportIdMapRepository::upsert($source, $tenant, 'client', $extId, $localId, true);
        return ['action' => 'created', 'external_id' => $extId, 'local_id' => $localId];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string}
     */
    private static function applyStaff(string $source, string $tenant, array $row, bool $dryRun): array
    {
        $extId = trim((string)($row['external_id'] ?? ''));
        if ($extId === '') {
            return ['action' => 'error', 'external_id' => '', 'local_id' => 0, 'error' => 'staff.external_id required'];
        }
        if (!class_exists('UsersRepository', false) || !class_exists('StatusesRepository', false)) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'users unavailable'];
        }

        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            $name = 'Import staff ' . $extId;
        }
        $phone = trim((string)($row['phone'] ?? $row['tel'] ?? ''));
        $email = trim((string)($row['email'] ?? $row['mail'] ?? ''));
        $enabled = isset($row['enabled']) ? (!empty($row['enabled']) ? '1' : '0') : '1';
        $login = trim((string)($row['login'] ?? ''));
        if ($login === '') {
            $login = self::staffLogin($source, $extId, $phone, $email);
        }

        $mapped = ImportIdMapRepository::findLocalId($source, $tenant, 'staff', $extId);
        if ($mapped !== null && $mapped > 0) {
            if (!$dryRun) {
                UsersRepository::update($mapped, [
                    'name' => $name,
                    'mail' => $email,
                    'tel' => $phone,
                    'enabled' => $enabled,
                ]);
            }
            return ['action' => 'updated', 'external_id' => $extId, 'local_id' => $mapped];
        }

        $existing = UsersRepository::findByLogin($login);
        if ($existing !== null) {
            $localId = (int)$existing['id'];
            if (!$dryRun) {
                UsersRepository::update($localId, [
                    'name' => $name,
                    'mail' => $email !== '' ? $email : (string)($existing['mail'] ?? ''),
                    'tel' => $phone !== '' ? $phone : (string)($existing['tel'] ?? ''),
                    'enabled' => $enabled,
                ]);
                ImportIdMapRepository::upsert($source, $tenant, 'staff', $extId, $localId, !empty($row['_ps']));
            }
            return ['action' => 'linked', 'external_id' => $extId, 'local_id' => $localId];
        }

        if ($dryRun) {
            return ['action' => 'created', 'external_id' => $extId, 'local_id' => 0];
        }

        $statusId = self::defaultStaffStatusId();
        if ($statusId < 1) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'no non-superadmin status'];
        }
        $blob = StatusesRepository::encodePermissions([
            'core.home' => 1,
            'calendar.view' => 1,
            'workweeks.view' => 1,
            'clients.view' => 1,
            'procedures.view' => 1,
        ]);
        $localId = UsersRepository::create([
            'login' => $login,
            'password_plain' => bin2hex(random_bytes(12)),
            'name' => $name,
            'mail' => $email,
            'tel' => $phone,
            'enabled' => $enabled,
            'ID_STATUS' => $statusId,
            'status_blob' => $blob,
            'content' => 'import staff ' . $source . '#' . $extId,
        ]);
        ImportIdMapRepository::upsert($source, $tenant, 'staff', $extId, $localId, !empty($row['_ps']));
        return ['action' => 'created', 'external_id' => $extId, 'local_id' => $localId];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string}
     */
    private static function applyService(string $source, string $tenant, array $row, bool $dryRun): array
    {
        $extId = trim((string)($row['external_id'] ?? ''));
        if ($extId === '') {
            return ['action' => 'error', 'external_id' => '', 'local_id' => 0, 'error' => 'service.external_id required'];
        }
        if (!Config::moduleEnabled('catalog') || !class_exists('ProductsRepository', false)) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'catalog module required'];
        }

        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'service.name required'];
        }
        $price = (float)($row['price'] ?? 0);
        $category = max(0, (int)($row['category_id'] ?? $row['category'] ?? 0));
        $timeSec = max(0, (int)($row['time_sec'] ?? $row['duration'] ?? 0));
        $typeId = max(0, (int)($row['type_id'] ?? $row['type'] ?? 0));

        $mapped = ImportIdMapRepository::findLocalId($source, $tenant, 'service', $extId);
        if ($mapped !== null && $mapped > 0) {
            $existing = ProductsRepository::find($mapped);
            if ($existing !== null) {
                if (!$dryRun) {
                    $data = ProductsRepository::dataFromPost([
                        'category' => $category > 0 ? $category : (int)($existing['category'] ?? 0),
                        'name' => $name,
                        'name_price' => trim((string)($row['name_price'] ?? $name)),
                        'description' => (string)($row['description'] ?? $existing['description'] ?? ''),
                        'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : (int)($existing['enabled'] ?? 1),
                        'num' => (int)($existing['num'] ?? 0),
                        'price' => $price,
                        'price2' => (float)($existing['price2'] ?? 0),
                        'price3' => (float)($existing['price3'] ?? 0),
                        'price4' => (float)($existing['price4'] ?? 0),
                        'price5' => (float)($existing['price5'] ?? 0),
                        'is_material' => 0,
                        'type_id' => $typeId > 0 ? $typeId : (int)($existing['type_id'] ?? 0),
                        'time_sec' => $timeSec > 0 ? $timeSec : (int)($existing['time_sec'] ?? 0),
                        'time_net' => (int)($existing['time_net'] ?? 0),
                        'descr_proc' => (string)($row['descr_proc'] ?? $existing['descr_proc'] ?? ''),
                        'unit_id' => (int)($existing['unit_id'] ?? 0),
                        'unit_use_id' => (int)($existing['unit_use_id'] ?? 0),
                        'supplier_id' => (int)($existing['supplier_id'] ?? 0),
                        'stock_min' => (float)($existing['stock_min'] ?? 0),
                        'stock_max' => (float)($existing['stock_max'] ?? 0),
                        'hide_on_site' => (int)($existing['hide_on_site'] ?? 0),
                        'hide_in_history' => (int)($existing['hide_in_history'] ?? 0),
                        'dop_cat' => (int)($existing['dop_cat'] ?? 0),
                    ]);
                    ProductsRepository::update($mapped, $data);
                }
                return ['action' => 'updated', 'external_id' => $extId, 'local_id' => $mapped];
            }
        }

        if ($dryRun) {
            return ['action' => 'created', 'external_id' => $extId, 'local_id' => 0];
        }

        $data = ProductsRepository::dataFromPost([
            'category' => $category,
            'name' => $name,
            'name_price' => trim((string)($row['name_price'] ?? $name)),
            'description' => (string)($row['description'] ?? ''),
            'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
            'num' => 0,
            'price' => $price,
            'price2' => 0,
            'price3' => 0,
            'price4' => 0,
            'price5' => 0,
            'is_material' => 0,
            'type_id' => $typeId,
            'time_sec' => $timeSec,
            'time_net' => 0,
            'descr_proc' => (string)($row['descr_proc'] ?? ''),
            'unit_id' => 0,
            'unit_use_id' => 0,
            'supplier_id' => 0,
            'stock_min' => 0,
            'stock_max' => 0,
            'hide_on_site' => 0,
            'hide_in_history' => 0,
            'dop_cat' => 0,
        ]);
        $localId = ProductsRepository::create($data);
        ImportIdMapRepository::upsert($source, $tenant, 'service', $extId, $localId);
        return ['action' => 'created', 'external_id' => $extId, 'local_id' => $localId];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string}
     */
    private static function applyProcedure(string $source, string $tenant, array $row, bool $dryRun): array
    {
        $extId = trim((string)($row['external_id'] ?? ''));
        if ($extId === '') {
            return ['action' => 'error', 'external_id' => '', 'local_id' => 0, 'error' => 'procedure.external_id required'];
        }
        if (!Config::moduleEnabled('procedures') || !class_exists('ProceduresRepository', false)) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'procedures module required'];
        }

        $mapped = ImportIdMapRepository::findLocalId($source, $tenant, 'procedure', $extId);
        if ($mapped !== null && $mapped > 0) {
            return ['action' => 'skip', 'external_id' => $extId, 'local_id' => $mapped, 'error' => 'already mapped'];
        }

        $clientLocal = self::resolveRef($source, $tenant, 'client', $row, ['client_id', 'client_external_id', 'id_user']);
        $staffLocal = self::resolveRef($source, $tenant, 'staff', $row, ['staff_id', 'staff_external_id', 'operator_id', 'id_operator']);
        $serviceLocal = self::resolveRef($source, $tenant, 'service', $row, ['service_id', 'service_external_id', 'good_id', 'id_good']);

        if ($serviceLocal < 1 && isset($row['id_good'])) {
            $serviceLocal = (int)$row['id_good'];
        }
        if ($clientLocal < 1 && isset($row['id_user'])) {
            $clientLocal = (int)$row['id_user'];
        }
        if ($staffLocal < 1 && isset($row['id_operator'])) {
            $staffLocal = (int)$row['id_operator'];
        }

        $dtStart = self::parseTs($row['dtstart'] ?? $row['start'] ?? null);
        $dtEnd = self::parseTs($row['dtend'] ?? $row['end'] ?? null);
        if ($dtStart < 1) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'procedure.dtstart required'];
        }
        if ($dtEnd < $dtStart) {
            $dur = max(0, (int)($row['duration'] ?? $row['time_sec'] ?? 3600));
            $dtEnd = $dtStart + ($dur > 0 ? $dur : 3600);
        }
        $summ = (float)($row['summ'] ?? $row['amount'] ?? $row['price'] ?? 0);
        $typeId = max(0, (int)($row['type'] ?? $row['type_id'] ?? 0));
        if ($typeId < 1 && $serviceLocal > 0 && class_exists('ProductsRepository', false)) {
            $prod = ProductsRepository::find($serviceLocal);
            if ($prod !== null) {
                $typeId = (int)($prod['type_id'] ?? $prod['type'] ?? 0);
            }
        }

        if ($dryRun) {
            return ['action' => 'created', 'external_id' => $extId, 'local_id' => 0];
        }

        $localId = ProceduresRepository::create([
            'dtstart' => $dtStart,
            'dtend' => $dtEnd,
            'dtend_plan' => $dtEnd,
            'id_operator' => max(0, $staffLocal),
            'id_admin' => (int)($row['id_admin'] ?? Auth::userId()),
            'id_good' => max(0, $serviceLocal),
            'id_table' => max(1, (int)($row['id_table'] ?? 1)),
            'id_user' => max(0, $clientLocal),
            'id_terminal' => max(0, (int)($row['id_terminal'] ?? 0)),
            'type' => $typeId,
            'summ' => $summ,
            'summ_default' => (float)($row['summ_default'] ?? $summ),
            'notice' => trim((string)($row['notice'] ?? '[import:' . $source . '] ' . $extId)),
            'enabled' => isset($row['enabled']) ? (int)!empty($row['enabled']) : 1,
            'token' => bin2hex(random_bytes(16)),
            'id_event_parent' => max(0, (int)($row['id_event_parent'] ?? 0)),
            'onec_id' => (string)($row['onec_id'] ?? ''),
            'onec_bracelet' => (string)($row['onec_bracelet'] ?? ''),
            'restored' => (int)($row['restored'] ?? 0),
            'id_branch' => max(0, (int)($row['id_branch'] ?? 0)),
        ]);
        ImportIdMapRepository::upsert($source, $tenant, 'procedure', $extId, $localId, !empty($row['_ps']));
        return ['action' => 'created', 'external_id' => $extId, 'local_id' => $localId];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{action:string,external_id:string,local_id:int,error?:string}
     */
    private static function applyCashMove(string $source, string $tenant, array $row, bool $dryRun): array
    {
        $extId = trim((string)($row['external_id'] ?? ''));
        if ($extId === '') {
            return ['action' => 'error', 'external_id' => '', 'local_id' => 0, 'error' => 'cash_move.external_id required'];
        }
        if (!Config::moduleEnabled('ledger') || !class_exists('LedgerMovesRepository', false)) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'ledger module required'];
        }

        $mapEntity = !empty($row['_refund']) ? 'refund' : 'cash_move';
        $mapped = ImportIdMapRepository::findLocalId($source, $tenant, $mapEntity, $extId);
        if ($mapped !== null && $mapped > 0) {
            return ['action' => 'skip', 'external_id' => $extId, 'local_id' => $mapped, 'error' => 'already mapped'];
        }

        $accountId = (int)($row['account_id'] ?? 0);
        $typeId = (int)($row['type_id'] ?? 0);
        $summ = (float)($row['summ'] ?? $row['amount'] ?? 0);
        if (!empty($row['_refund']) && $summ > 0) {
            $summ = -abs($summ);
        }
        if ($accountId < 1 || $typeId < 1) {
            return [
                'action' => 'error',
                'external_id' => $extId,
                'local_id' => 0,
                'error' => 'cash_move.account_id and type_id required',
            ];
        }
        if (abs($summ) < 0.00001) {
            return ['action' => 'error', 'external_id' => $extId, 'local_id' => 0, 'error' => 'cash_move.summ required'];
        }

        $dt = self::parseTs($row['dt'] ?? $row['date'] ?? null);
        if ($dt < 1) {
            $dt = time();
        }
        $descr = trim((string)($row['descr'] ?? $row['description'] ?? ''));
        if ($descr === '') {
            $descr = '[pos:' . $source . '] ' . $extId;
        } elseif (strpos($descr, '[pos:') === false) {
            $descr = '[pos:' . $source . '] ' . $descr;
        }
        $direction = (int)($row['direction'] ?? ($summ < 0 ? -1 : 1));

        if ($dryRun) {
            return ['action' => 'created', 'external_id' => $extId, 'local_id' => 0];
        }

        $localId = LedgerMovesRepository::create([
            'account_id' => $accountId,
            'type_id' => $typeId,
            'direction' => $direction,
            'summ' => abs($summ),
            'descr' => $descr,
            'dt' => $dt,
            'unconfirmed' => (int)($row['unconfirmed'] ?? 0),
            'dt_create' => time(),
            'user_create' => Auth::userId(),
            'payment_id' => 0,
            'supplier_id' => 0,
            'user_payment' => 0,
            'fund_movement_id' => 0,
            'linked_id' => 0,
            'account_to' => 0,
            'splits' => is_array($row['splits'] ?? null) ? $row['splits'] : [],
        ]);
        ImportIdMapRepository::upsert($source, $tenant, $mapEntity, $extId, $localId, !empty($row['_ps']));
        return ['action' => 'created', 'external_id' => $extId, 'local_id' => $localId];
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $keys
     */
    private static function resolveRef(string $source, string $tenant, string $entity, array $row, array $keys): int
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }
            $raw = $row[$key];
            if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
                $n = (int)$raw;
                if ($n > 0 && (str_ends_with($key, '_id') && !str_contains($key, 'external'))) {
                    // Prefer treating bare local ids when key looks local.
                    if (in_array($key, ['client_id', 'staff_id', 'service_id', 'operator_id', 'good_id', 'id_user', 'id_operator', 'id_good'], true)) {
                        return $n;
                    }
                }
            }
            $ext = trim((string)$raw);
            if ($ext === '' || $ext === '0') {
                continue;
            }
            $local = ImportIdMapRepository::findLocalId($source, $tenant, $entity, $ext);
            if ($local !== null && $local > 0) {
                return $local;
            }
        }
        // Explicit external_* keys.
        foreach (['client_external_id', 'staff_external_id', 'service_external_id'] as $ek) {
            if ($entity === 'client' && $ek !== 'client_external_id') {
                continue;
            }
            if ($entity === 'staff' && $ek !== 'staff_external_id') {
                continue;
            }
            if ($entity === 'service' && $ek !== 'service_external_id') {
                continue;
            }
            $ext = trim((string)($row[$ek] ?? ''));
            if ($ext === '') {
                continue;
            }
            $local = ImportIdMapRepository::findLocalId($source, $tenant, $entity, $ext);
            if ($local !== null && $local > 0) {
                return $local;
            }
        }
        return 0;
    }

    private static function staffLogin(string $source, string $extId, string $phone, string $email): string
    {
        $prefix = preg_replace('/[^a-z0-9]+/', '', strtolower($source)) ?: 'imp';
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) >= 10) {
            return $prefix . $digits;
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $local = strtolower((string)strtok($email, '@'));
            $local = preg_replace('/[^a-z0-9._-]+/', '', $local) ?? '';
            if ($local !== '') {
                return $prefix . '_' . $local . '_' . $extId;
            }
        }
        return $prefix . 'staff_' . $extId;
    }

    private static function defaultStaffStatusId(): int
    {
        if (!Database::tableExists('base_admin_statuses')) {
            return 0;
        }
        $pdo = Database::pdo();
        if (Database::columnExists('base_admin_statuses', 'SUPERADMIN_ACCESS')) {
            $id = $pdo->query(
                "SELECT ID FROM base_admin_statuses
                 WHERE COALESCE(SUPERADMIN_ACCESS,0) = 0
                 ORDER BY ID ASC LIMIT 1"
            )->fetchColumn();
            return $id !== false ? (int)$id : 0;
        }
        $id = $pdo->query('SELECT ID FROM base_admin_statuses ORDER BY ID ASC LIMIT 1')->fetchColumn();
        return $id !== false ? (int)$id : 0;
    }

    private static function parseTs($raw): int
    {
        if ($raw === null || $raw === '' || $raw === false) {
            return 0;
        }
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            $n = (int)$raw;
            return $n > 1_000_000_000_000 ? (int)floor($n / 1000) : $n;
        }
        $s = trim((string)$raw);
        $ts = strtotime($s);
        return $ts !== false && $ts > 0 ? $ts : 0;
    }

    private static function nullableStr($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    /**
     * Incoming non-empty value wins; missing or empty key keeps the stored client field.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed>|null $existing
     */
    private static function incomingOrExisting(array $row, ?array $existing, string $key, bool $asDate = false): mixed
    {
        if (array_key_exists($key, $row)) {
            $incoming = $asDate ? self::nullableDate($row[$key]) : self::nullableStr($row[$key]);
            if ($incoming !== null) {
                return $incoming;
            }
        }
        return $existing[$key] ?? null;
    }

    private static function nullableDate($raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === '0000-00-00' || $raw === false) {
            return null;
        }
        $s = trim((string)$raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s, $m)) {
            return substr($m[0], 0, 10);
        }
        $ts = strtotime($s);
        if ($ts === false || $ts <= 0) {
            return null;
        }
        return date('Y-m-d', $ts);
    }

    /** @return array{ok:bool,batch_id:int,status:string,created:int,updated:int,skipped:int,errors:int,error:string} */
    private static function fail(int $batchId, string $error): array
    {
        return [
            'ok' => false,
            'batch_id' => $batchId,
            'status' => ImportBatchesRepository::STATUS_FAILED,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 1,
            'error' => $error,
        ];
    }

    private static function bootSoftDeps(): void
    {
        require_once base_path('modules/core/lib/UsersRepository.php');
        require_once base_path('modules/core/lib/StatusesRepository.php');
        if (Config::moduleEnabled('clients')) {
            require_once base_path('modules/clients/lib/ClientsRepository.php');
        }
        if (Config::moduleEnabled('catalog')) {
            require_once base_path('modules/catalog/lib/ProductsRepository.php');
            require_once base_path('modules/catalog/lib/CategoriesRepository.php');
        }
        if (Config::moduleEnabled('procedures')) {
            require_once base_path('modules/procedures/lib/ProceduresRepository.php');
        }
        if (Config::moduleEnabled('ledger')) {
            require_once base_path('modules/ledger/lib/LedgerMovesRepository.php');
            if (is_file(base_path('modules/ledger/lib/AccountMoveSplitsRepository.php'))) {
                require_once base_path('modules/ledger/lib/AccountMoveSplitsRepository.php');
            }
            if (is_file(base_path('modules/ledger/lib/LedgerReconciliationsRepository.php'))) {
                require_once base_path('modules/ledger/lib/LedgerReconciliationsRepository.php');
            }
        }
    }
}
