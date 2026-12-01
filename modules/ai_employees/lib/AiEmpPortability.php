<?php
declare(strict_types=1);

/**
 * Portable export of an employee: JSON bundle with persona, instructions, memories, own skills
 * (SKILL.md text), personal KB items and goals. Never includes runtime tokens, secrets, approvals
 * payloads or other employees' data. Used for backups, moving an employee to another instance,
 * and the verification acceptance flow.
 */
final class AiEmpPortability
{
    public const FORMAT = 'freesaas.ai_employee.v1';

    /** @param array<string,mixed> $emp @return array<string,mixed> */
    public static function bundle(array $emp): array
    {
        $id = (int)$emp['ID'];
        $skills = [];
        $st = Database::pdo()->prepare("SELECT * FROM base_ai_emp_skills WHERE EMPLOYEE_ID = ? AND STATUS = 'active' ORDER BY ID");
        $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $skills[] = ['slug' => (string)$row['SLUG'], 'version' => (int)$row['VERSION'], 'skill_md' => AiEmpSkills::toSkillMd($row)];
        }
        $memories = [];
        $st = Database::pdo()->prepare("SELECT ID, TITLE, BODY_MD, MEMORY_TYPE, TAGS_JSON, IMPORTANCE, CONFIDENCE, IS_LOCKED, VERSION
            FROM base_ai_emp_memories WHERE EMPLOYEE_ID = ? AND STATUS = 'active' ORDER BY ID");
        $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $memories[] = [
                'title' => (string)$row['TITLE'],
                'body_md' => (string)($row['BODY_MD'] ?? ''),
                'memory_type' => (string)$row['MEMORY_TYPE'],
                'tags' => AiEmpSupport::decode((string)($row['TAGS_JSON'] ?? '')),
                'importance' => (int)$row['IMPORTANCE'],
                'confidence' => (string)$row['CONFIDENCE'],
                'links' => AiEmpMemory::linksOf((int)$row['ID']),
                'locked' => (int)$row['IS_LOCKED'] === 1,
            ];
        }
        $kb = [];
        $st = Database::pdo()->prepare("SELECT CATEGORY, TITLE, TAGS_JSON, CONTENT_MD, EXTERNAL_URL FROM base_ai_emp_kb_items
            WHERE EMPLOYEE_ID = ? AND ENABLED = 1 ORDER BY ID");
        $st->execute([$id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $kb[] = [
                'category' => (string)$row['CATEGORY'],
                'title' => (string)$row['TITLE'],
                'tags' => AiEmpSupport::decode((string)($row['TAGS_JSON'] ?? '')),
                'content_md' => (string)($row['CONTENT_MD'] ?? ''),
                'external_url' => (string)$row['EXTERNAL_URL'],
            ];
        }
        $goals = [];
        foreach (AiEmpGoals::listAll($id) as $g) {
            $goals[] = [
                'title' => (string)$g['TITLE'],
                'description_md' => (string)($g['DESCRIPTION_MD'] ?? ''),
                'priority' => (int)$g['PRIORITY'],
                'metric_kind' => (string)$g['METRIC_KIND'],
                'metric_params' => AiEmpSupport::decode((string)($g['METRIC_PARAMS_JSON'] ?? '')),
                'target_value' => (float)$g['TARGET_VALUE'],
                'constraints_md' => (string)($g['CONSTRAINTS_MD'] ?? ''),
                'status' => (string)$g['STATUS'],
            ];
        }
        return [
            'format' => self::FORMAT,
            'exported_at' => AiEmpSupport::now(),
            'employee' => [
                'uid' => (string)$emp['UID'],
                'role_title' => (string)$emp['ROLE_TITLE'],
                'department' => (string)$emp['DEPARTMENT'],
                'timezone' => (string)$emp['TIMEZONE'],
                'locale' => (string)$emp['LOCALE'],
                'disclose_as_digital_specialist' => (int)$emp['DISCLOSE_AS_DIGITAL_SPECIALIST'] === 1,
            ],
            'persona' => ['version' => (int)$emp['PERSONA_VERSION'], 'persona_md' => (string)($emp['PERSONA_MD'] ?? '')],
            'instructions' => ['version' => (int)$emp['INSTRUCTIONS_VERSION'], 'instructions_md' => (string)($emp['INSTRUCTIONS_MD'] ?? '')],
            'skills' => $skills,
            'memories' => $memories,
            'kb_personal' => $kb,
            'goals' => $goals,
            'excluded' => ['runtime_tokens', 'secrets', 'approval_payloads', 'other_employees'],
        ];
    }

    /**
     * Import a bundle into a NEW employee card (identity comes from the target staff user).
     * Revisions are recorded as import; unknown fields are ignored.
     *
     * @param array<string,mixed> $bundle
     */
    public static function importInto(int $employeeId, array $bundle, int $actorUserId): array
    {
        if ((string)($bundle['format'] ?? '') !== self::FORMAT) {
            throw new AiEmpException('bundle_format_invalid', 400);
        }
        $src = AiEmpSupport::SOURCE_IMPORT;
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $persona = is_array($bundle['persona'] ?? null) ? $bundle['persona'] : [];
        $instr = is_array($bundle['instructions'] ?? null) ? $bundle['instructions'] : [];
        if (trim((string)($persona['persona_md'] ?? '')) !== '') {
            AiEmpPersona::updatePersona($emp, ['persona_md' => (string)$persona['persona_md'], 'note' => 'import'], $actorUserId, $src);
            $emp = AiEmpEmployees::find($employeeId) ?? $emp;
        }
        if (trim((string)($instr['instructions_md'] ?? '')) !== '') {
            AiEmpPersona::updateInstructions($emp, ['instructions_md' => (string)$instr['instructions_md'], 'note' => 'import'], $actorUserId);
        }
        $counts = ['memories' => 0, 'skills' => 0, 'kb' => 0, 'goals' => 0];
        foreach ((array)($bundle['memories'] ?? []) as $m) {
            if (is_array($m)) {
                AiEmpMemory::create($employeeId, $m, $actorUserId, $src);
                $counts['memories']++;
            }
        }
        foreach ((array)($bundle['skills'] ?? []) as $s) {
            if (is_array($s) && trim((string)($s['skill_md'] ?? '')) !== '') {
                AiEmpSkills::importSkillMd($employeeId, (string)$s['skill_md'], $actorUserId, $src);
                $counts['skills']++;
            }
        }
        foreach ((array)($bundle['kb_personal'] ?? []) as $k) {
            if (is_array($k)) {
                AiEmpKb::save($employeeId, $k, 'personal', $actorUserId, $src);
                $counts['kb']++;
            }
        }
        foreach ((array)($bundle['goals'] ?? []) as $g) {
            if (is_array($g)) {
                AiEmpGoals::save($employeeId, $g);
                $counts['goals']++;
            }
        }
        AiEmpJournal::add($employeeId, 'state_note', 'Bundle imported', json_encode($counts) ?: '', '', 0, $actorUserId);
        return $counts;
    }
}
