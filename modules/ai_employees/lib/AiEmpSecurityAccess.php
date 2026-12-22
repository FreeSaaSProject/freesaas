<?php
declare(strict_types=1);

/**
 * Answer to EventBus `security.access.collect` (owner: module `security`): which runtime tokens (`fsae_*`) of
 * digital employees are active. Metadata only — label, prefix, scope, dates; never the token or its hash.
 */
final class AiEmpSecurityAccess
{
    private const LIMIT = 100;

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onCollect($payload)
    {
        if (!is_array($payload) || !is_array($payload['sections'] ?? null) || !Database::tableExists('base_ai_emp_tokens')) {
            return $payload;
        }
        $st = Database::pdo()->prepare(
            'SELECT e.UID AS EMP_UID, u.name AS EMP_NAME, t.LABEL, t.TOKEN_PREFIX, t.SCOPES, t.LAST_USED_AT, t.EXPIRES_AT
             FROM base_ai_emp_tokens t
             JOIN base_ai_employees e ON e.ID = t.EMPLOYEE_ID
             LEFT JOIN base_users u ON u.id = e.USER_ID
             WHERE t.REVOKED_AT = 0 AND (t.EXPIRES_AT = 0 OR t.EXPIRES_AT > ?)
             ORDER BY t.ID DESC LIMIT ' . self::LIMIT
        );
        $st->execute([time()]);
        $fmt = static fn (int $ts): string => $ts > 0 ? date('Y-m-d H:i', $ts) : '—';
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $rows[] = [
                trim((string)$r['EMP_NAME']) !== '' ? (string)$r['EMP_NAME'] : (string)$r['EMP_UID'],
                (string)$r['LABEL'] . ' (' . (string)$r['TOKEN_PREFIX'] . '…)',
                (string)$r['SCOPES'],
                $fmt((int)$r['LAST_USED_AT']),
                (int)$r['EXPIRES_AT'] > 0 ? $fmt((int)$r['EXPIRES_AT']) : t('ai_employees.security_access.no_expiry'),
            ];
        }
        $payload['sections'][] = [
            'id' => 'ai_employees.tokens',
            'owner' => 'ai_employees',
            'title' => t('ai_employees.security_access.title', ['n' => (string)count($rows)]),
            'columns' => [t('ai_employees.security_access.col.employee'), t('ai_employees.security_access.col.token'), t('ai_employees.security_access.col.scope'), t('ai_employees.security_access.col.last_used'), t('ai_employees.security_access.col.expires')],
            'rows' => $rows,
            'note' => t('ai_employees.security_access.note'),
        ];

        return $payload;
    }
}
