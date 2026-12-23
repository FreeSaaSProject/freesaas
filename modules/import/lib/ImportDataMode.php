<?php
declare(strict_types=1);

/**
 * Instance data mode of the import hub (`cfg/modules/import.ini` → `[import] data_mode`).
 *
 * - `identified` (default): imports land as they come — names, phones, passports in `base_clients`.
 * - `pseudonymized`: an ANALYTICS-ONLY instance. Everything that comes through `ImportApply` is minimised first
 *   (ImportMinimizer) and lands in the ordinary tables (`base_clients`, `base_procedures`, ledger moves, staff)
 *   as pseudonyms. Nothing here is usable as a CRM: names are `ps_<hex>`, phones are `ps:<key>:<hex>` tokens.
 *
 * The mode is the state of the database, not just a flag: entering requires no real clients, leaving requires
 * the pseudonymized rows to be purged (ImportPseudoExit). A client write that is not a pseudonym is refused by
 * the `clients.write.guard` hook while the mode is on.
 */
final class ImportDataMode
{
    public const IDENTIFIED = 'identified';
    public const PSEUDONYMIZED = 'pseudonymized';
    public const INI_SECTION = 'import';
    public const INI_KEY = 'data_mode';

    public static function mode(): string
    {
        $v = strtolower(trim((string)Config::get(self::INI_SECTION, self::INI_KEY, self::IDENTIFIED)));
        return $v === self::PSEUDONYMIZED ? self::PSEUDONYMIZED : self::IDENTIFIED;
    }

    public static function isPseudonymized(): bool
    {
        return self::mode() === self::PSEUDONYMIZED;
    }

    /** Staff names are pseudonymized unless the director opts out (`[import] keep_staff_names=1`). */
    public static function keepStaffNames(): bool
    {
        return (string)Config::get(self::INI_SECTION, 'keep_staff_names', '0') === '1';
    }

    public static function realClients(): int
    {
        if (!Database::tableExists('base_clients')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_clients WHERE tel NOT LIKE ?');
        $st->execute([self::like()]);
        return (int)$st->fetchColumn();
    }

    public static function pseudoClients(): int
    {
        if (!Database::tableExists('base_clients')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_clients WHERE tel LIKE ?');
        $st->execute([self::like()]);
        return (int)$st->fetchColumn();
    }

    /** SQL LIKE pattern of the pseudonymized `tel` marker. */
    public static function like(): string
    {
        return Pseudonymizer::PREFIX . '%';
    }

    /**
     * @return array{mode:string,key:array{present:bool,id:string,ids:list<string>},sealed:bool,secrets_enabled:bool,keep_staff_names:bool,real_clients:int,pseudo_clients:int}
     */
    public static function status(): array
    {
        $ring = Pseudonymizer::keyring();
        return [
            'mode' => self::mode(),
            'key' => [
                'present' => $ring['current'] !== '',
                'id' => $ring['current'],
                'ids' => array_keys($ring['keys']),
            ],
            'sealed' => Config::isSealed(self::INI_SECTION, 'pseudo_secret'),
            'secrets_enabled' => Secrets::enabled(),
            'keep_staff_names' => self::keepStaffNames(),
            'real_clients' => self::realClients(),
            'pseudo_clients' => self::pseudoClients(),
        ];
    }

    /**
     * @return array{ok:bool,mode:string,changed?:bool,error?:string,real_clients?:int,key_id?:string}
     */
    public static function enter(): array
    {
        if (self::isPseudonymized()) {
            return ['ok' => true, 'mode' => self::PSEUDONYMIZED, 'changed' => false, 'key_id' => Pseudonymizer::currentKeyId()];
        }
        $real = self::realClients();
        if ($real > 0) {
            return ['ok' => false, 'mode' => self::IDENTIFIED, 'error' => 'real_clients_present', 'real_clients' => $real];
        }
        $keyId = Pseudonymizer::ensureKey();
        Config::set(self::INI_SECTION, self::INI_KEY, self::PSEUDONYMIZED);
        self::announce(self::IDENTIFIED, self::PSEUDONYMIZED);
        return ['ok' => true, 'mode' => self::PSEUDONYMIZED, 'changed' => true, 'key_id' => $keyId];
    }

    /** Internal: ImportPseudoExit calls this only after the purge has verified a clean state. */
    public static function markIdentified(): void
    {
        $from = self::mode();
        Config::set(self::INI_SECTION, self::INI_KEY, self::IDENTIFIED);
        if ($from !== self::IDENTIFIED) {
            self::announce($from, self::IDENTIFIED);
        }
    }

    private static function announce(string $from, string $to): void
    {
        EventBus::emit('import.data_mode.changed', ['from' => $from, 'to' => $to]);
        EventBus::emit('security.event', [
            'type' => 'import.data_mode_changed',
            'severity' => 'alert',
            'data' => ['from' => $from, 'to' => $to],
        ]);
    }

    /**
     * EventBus `clients.write.guard`: while the instance is pseudonymized, a client write that does not carry a
     * pseudonym token in `tel` is refused. Listeners set `blocked` + `message`; ClientsRepository throws.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onClientWriteGuard($payload)
    {
        if (!is_array($payload) || !self::isPseudonymized()) {
            return $payload;
        }
        $tel = (string)(is_array($payload['data'] ?? null) ? ($payload['data']['tel'] ?? '') : '');
        if (Pseudonymizer::isToken($tel)) {
            return $payload;
        }
        $payload['blocked'] = 'pseudonymized_mode';
        $payload['message'] = t('import.mode.guard_blocked');
        EventBus::emit('security.event', [
            'type' => 'import.pseudo_write_blocked',
            'severity' => 'warn',
            'data' => ['op' => (string)($payload['op'] ?? ''), 'module' => self::callerModule()],
        ]);
        return $payload;
    }

    /** Module id of the first caller outside clients/import (metadata only, never data). */
    private static function callerModule(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            $file = str_replace('\\', '/', (string)($frame['file'] ?? ''));
            if (preg_match('#/modules/([a-z0-9_]+)/#', $file, $m) && !in_array($m[1], ['clients', 'import'], true)) {
                return $m[1];
            }
        }
        return '';
    }

    /** Blocked client writes in the last N days (needs the `security` module journal; 0 without it). */
    public static function blockedWrites(int $days = 7): int
    {
        if (!Database::tableExists('base_journal')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM base_journal WHERE `stream` = 'security' AND `type` = 'import.pseudo_write_blocked' AND created_at >= ?"
        );
        $st->execute([date('Y-m-d H:i:s', time() - max(1, $days) * 86400)]);
        return (int)$st->fetchColumn();
    }

    /** @return array<string,int> module id => blocked writes in the last N days */
    public static function blockedWritesByModule(int $days = 7): array
    {
        if (!Database::tableExists('base_journal') || !Database::tableExists('base_journal_detail')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT d.data_json FROM base_journal j
             INNER JOIN base_journal_detail d ON d.journal_id = j.id
             WHERE j.stream = 'security' AND j.type = 'import.pseudo_write_blocked' AND j.created_at >= ? LIMIT 2000"
        );
        $st->execute([date('Y-m-d H:i:s', time() - max(1, $days) * 86400)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $json) {
            $d = json_decode((string)$json, true);
            $m = is_array($d) ? (string)($d['module'] ?? '') : '';
            $m = $m !== '' ? $m : '?';
            $out[$m] = ($out[$m] ?? 0) + 1;
        }
        arsort($out);
        return $out;
    }
}
