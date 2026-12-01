<?php
declare(strict_types=1);

/**
 * Starter presets for digital employees (data files under presets/). A preset fills identity,
 * instructions, goals, corporate knowledge and skills. It is idempotent and never overwrites:
 * non-empty persona/instructions and existing goals/skills/KB titles are reported as skipped.
 * A preset never creates users, roles or flags: those stay a manager decision.
 */
final class AiEmpPresets
{
    private const DIR = __DIR__ . '/../presets';

    /** @return list<array{id:string,title:string,summary:string,required_permissions:list<string>,required_flags:list<string>}> */
    public static function list(): array
    {
        $out = [];
        foreach (glob(self::DIR . '/*.json') ?: [] as $file) {
            $p = self::read(basename($file, '.json'));
            if ($p === null) {
                continue;
            }
            $out[] = [
                'id' => (string)$p['id'],
                'title' => (string)($p['title'] ?? ''),
                'summary' => (string)($p['summary'] ?? ''),
                'required_permissions' => array_values((array)($p['required_permissions'] ?? [])),
                'required_flags' => array_values((array)($p['required_flags'] ?? [])),
            ];
        }
        return $out;
    }

    /** @return ?array<string,mixed> */
    public static function read(string $presetId): ?array
    {
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $presetId)) {
            return null;
        }
        $file = self::DIR . '/' . $presetId . '.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) && (string)($data['id'] ?? '') === $presetId ? $data : null;
    }

    /**
     * @return array<string,mixed> counts per section: applied|skipped
     */
    public static function apply(int $employeeId, string $presetId, int $actorUserId): array
    {
        $preset = self::read($presetId);
        if ($preset === null) {
            throw new AiEmpException('preset_not_found', 404);
        }
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $src = AiEmpSupport::SOURCE_MANAGER;
        $report = [];

        // Identity and instructions: fill only empty sections (no silent overwrite of manager text).
        $persona = trim((string)($preset['persona'] ?? ''));
        if ($persona !== '' && trim((string)($emp['PERSONA_MD'] ?? '')) === '') {
            AiEmpPersona::updatePersona($emp, ['persona_md' => $persona, 'note' => 'preset ' . $presetId], $actorUserId, $src);
            $report['persona'] = 'applied';
        } else {
            $report['persona'] = 'skipped';
        }
        $emp = AiEmpEmployees::find($employeeId) ?? $emp;
        $instr = trim((string)($preset['instructions'] ?? ''));
        if ($instr !== '' && trim((string)($emp['INSTRUCTIONS_MD'] ?? '')) === '') {
            AiEmpPersona::updateInstructions($emp, ['instructions_md' => $instr, 'note' => 'preset ' . $presetId], $actorUserId);
            $report['instructions'] = 'applied';
        } else {
            $report['instructions'] = 'skipped';
        }

        // Goals: by title.
        $existingGoals = array_map(static fn (array $g): string => (string)$g['TITLE'], AiEmpGoals::listAll($employeeId));
        $g = ['applied' => 0, 'skipped' => 0];
        foreach ((array)($preset['goals'] ?? []) as $goal) {
            if (!is_array($goal) || in_array((string)($goal['title'] ?? ''), $existingGoals, true)) {
                $g['skipped']++;
                continue;
            }
            AiEmpGoals::save($employeeId, $goal);
            $g['applied']++;
        }
        $report['goals'] = $g;

        // Corporate KB: create by title if absent, then bind to this employee.
        $corporate = AiEmpKb::listScope('corporate', 0, 500);
        $kb = ['applied' => 0, 'skipped' => 0];
        foreach ((array)($preset['kb_corporate'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kbId = 0;
            foreach ($corporate as $row) {
                if ((string)$row['TITLE'] === (string)($item['title'] ?? '')) {
                    $kbId = (int)$row['ID'];
                    break;
                }
            }
            if ($kbId === 0) {
                $saved = AiEmpKb::save(0, $item, 'corporate', $actorUserId, $src);
                $kbId = (int)($saved['id'] ?? 0);
                $kb['applied']++;
            } else {
                $kb['skipped']++;
            }
            if ($kbId > 0) {
                AiEmpKb::setBinding($kbId, $employeeId, true);
            }
        }
        $report['kb_corporate'] = $kb;

        // Skills: by slug.
        $sk = ['applied' => 0, 'skipped' => 0];
        foreach ((array)($preset['skills'] ?? []) as $skill) {
            if (!is_array($skill)) {
                continue;
            }
            $slug = AiEmpSkills::slugify((string)($skill['name'] ?? ''));
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_ai_emp_skills WHERE EMPLOYEE_ID = ? AND SLUG = ?');
            $st->execute([$employeeId, $slug]);
            if ((int)$st->fetchColumn() > 0) {
                $sk['skipped']++;
                continue;
            }
            AiEmpSkills::create($employeeId, [
                'slug' => $slug,
                'title' => (string)($skill['title'] ?? $skill['name'] ?? ''),
                'description' => (string)($skill['description'] ?? ''),
                'applies_when' => (string)($skill['applies_when'] ?? ''),
                'body_md' => (string)($skill['body'] ?? ''),
            ], $actorUserId, $src);
            $sk['applied']++;
        }
        $report['skills'] = $sk;

        AiEmpJournal::add($employeeId, 'state_note', 'Preset applied: ' . $presetId, AiEmpSupport::json($report), '', 0, $actorUserId);
        return ['preset' => $presetId, 'report' => $report];
    }
}
