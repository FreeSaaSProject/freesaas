<?php
declare(strict_types=1);

/**
 * Persona (identity) and job instructions: versioned Markdown with revisions and rollback.
 * Also builds the fixed behaviour rules that every runtime receives with the persona.
 */
final class AiEmpPersona
{
    /**
     * Behaviour rules. Not configurable by the manager (except the disclosure branch,
     * which only controls proactive introduction, never the answer to a direct question).
     *
     * @return list<string>
     */
    public static function rules(bool $disclose): array
    {
        $rules = [
            t('ai_employees.rule.no_fabrication'),
            t('ai_employees.rule.direct_question'),
            t('ai_employees.rule.secrets'),
            t('ai_employees.rule.privileges'),
            t('ai_employees.rule.untrusted'),
            t('ai_employees.rule.approvals'),
            t('ai_employees.rule.no_duplicate_send'),
            t('ai_employees.rule.open_url'),
        ];
        $rules[] = $disclose
            ? t('ai_employees.rule.disclose_on')
            : t('ai_employees.rule.disclose_off');
        return $rules;
    }

    /** @return array{persona_md:string,version:int} */
    public static function getPersona(array $employeeRow): array
    {
        return [
            'persona_md' => (string)($employeeRow['PERSONA_MD'] ?? ''),
            'version' => (int)($employeeRow['PERSONA_VERSION'] ?? 1),
        ];
    }

    /** @return array{instructions_md:string,version:int} */
    public static function getInstructions(array $employeeRow): array
    {
        return [
            'instructions_md' => (string)($employeeRow['INSTRUCTIONS_MD'] ?? ''),
            'version' => (int)($employeeRow['INSTRUCTIONS_VERSION'] ?? 1),
        ];
    }

    /**
     * Update persona text (and optional params). Creates a revision; agents may only do it when
     * the manager allowed self-edit (ALLOW_SELF_PERSONA_EDIT).
     *
     * @param array<string,mixed> $row employee card
     */
    public static function updatePersona(array $row, array $data, int $actorUserId, string $source): int
    {
        if ($source === AiEmpSupport::SOURCE_AGENT && (int)$row['ALLOW_SELF_PERSONA_EDIT'] !== 1) {
            throw new AiEmpException('persona_self_edit_disabled', 403);
        }
        $md = AiEmpSupport::str($data['persona_md'] ?? '', 0);
        if ($md === '') {
            throw new AiEmpException('persona_md_required', 400);
        }
        AiEmpSecretGuard::assertClean([$md]);
        $version = (int)$row['PERSONA_VERSION'] + 1;
        $params = AiEmpSupport::decode((string)($row['PERSONA_PARAMS_JSON'] ?? ''));
        if (isset($data['persona_params']) && is_array($data['persona_params'])) {
            $params = array_merge($params, $data['persona_params']);
        }
        Database::pdo()->prepare(
            'UPDATE base_ai_employees SET PERSONA_MD = ?, PERSONA_VERSION = ?, PERSONA_PARAMS_JSON = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([$md, $version, AiEmpSupport::json($params), AiEmpSupport::now(), (int)$row['ID']]);
        AiEmpRevisions::record((int)$row['ID'], 'persona', 0, $version, $md, $params, $actorUserId, $source,
            AiEmpSupport::str($data['note'] ?? '', 255));
        return $version;
    }

    /** Disclosure toggle is manager-only and recorded as a persona revision. */
    public static function setDisclosure(array $row, bool $disclose, int $actorUserId): void
    {
        $now = AiEmpSupport::now();
        Database::pdo()->prepare('UPDATE base_ai_employees SET DISCLOSE_AS_DIGITAL_SPECIALIST = ?, UPDATED_AT = ? WHERE ID = ?')
            ->execute([$disclose ? 1 : 0, $now, (int)$row['ID']]);
        AiEmpRevisions::record((int)$row['ID'], 'persona', 0, (int)$row['PERSONA_VERSION'],
            (string)($row['PERSONA_MD'] ?? ''), ['disclose' => $disclose], $actorUserId,
            AiEmpSupport::SOURCE_MANAGER, 'disclose=' . ($disclose ? '1' : '0'));
    }

    public static function updateInstructions(array $row, array $data, int $actorUserId): int
    {
        $md = AiEmpSupport::str($data['instructions_md'] ?? '', 0);
        if ($md === '') {
            throw new AiEmpException('instructions_md_required', 400);
        }
        $version = (int)$row['INSTRUCTIONS_VERSION'] + 1;
        Database::pdo()->prepare(
            'UPDATE base_ai_employees SET INSTRUCTIONS_MD = ?, INSTRUCTIONS_VERSION = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([$md, $version, AiEmpSupport::now(), (int)$row['ID']]);
        AiEmpRevisions::record((int)$row['ID'], 'instructions', 0, $version, $md, [], $actorUserId,
            AiEmpSupport::SOURCE_MANAGER, AiEmpSupport::str($data['note'] ?? '', 255));
        return $version;
    }

    /**
     * Roll persona or instructions back to a stored revision as a NEW version (history is append-only).
     */
    public static function rollback(array $row, string $kind, int $toVersion, int $actorUserId): int
    {
        if (!in_array($kind, ['persona', 'instructions'], true)) {
            throw new AiEmpException('kind_invalid', 400);
        }
        $rev = AiEmpRevisions::find((int)$row['ID'], $kind, 0, $toVersion);
        if ($rev === null) {
            throw new AiEmpException('revision_not_found', 404);
        }
        $md = (string)($rev['SNAPSHOT_MD'] ?? '');
        if ($kind === 'persona') {
            $version = (int)$row['PERSONA_VERSION'] + 1;
            Database::pdo()->prepare('UPDATE base_ai_employees SET PERSONA_MD = ?, PERSONA_VERSION = ?, UPDATED_AT = ? WHERE ID = ?')
                ->execute([$md, $version, AiEmpSupport::now(), (int)$row['ID']]);
        } else {
            $version = (int)$row['INSTRUCTIONS_VERSION'] + 1;
            Database::pdo()->prepare('UPDATE base_ai_employees SET INSTRUCTIONS_MD = ?, INSTRUCTIONS_VERSION = ?, UPDATED_AT = ? WHERE ID = ?')
                ->execute([$md, $version, AiEmpSupport::now(), (int)$row['ID']]);
        }
        AiEmpRevisions::record((int)$row['ID'], $kind, 0, $version, $md, [], $actorUserId,
            AiEmpSupport::SOURCE_MANAGER, 'rollback to v' . $toVersion);
        return $version;
    }
}
