<?php
declare(strict_types=1);

/** Comparative QA series: shared snapshot + USD budget across model sessions. */
final class AiEmpQaSeries
{
    /**
     * @param array<string,mixed> $opts title?, budget_usd?
     * @return array{series_id:int,client_id:int,budget_usd:float,snapshot:array<string,mixed>}
     */
    public static function create(int $employeeId, int $managerUserId, array $opts = []): array
    {
        AiEmpOps::requireManage();
        if (!Database::tableExists('base_ai_emp_qa_series')) {
            throw new AiEmpException('qa_series_schema_missing', 503);
        }
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $max = AiEmpConfig::seriesBudgetMaxUsd();
        $budget = isset($opts['budget_usd']) ? (float)$opts['budget_usd'] : AiEmpConfig::seriesBudgetDefaultUsd();
        if ($budget <= 0) {
            $budget = AiEmpConfig::seriesBudgetDefaultUsd();
        }
        if ($budget > $max + 0.000001) {
            throw new AiEmpException('budget_above_max', 400);
        }
        $clientId = self::ensureSeriesClient($employeeId);
        $snapshot = self::buildSnapshot($emp, $clientId);
        $now = AiEmpSupport::now();
        $title = AiEmpSupport::str(
            (string)($opts['title'] ?? ('QA series ' . gmdate('Y-m-d H:i', $now))),
            255
        );
        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_qa_series
             (EMPLOYEE_ID, MANAGER_USER_ID, CLIENT_ID, TITLE, STATUS, BUDGET_USD, SPENT_USD, RESERVED_USD,
              SNAPSHOT_JSON, CREATED_AT, FINISHED_AT)
             VALUES (?,?,?,?,?,?,0,0,?,?,0)'
        )->execute([
            $employeeId,
            $managerUserId,
            $clientId,
            $title,
            'open',
            round($budget, 6),
            AiEmpSupport::json($snapshot),
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        return [
            'series_id' => $id,
            'client_id' => $clientId,
            'budget_usd' => round($budget, 6),
            'snapshot' => $snapshot,
        ];
    }

    /** @return array<string,mixed> */
    public static function get(int $seriesId): array
    {
        AiEmpOps::requireManage();
        $row = self::find($seriesId);
        if ($row === null) {
            throw new AiEmpException('qa_series_not_found', 404);
        }
        $sessions = [];
        if (Database::tableExists('base_ai_emp_qa_sessions')) {
            $st = Database::pdo()->prepare(
                'SELECT ID, TITLE, STATUS, STARTED_AT, FINISHED_AT, META_JSON, SERIES_ID
                 FROM base_ai_emp_qa_sessions WHERE SERIES_ID = ? ORDER BY ID ASC'
            );
            $st->execute([$seriesId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $s) {
                $meta = AiEmpSupport::decode((string)($s['META_JSON'] ?? ''));
                $sessions[] = [
                    'session_id' => (int)$s['ID'],
                    'title' => (string)$s['TITLE'],
                    'status' => (string)$s['STATUS'],
                    'inference' => is_array($meta['inference'] ?? null) ? $meta['inference'] : [],
                    'spent_usd' => (float)($meta['spent_usd'] ?? 0),
                ];
            }
        }
        return [
            'series' => [
                'id' => (int)$row['ID'],
                'employee_id' => (int)$row['EMPLOYEE_ID'],
                'title' => (string)$row['TITLE'],
                'status' => (string)$row['STATUS'],
                'budget_usd' => (float)$row['BUDGET_USD'],
                'spent_usd' => (float)$row['SPENT_USD'],
                'reserved_usd' => (float)$row['RESERVED_USD'],
                'client_id' => (int)$row['CLIENT_ID'],
                'snapshot' => AiEmpSupport::decode((string)($row['SNAPSHOT_JSON'] ?? '')),
                'created_at' => (int)$row['CREATED_AT'],
                'finished_at' => (int)$row['FINISHED_AT'],
            ],
            'sessions' => $sessions,
        ];
    }

    /** @return array{ok:true} */
    public static function finish(int $seriesId): array
    {
        AiEmpOps::requireManage();
        $row = self::find($seriesId);
        if ($row === null) {
            throw new AiEmpException('qa_series_not_found', 404);
        }
        Database::pdo()->prepare(
            "UPDATE base_ai_emp_qa_series SET STATUS = 'finished', FINISHED_AT = ? WHERE ID = ?"
        )->execute([AiEmpSupport::now(), $seriesId]);
        return ['ok' => true];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $seriesId): ?array
    {
        if ($seriesId < 1 || !Database::tableExists('base_ai_emp_qa_series')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_qa_series WHERE ID = ? LIMIT 1');
        $st->execute([$seriesId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string,mixed> $emp
     * @return array<string,mixed>
     */
    private static function buildSnapshot(array $emp, int $clientId): array
    {
        $kbIds = [];
        if (Database::tableExists('base_ai_emp_kb_bindings')
            && Database::columnExists('base_ai_emp_kb_bindings', 'KB_ITEM_ID')) {
            $st = Database::pdo()->prepare(
                'SELECT KB_ITEM_ID FROM base_ai_emp_kb_bindings WHERE EMPLOYEE_ID = ? ORDER BY KB_ITEM_ID ASC'
            );
            $st->execute([(int)$emp['ID']]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $kid) {
                $kbIds[] = (int)$kid;
            }
        }
        return [
            'schema' => 1,
            'persona_version' => (int)($emp['PERSONA_VERSION'] ?? 0),
            'instructions_version' => (int)($emp['INSTRUCTIONS_VERSION'] ?? 0),
            'kb_ids' => $kbIds,
            'client_id' => $clientId,
            'skill_tip' => 'freesaas-knowledge',
            'frozen_at' => AiEmpSupport::now(),
        ];
    }

    private static function ensureSeriesClient(int $employeeId): int
    {
        // Reuse the same synthetic client helper as sessions (stable phone per employee).
        if (!class_exists(AiEmpQa::class, false)) {
            return 0;
        }
        // Reflect ensureSyntheticClient via create path: call public list + phone pattern.
        if (!class_exists(ClientsRepository::class, false) || !Database::tableExists('base_clients')) {
            return 0;
        }
        $phone = '7000' . str_pad((string)$employeeId, 7, '0', STR_PAD_LEFT);
        $phone = substr($phone, 0, 11);
        $existing = ClientsRepository::findByPhoneDigits($phone);
        if (is_array($existing)) {
            return (int)($existing['id'] ?? $existing['ID'] ?? 0);
        }
        try {
            return ClientsRepository::create([
                'name' => 'QA Synthetic #' . $employeeId,
                'tel' => $phone,
                'mail' => '',
                'password' => '',
                'birthday' => '',
                'gender' => 0,
                'enabled' => 1,
                'registered_at' => time(),
                'status_id' => 0,
                'staff_user_id' => 0,
                'surname' => 'QA',
                'pname' => 'Synthetic',
                'patronymic' => '',
                'passport_serie' => '',
                'passport_number' => '',
                'passport_issued_by' => '',
                'passport_issued_at' => '',
                'passport_birthday' => '',
                'address_passport' => '',
                'address_fact' => '',
                'subscribe' => 0,
                'notes' => 'ai_employees_qa_series employee=' . $employeeId,
            ]);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
