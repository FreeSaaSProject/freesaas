<?php
declare(strict_types=1);

/**
 * Data-mode operations shared by the settings page, the CLI (`import mode …`) and the HTTP twin `/agent/import/mode*`.
 * One code path: nothing here is UI-specific.
 */
final class ImportModeOps
{
    /** @return array<string,mixed> */
    public static function status(): array
    {
        $out = ['ok' => true] + ImportDataMode::status();
        $out['blocked_writes_7d'] = ImportDataMode::blockedWrites(7);
        $out['blocked_by_module'] = ImportDataMode::blockedWritesByModule(7);
        if (ImportDataMode::isPseudonymized()) {
            $out['exit_plan'] = ImportPseudoExit::plan();
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function enter(): array
    {
        $r = ImportDataMode::enter();
        if (empty($r['ok'])) {
            $r['http'] = 409;
            $r['message'] = t('import.mode.enter_blocked', ['n' => (string)(int)($r['real_clients'] ?? 0)]);
        }
        return $r;
    }

    /**
     * Blocking purge + flip (CLI / HTTP twin). The UI uses the LongJob `import.pseudo_exit` instead.
     *
     * @param array<string,mixed> $in `confirm` must be the string `purge`
     * @return array<string,mixed>
     */
    public static function leave(array $in): array
    {
        if (!ImportDataMode::isPseudonymized()) {
            return ['ok' => true, 'mode' => ImportDataMode::mode(), 'changed' => false];
        }
        if ((string)($in['confirm'] ?? '') !== 'purge') {
            return ['ok' => false, 'error' => 'confirm=purge required', 'http' => 400, 'plan' => ImportPseudoExit::plan()];
        }
        $r = ImportPseudoExit::runToEnd(60.0);
        if (empty($r['ok'])) {
            $r['http'] = 409;
            return $r;
        }
        return ['ok' => true, 'mode' => ImportDataMode::mode(), 'changed' => true, 'purged' => $r['purged']];
    }

    /** @return array<string,mixed> */
    public static function rotateKey(): array
    {
        if (!ImportDataMode::isPseudonymized() && !Pseudonymizer::hasKey()) {
            return ['ok' => false, 'error' => 'no key yet: enter the pseudonymized mode first', 'http' => 409];
        }
        $id = Pseudonymizer::rotate();
        EventBus::emit('security.event', ['type' => 'import.pseudo_key_rotated', 'severity' => 'warn', 'data' => ['key_id' => $id]]);
        return ['ok' => true, 'key_id' => $id, 'key_ids' => Pseudonymizer::keyIds()];
    }

    /**
     * @param array<string,mixed> $in keep_staff_names (0|1), purge_extra_tables (table:column,…)
     * @return array<string,mixed>
     */
    public static function saveSettings(array $in): array
    {
        if (array_key_exists('keep_staff_names', $in)) {
            Config::set('import', 'keep_staff_names', !empty($in['keep_staff_names']) && (string)$in['keep_staff_names'] !== '0' ? '1' : '0');
        }
        if (array_key_exists('purge_extra_tables', $in)) {
            $clean = [];
            foreach (explode(',', (string)$in['purge_extra_tables']) as $pair) {
                $bits = explode(':', trim($pair));
                if (count($bits) === 2 && preg_match('/^base_[a-z0-9_]+$/', $bits[0]) && preg_match('/^[A-Za-z0-9_]+$/', $bits[1])) {
                    $clean[] = $bits[0] . ':' . $bits[1];
                }
            }
            Config::set('import', 'purge_extra_tables', implode(',', $clean));
        }
        return ['ok' => true, 'keep_staff_names' => ImportDataMode::keepStaffNames(), 'purge_extra_tables' => implode(',', array_map(static fn (array $p): string => $p[0] . ':' . $p[1], ImportPseudoExit::extraTables()))];
    }
}
