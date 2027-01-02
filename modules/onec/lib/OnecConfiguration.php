<?php
declare(strict_types=1);

/**
 * Contract of a 1C configuration plugin (one plugin = one configuration family: MIS, accounting, …).
 * A plugin module only registers an implementation through `OnecConfigurations::register()` in its bootstrap
 * (or answers the EventBus hook `onec.configurations`); the hub owns the connection, the transport, the cursors,
 * the journal and the sink. See docs/agents/onec-plugin.md.
 *
 * `entities()` shape (entity id => definition):
 *
 *   'visit' => [
 *     'sink'    => 'procedure',                 // client|staff|service|procedure|cash_move|refund or an ImportExtensions entity
 *     'set'     => 'Document_Visit',            // OData entity set
 *     'key'     => 'Ref_Key',                   // source field holding the external id
 *     'cursor'  => ['type' => 'datetime', 'field' => 'Date'] | ['type' => 'full', 'refresh_hours' => 24],
 *     'default' => true,                        // enabled unless the connection says otherwise
 *     'ledger'  => null|'in'|'out'|'refund',    // cash sinks only
 *     'pseudo_only' => false,                   // true: only in the pseudonymized data mode
 *     'create_only' => false,                   // true: skip an external id that is already mapped
 *     'optional' => false,                      // true: an absent or refused set is skipped as `unavailable`
 *     'lookups' => [],                          // reference sets (OnecLookups), passed to map() as `_lookups`
 *     // also: identified_only, requires_module, filter, order, allowed_only, page_size, ensure_client
 *     'fields'  => [
 *        'phone' => ['src' => 'Phone', 'class' => 'personal', 'pseudo' => 'input'],
 *        // class:  public|internal|personal|health|financial
 *        // pseudo: keep  (not identifying; passes as is)
 *        //         input (needed only so the import hub can tokenise / generalise it; never stored as is)
 *        //         drop  (never requested in the pseudonymized data mode)
 *        // optional: 'default' => false (never requested), 'optin' => 'keep_staff_names'
 *        // src 'Part/Field' reads one column of a tabular section (map() gets a list, one value per line)
 *     ],
 *   ]
 *
 * A field that is not listed here is never requested from 1C and never read from a response.
 */
interface OnecConfiguration
{
    /** Stable id, `^[a-z0-9_]{2,32}$`. */
    public function id(): string;

    /** i18n key of the human name. */
    public function labelKey(): string;

    /** True while the field map has not been checked against a real database (`$metadata`, a sample, reports). */
    public function draft(): bool;

    /**
     * Does this look like the configuration? Receives the entity set names from `$metadata`.
     *
     * @param list<string> $entitySets
     */
    public function sniff(array $entitySets): bool;

    /** @return array<string,array<string,mixed>> */
    public function entities(): array;

    /**
     * Turn the projected record (canonical keys, allowlisted fields only) into a row for `ImportApply`.
     * Return null to skip the record. Must not add keys that carry identifying data.
     *
     * @param array<string,mixed> $fields canonical key => value, plus `external_id`
     * @return array<string,mixed>|null
     */
    public function map(string $entity, array $fields): ?array;

    /**
     * Synthetic records per entity set (the same code feeds tests, demo and acceptance before a real base is
     * available). Must contain fake data only.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public function fixtures(): array;
}
