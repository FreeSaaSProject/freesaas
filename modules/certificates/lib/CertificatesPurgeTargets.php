<?php
declare(strict_types=1);

/**
 * Answer to EventBus `import.pseudo.purge.targets` (owner: module `import`): which tables of THIS module hold rows of
 * a client. The import hub runs the purge when an analytics-only (pseudonymized) instance returns to the identified
 * mode; this class only DECLARES the rows (table, WHERE over `clients_sql`, order), it never deletes anything.
 *
 * Keep it in step with the schema: a new table of this module that is keyed by a client MUST be added here.
 * `order`: children (< 50) before parents.
 */
final class CertificatesPurgeTargets
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onTargets($payload)
    {
        if (!is_array($payload) || !is_string($payload['clients_sql'] ?? null)) {
            return $payload;
        }
        $c = $payload['clients_sql'];
        $payload['targets'][] = [
            'table' => 'base_certificate_ledger',
            'where' => 'ID_CLIENT IN (' . $c . ') OR ID_CERT IN (SELECT ID FROM base_certificates WHERE ID_BUYER IN (' . $c . ') OR ID_HOLDER IN (' . $c . '))',
            'order' => 40,
        ];
        $payload['targets'][] = ['table' => 'base_certificates', 'where' => 'ID_BUYER IN (' . $c . ') OR ID_HOLDER IN (' . $c . ')', 'order' => 60];
        return $payload;
    }
}
