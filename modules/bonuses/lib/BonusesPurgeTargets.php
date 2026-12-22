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
final class BonusesPurgeTargets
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
        $clients = $payload['clients_sql'];
        $payload['targets'][] = ['table' => 'base_event_bonus', 'where' => 'ID_EVENT IN (SELECT ID FROM base_events WHERE ID_USER IN (' . $clients . '))', 'order' => 40];
        $payload['targets'][] = ['table' => 'base_bonus_moves', 'where' => 'client_id IN (' . $clients . ')', 'order' => 60];
        return $payload;
    }
}
