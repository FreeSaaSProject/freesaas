#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Pseudonymized data mode of the import hub (analytics-only instance), end to end on synthetic data:
 * - Pseudonymizer: keyed, deterministic, domain-separated tokens; the keyring survives a rotation (old rows stay findable);
 * - ImportMinimizer: allowlist + denylist, nothing identifying survives;
 * - ImportApply in the mode: rows land in the STANDARD tables (base_clients / base_procedures / ledger / users) as
 *   pseudonyms; a scanner searches every table the import touched for the synthetic names, phones, e-mails, passports,
 *   free text and raw external ids and must find nothing; the same person from two records is one client; re-import
 *   is idempotent; `keep_staff_names` is the only opt-in;
 * - the `clients.write.guard` hook refuses a client write that is not a pseudonym (and says nothing in identified mode);
 * - leaving the mode: an undeclared client-keyed table blocks the exit, the director's `purge_extra_tables` fixes it,
 *   the purge removes only what the mode created (row counts of every touched table return to the baseline), a table
 *   holding only garbage is TRUNCATEd (auto-increment reset), services are kept, the mode flips only after the purge.
 * Uses a temp config (mode / key / flags never touch cfg/modules/import.ini) and rows it removes itself.
 * Skipped when the host has no clients/procedures tables.
 *
 * Exit: 0 ok, 1 fail
 */
if (!is_dir(dirname(__DIR__) . '/modules/import')) {
    echo "SKIP modules/import is not on disk\n";
    exit(0);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

$root = dirname(__DIR__);
if (!class_exists('ClientsRepository', false) || !Database::tableExists('base_clients') || !Database::tableExists('base_procedures')) {
    echo "SKIP clients/procedures are not available\n";
    exit(0);
}
foreach ([
    'ImportIdMapRepository', 'ImportBatchesRepository', 'ImportMappingCacheRepository', 'ImportPhone', 'Pseudonymizer',
    'ImportDataMode', 'ImportMinimizer', 'ImportPseudoExit', 'ImportModeOps', 'ImportApply',
] as $lib) {
    require_once $root . '/modules/import/lib/' . $lib . '.php';
}
if (!ImportBatchesRepository::tableReady() || !ImportIdMapRepository::tableReady() || !Database::columnExists('base_import_id_map', 'PSEUDO')) {
    echo "SKIP import tables are not migrated\n";
    exit(0);
}
if (!ModuleManager::isEnabled('import')) {
    EventBus::on('clients.write.guard', [ImportDataMode::class, 'onClientWriteGuard']);
}

$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-pseudo-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0700, true);
copy($realCfg, $tmp . '/config.ini');
foreach (glob(dirname($realCfg) . '/modules/*.ini') ?: [] as $f) {
    if (basename($f) !== 'import.ini') {
        copy($f, $tmp . '/modules/' . basename($f));
    }
}
@copy(dirname($realCfg) . '/secret.key', $tmp . '/secret.key');
$pdo = Database::pdo();
Config::load($tmp . '/config.ini');

$source = 'zzpseudo';
$tenant = 'zz';
$zzTable = 'base_zz_pseudo_x';
$tables = ['base_clients', 'base_procedures', 'base_account_moves', 'base_users', 'base_import_id_map', 'base_import_batches', 'base_import_batch_items'];
$count = static fn (string $t): int => Database::tableExists($t) ? (int)$pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn() : 0;
$baseline = [];
foreach ($tables as $t) {
    $baseline[$t] = $count($t);
}
$baselineClients = ImportDataMode::pseudoClients();
$serviceLocal = 0;

try {
    // --- Pseudonymizer --------------------------------------------------------------------------------
    $assert(!Pseudonymizer::hasKey(), 'no key before the mode is used');
    $k1 = Pseudonymizer::ensureKey();
    $assert(Pseudonymizer::hasKey() && Pseudonymizer::keyIds() === [$k1], 'ensureKey creates the first key (ring: ' . implode(',', Pseudonymizer::keyIds()) . '; first: ' . $k1 . ')');
    $t1 = Pseudonymizer::token('patient_phone', '79990001122');
    $assert(Pseudonymizer::isToken($t1) && str_starts_with($t1, 'ps:' . $k1 . ':'), 'token has the ps:<key id>:<hex> shape');
    $assert($t1 === Pseudonymizer::token('patient_phone', '79990001122'), 'token is deterministic');
    $assert($t1 !== Pseudonymizer::token('patient_ext', '79990001122'), 'domains are separated (same value, different role)');
    $assert($t1 !== Pseudonymizer::token('patient_phone', '79990001123'), 'a different value gives a different token');
    $assert(!str_contains($t1, '79990001122') && strlen($t1) === 3 + 8 + 1 + 32, 'token carries no part of the value; 128 bits');
    $assert(!Pseudonymizer::isToken('ps:zz') && !Pseudonymizer::isToken('+79990001122') && !Pseudonymizer::isToken(''), 'isToken rejects non-tokens');
    $assert(Pseudonymizer::normalize('patient_phone', '+7 (999) 000-11-22') === Pseudonymizer::normalize('patient_phone', '89990001122'), 'phone formats normalise to the same value');

    // --- Minimizer (unit) -----------------------------------------------------------------------------
    $mc = ImportMinimizer::row('client', [
        'external_id' => 'ZZEXTCLI1', 'name' => 'Zzfam', 'surname' => 'Zzfam', 'phone' => '+7 999 000 11 22', 'email' => 'zz.person@example.invalid',
        'passport' => '9999 888777', 'notes' => 'ZZNOTE', 'address' => 'Zz street', 'birthday' => '1985-06-15', 'gender' => 1,
        'zz_unknown_field' => 'must be dropped',
    ], $source, $tenant);
    $assert(($mc['_ps'] ?? 0) === 1 && $mc['birthday'] === '1985-01-01' && (int)$mc['gender'] === 1, 'minimizer: client is flagged, birthday generalised to the year, gender kept');
    $mcJson = (string)json_encode($mc);
    $assert(!preg_match('/zzfam|9990001122|zz\.person|888777|zznote|zz street|zz_unknown|ZZEXTCLI1/i', $mcJson), 'minimizer: no name/phone/email/passport/note/address/unknown key/raw external id in the client row');
    $assert(Pseudonymizer::isToken((string)$mc['external_id']) && Pseudonymizer::isToken((string)$mc['tel_token']), 'minimizer: external id and phone become tokens');
    $mp = ImportMinimizer::row('procedure', ['external_id' => 'P1', 'client_id' => 'ZZEXTCLI1', 'staff_id' => 'ZZEXTSTAFF1', 'service_external_id' => 'ZZEXTSVC1', 'notice' => 'ZZNOTE', 'dtstart' => 1700000000, 'summ' => 10, 'onec_bracelet' => 'ZZBRACE'], $source, $tenant);
    $assert(!isset($mp['client_id']) && !isset($mp['staff_id']) && !isset($mp['notice']) && !isset($mp['onec_bracelet']), 'minimizer: raw client/staff references, notice and bracelet are dropped');
    $assert(Pseudonymizer::isToken((string)$mp['client_external_id']) && ($mp['service_external_id'] ?? '') === 'ZZEXTSVC1', 'minimizer: client/staff references are tokens, the service reference stays plain');
    $err = ImportMinimizer::redactError(new RuntimeException("Duplicate entry '+79990001122' for key"));
    $assert($err === 'exception:RuntimeException' && !str_contains($err, '7999'), 'redacted error is the class name only');

    // --- the guard ------------------------------------------------------------------------------------
    $assert(ImportDataMode::mode() === ImportDataMode::IDENTIFIED, 'default mode is identified');
    $g = ImportDataMode::onClientWriteGuard(['op' => 'create', 'data' => ['tel' => '+79990000000']]);
    $assert(empty($g['blocked']), 'guard: silent in identified mode');
    $realId = (int)$pdo->query("SELECT id FROM base_clients WHERE tel NOT LIKE 'ps:%' LIMIT 1")->fetchColumn();
    $real = ImportDataMode::realClients();
    $enter = ImportDataMode::enter();
    if ($real > 0) {
        $assert($enter['ok'] === false && ($enter['error'] ?? '') === 'real_clients_present' && ImportDataMode::mode() === ImportDataMode::IDENTIFIED, 'enter is refused while real clients exist (the mode is the state of the database)');
        Config::set('import', 'data_mode', 'pseudonymized'); // pretend the instance started empty
    } else {
        $assert($enter['ok'] === true && ImportDataMode::isPseudonymized(), 'enter succeeds on a database without real clients');
    }
    $assert(ImportDataMode::isPseudonymized(), 'the mode is on for the rest of the checks');
    $g = ImportDataMode::onClientWriteGuard(['op' => 'create', 'data' => ['tel' => '+79990000000']]);
    $assert(($g['blocked'] ?? '') === 'pseudonymized_mode' && ($g['message'] ?? '') !== '', 'guard: a real phone is refused in the mode');
    $g = ImportDataMode::onClientWriteGuard(['op' => 'create', 'data' => ['tel' => $t1]]);
    $assert(empty($g['blocked']), 'guard: a pseudonym token is allowed');
    $threw = false;
    if ($realId > 0) {
        try {
            ClientsRepository::update($realId, ['name' => 'x', 'tel' => '+79990000000']);
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $assert($threw, 'ClientsRepository::update refuses a direct write (hook-driven, clients knows nothing about import)');
    }
    $threw = false;
    try {
        ClientsRepository::create(['name' => 'Zzfam', 'tel' => '+79990000000']);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    $assert($threw && $count('base_clients') === $baseline['base_clients'], 'ClientsRepository::create refuses a direct write; no row appeared');

    // Staff minimisation (unit): generated name and login, nothing from the row; keep_staff_names is the one opt-in.
    $ms = ImportMinimizer::row('staff', ['external_id' => 'ZZEXTSTAFF1', 'name' => 'Zz Doctor Name', 'phone' => '+79990003344', 'email' => 'doc@example.invalid'], $source, $tenant);
    $assert(str_starts_with((string)$ms['name'], 'Specialist ') && str_starts_with((string)$ms['login'], 'ps_') && !preg_match('/zz doctor|9990003344|doc@example|ZZEXTSTAFF/i', (string)json_encode($ms)), 'minimizer: staff gets a generated name and login, no phone/e-mail/raw id');
    Config::set('import', 'keep_staff_names', '1');
    $msk = ImportMinimizer::row('staff', ['external_id' => 'ZZEXTSTAFF1', 'name' => 'Zz Doctor Name', 'phone' => '+79990003344'], $source, $tenant);
    Config::set('import', 'keep_staff_names', '0');
    $assert($msk['name'] === 'Zz Doctor Name' && !str_contains((string)json_encode($msk), '9990003344'), 'minimizer: keep_staff_names=1 keeps the name only; the phone is still dropped');

    // --- apply in the mode ----------------------------------------------------------------------------
    $now = time() - 86400;
    $payload = static fn (string $batch, array $extra = []): array => $extra + [
        'source' => $source, 'tenant' => $tenant, 'external_batch_id' => $batch, 'user_id' => 0,
        'clients' => [
            ['external_id' => 'ZZEXTCLI1', 'name' => 'Zzfam Zzimya Zzotch', 'surname' => 'Zzfam', 'phone' => '+7 (999) 000-11-22', 'email' => 'zz.person@example.invalid',
                'birthday' => '1985-06-15', 'gender' => 1, 'passport' => '9999 888777', 'notes' => 'ZZNOTE secret text', 'address' => 'Zz street 1'],
            ['external_id' => 'ZZEXTCLI2', 'name' => 'Zzfam Zzimya', 'phone' => '89990001122'],
            ['external_id' => 'ZZEXTCLI3', 'name' => 'Zzother Person'],
        ],
        'staff' => [['external_id' => 'ZZEXTSTAFF1', 'name' => 'Zz Doctor Name', 'phone' => '+79990003344', 'email' => 'doc@example.invalid']],
        'services' => [['external_id' => 'ZZEXTSVC1', 'name' => 'ZZ Pseudo Service', 'price' => 100]],
        'procedures' => [['external_id' => 'ZZEXTPROC1', 'client_id' => 'ZZEXTCLI1', 'staff_id' => 'ZZEXTSTAFF1', 'service_external_id' => 'ZZEXTSVC1', 'dtstart' => $now, 'summ' => 100, 'notice' => 'ZZNOTE Zzfam']],
    ];
    $moveOk = Config::moduleEnabled('ledger') && class_exists('LedgerMovesRepository', false) && Database::tableExists('base_accounts');
    $acct = $moveOk ? (int)$pdo->query('SELECT id FROM base_accounts ORDER BY id LIMIT 1')->fetchColumn() : 0;
    $mtype = $moveOk && class_exists('AccountMoveTypesRepository', false) ? AccountMoveTypesRepository::firstReportLeafId() : 0;
    $withMove = [];
    if ($acct > 0 && $mtype > 0) {
        $withMove = ['cash_moves' => [['external_id' => 'ZZEXTCASH1', 'account_id' => $acct, 'type_id' => $mtype, 'summ' => 100, 'dt' => $now, 'descr' => 'ZZNOTE Zzfam paid']]];
    }
    $r1 = ImportApply::apply($payload('zz-b1', $withMove));
    $assert(($r1['status'] ?? '') === 'applied' && (int)$r1['errors'] === 0, 'apply in the mode succeeds without errors (' . json_encode(array_map(static fn (array $i): string => (string)($i['error'] ?? ''), array_filter($r1['items'] ?? [], static fn (array $i): bool => ($i['error'] ?? '') !== ''))) . ')');
    $clientsNow = ImportDataMode::pseudoClients() - $baselineClients;
    $assert($clientsNow === 2, 'one person from two records is one client (3 source rows -> 2 clients, got ' . $clientsNow . ')');
    $assert(ImportDataMode::realClients() === $real, 'no real client appeared');

    // Scanner: everything the import wrote, across every table it touches.
    $batchIds = array_map('intval', $pdo->query('SELECT ID FROM base_import_batches WHERE PSEUDO = 1')->fetchAll(PDO::FETCH_COLUMN));
    $dump = static function (string $sql) use ($pdo): string {
        return (string)json_encode($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    };
    $mapRows = $pdo->query('SELECT ENTITY, LOCAL_ID FROM base_import_id_map WHERE PSEUDO = 1')->fetchAll(PDO::FETCH_ASSOC);
    $ids = static function (string $entity) use ($mapRows): array {
        return array_map('intval', array_column(array_filter($mapRows, static fn (array $r): bool => $r['ENTITY'] === $entity), 'LOCAL_ID'));
    };
    $assert($ids('procedure') !== [], 'the visit landed in the standard base_procedures');
    $assert($withMove === [] || $ids('cash_move') !== [], 'the payment landed in the standard ledger (base_account_moves)');
    $all = $dump("SELECT * FROM base_clients WHERE tel LIKE 'ps:%'")
        . $dump('SELECT * FROM base_import_id_map WHERE PSEUDO = 1')
        . ($batchIds !== [] ? $dump('SELECT * FROM base_import_batches WHERE ID IN (' . implode(',', $batchIds) . ')') . $dump('SELECT * FROM base_import_batch_items WHERE ID_BATCH IN (' . implode(',', $batchIds) . ')') : '')
        . ($ids('staff') !== [] ? $dump('SELECT * FROM base_users WHERE id IN (' . implode(',', $ids('staff')) . ')') : '')
        . ($ids('procedure') !== [] ? $dump('SELECT * FROM base_procedures WHERE ID IN (' . implode(',', $ids('procedure')) . ')') : '')
        . ($ids('cash_move') !== [] ? $dump('SELECT * FROM base_account_moves WHERE ID IN (' . implode(',', $ids('cash_move')) . ')') : '')
        . (string)json_encode($r1);
    $needles = ['Zzfam', 'Zzimya', 'Zzotch', 'Zzother', '9990001122', '999 000', '999) 000', 'zz.person', '888777', 'ZZNOTE', 'Zz street', 'Zz Doctor', '9990003344', 'doc@example', 'ZZEXTCLI', 'ZZEXTSTAFF', 'ZZEXTPROC', 'ZZEXTCASH'];
    $hits = [];
    foreach ($needles as $n) {
        if (stripos($all, $n) !== false) {
            $hits[] = $n;
        }
    }
    $assert($hits === [], 'scanner: nothing identifying in clients / id map / import journal / staff / procedures / ledger / the apply result' . ($hits ? ' (found: ' . implode(', ', $hits) . ')' : ''));
    $assert(stripos($all, 'ZZEXTSVC1') !== false, 'services keep their plain external id (catalogue data, not personal)');

    $c = $pdo->query("SELECT * FROM base_clients WHERE tel LIKE 'ps:%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert(Pseudonymizer::isToken((string)($c['tel'] ?? '')) && str_starts_with((string)($c['name'] ?? ''), 'ps_') && (string)($c['mail'] ?? '') === '' && (int)($c['subscribe'] ?? 1) === 0, 'client row: ps: token in tel, ps_<hex> name, empty mail, no subscription');
    $withBirth = $pdo->query("SELECT birthday FROM base_clients WHERE tel = " . $pdo->quote(Pseudonymizer::token('patient_phone', Pseudonymizer::normalize('patient_phone', '+79990001122'))))->fetchColumn();
    $assert((string)$withBirth === '1985-01-01', 'birthday is generalised to the year');
    $sid = $ids('staff')[0] ?? 0;
    $staff = $sid > 0 ? ($pdo->query('SELECT * FROM base_users WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC) ?: []) : [];
    $assert($sid > 0 && str_starts_with((string)($staff['name'] ?? ''), 'Specialist ') && str_starts_with((string)($staff['login'] ?? ''), 'ps_') && (string)($staff['tel'] ?? '') === '' && (string)($staff['mail'] ?? '') === '', 'staff: generated name and login, no phone/e-mail');
    $svcRow = $pdo->query("SELECT LOCAL_ID, PSEUDO FROM base_import_id_map WHERE SOURCE = " . $pdo->quote($source) . " AND ENTITY = 'service'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $serviceLocal = (int)($svcRow['LOCAL_ID'] ?? 0);
    $assert($serviceLocal > 0 && (int)$svcRow['PSEUDO'] === 0, 'services are not flagged as pseudonymized (they survive the exit)');

    // Idempotent re-import: no new rows.
    $before = [$count('base_clients'), $count('base_procedures'), $count('base_users')];
    $r2 = ImportApply::apply($payload('zz-b2', $withMove));
    $after = [$count('base_clients'), $count('base_procedures'), $count('base_users')];
    $assert($before === $after, 'a second batch with the same source rows creates no clients / procedures / staff');

    // keep_staff_names is the only opt-in
    Config::set('import', 'keep_staff_names', '1');
    ImportApply::apply(['source' => $source, 'tenant' => $tenant, 'external_batch_id' => 'zz-b3', 'user_id' => 0, 'staff' => [['external_id' => 'ZZEXTSTAFF2', 'name' => 'Zz Keep Name', 'phone' => '+79990005566']]]);
    $keep = $pdo->query("SELECT name, tel FROM base_users WHERE name = 'Zz Keep Name'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert(($keep['name'] ?? '') === 'Zz Keep Name' && (string)($keep['tel'] ?? 'x') === '', 'keep_staff_names=1 keeps the name; the phone is still never imported');
    Config::set('import', 'keep_staff_names', '0');

    // --- key rotation ---------------------------------------------------------------------------------
    $beforeClients = $count('base_clients');
    $k2 = Pseudonymizer::rotate();
    $assert($k2 !== $k1 && count(Pseudonymizer::keyIds()) === 2 && Pseudonymizer::currentKeyId() === $k2, 'rotation adds a key and makes it current');
    $assert(count(Pseudonymizer::allTokens('patient_phone', '79990001122')) === 2 && Pseudonymizer::token('patient_phone', '79990001122') !== $t1, 'new tokens use the new key; lookups try both');
    ImportApply::apply(['source' => 'zzpseudo2', 'tenant' => $tenant, 'external_batch_id' => 'zz-b4', 'user_id' => 0, 'clients' => [['external_id' => 'OTHER-1', 'phone' => '+79990001122']]]);
    $assert($count('base_clients') === $beforeClients, 'after rotation the same phone still finds the old client (no duplicate)');

    // --- the exit plan and the blockers ---------------------------------------------------------------
    $pdo->exec("DROP TABLE IF EXISTS `{$zzTable}`");
    $pdo->exec("CREATE TABLE `{$zzTable}` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, client_id INT UNSIGNED NOT NULL) ENGINE=InnoDB");
    $pseudoClientId = (int)$pdo->query("SELECT id FROM base_clients WHERE tel LIKE 'ps:%' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO `{$zzTable}` (client_id) VALUES (?)")->execute([$pseudoClientId]);
    $plan = ImportPseudoExit::plan();
    $planTables = array_column($plan['tables'], 'method', 'table');
    $assert(isset($planTables['base_clients'], $planTables['base_procedures'], $planTables['base_import_id_map']), 'plan lists the tables the mode filled');
    $assert($plan['can_exit'] === false && $plan['unregistered'] !== [] && str_contains(implode(',', $plan['blockers']), $zzTable), 'an undeclared client-keyed table blocks the exit (fail closed)');
    $run = ImportModeOps::leave(['confirm' => '']);
    $assert($run['ok'] === false && ImportDataMode::isPseudonymized(), 'leave without confirm=purge does nothing');
    $run = ImportModeOps::leave(['confirm' => 'purge']);
    $assert($run['ok'] === false && ImportDataMode::isPseudonymized() && ImportDataMode::pseudoClients() > $baselineClients, 'the blocked exit changes nothing (data kept, mode kept)');
    $assert(($run['error'] ?? '') === 'unregistered_client_tables', 'the blocked exit reports the reason');
    ImportModeOps::saveSettings(['purge_extra_tables' => $zzTable . ':client_id;DROP TABLE x,evil']);
    $assert(implode(',', array_map(static fn (array $p): string => $p[0] . ':' . $p[1], ImportPseudoExit::extraTables())) === '', 'purge_extra_tables ignores malformed entries');
    ImportModeOps::saveSettings(['purge_extra_tables' => $zzTable . ':client_id']);
    $assert(ImportPseudoExit::plan()['can_exit'] === true, 'declaring the table in purge_extra_tables clears the blocker');

    // --- leave ----------------------------------------------------------------------------------------
    $run = ImportModeOps::leave(['confirm' => 'purge']);
    $assert($run['ok'] === true && ($run['changed'] ?? false) === true && ImportDataMode::mode() === ImportDataMode::IDENTIFIED, 'confirmed exit purges and flips the mode');
    foreach ($tables as $t) {
        $expect = $baseline[$t] + (($t === 'base_import_id_map') ? 1 : 0); // the service keeps its id-map row
        $assert($count($t) === $expect, "row count of {$t} is back to the baseline ({$expect}; got " . $count($t) . ')');
    }
    $assert(ImportDataMode::pseudoClients() === $baselineClients, 'no pseudonymized client is left');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM base_import_id_map WHERE PSEUDO = 1')->fetchColumn() === 0, 'no pseudonymized id-map row is left');
    $assert((int)$pdo->query("SELECT COUNT(*) FROM base_products WHERE id = {$serviceLocal}")->fetchColumn() === 1, 'the service (catalogue) is kept');
    $assert((int)$pdo->query("SELECT COUNT(*) FROM `{$zzTable}`")->fetchColumn() === 0, 'the declared extra table is purged');
    $pdo->prepare("INSERT INTO `{$zzTable}` (client_id) VALUES (1)")->execute();
    $assert((int)$pdo->query("SELECT MAX(id) FROM `{$zzTable}`")->fetchColumn() === 1, 'a table holding only garbage was TRUNCATEd (auto-increment reset)');
    $assert(Pseudonymizer::keyIds() !== [], 'the key is kept after the exit (decision: no silent key loss)');
    $assert(ImportModeOps::leave(['confirm' => 'purge'])['changed'] === false, 'leaving an identified instance is a no-op');
    $g = ImportDataMode::onClientWriteGuard(['op' => 'create', 'data' => ['tel' => '+79990000000']]);
    $assert(empty($g['blocked']), 'guard is silent again after the exit');

    // --- static: docs/agents + module wiring ----------------------------------------------------------
    $mj = json_decode((string)file_get_contents($root . '/modules/import/module.json'), true);
    $subs = (array)($mj['hooks']['subscribe'] ?? []);
    $pubs = (array)($mj['hooks']['publish'] ?? []);
    $assert(in_array('clients.write.guard', $subs, true) && in_array('import.pseudo.purge.targets', $pubs, true), 'module.json declares the guard and purge-target hooks');
    $cj = json_decode((string)file_get_contents($root . '/modules/clients/module.json'), true);
    $assert(in_array('clients.write.guard', (array)($cj['hooks']['publish'] ?? []), true), 'clients publishes clients.write.guard (knows nothing about import)');
    $assert(!str_contains((string)file_get_contents($root . '/modules/clients/lib/ClientsRepository.php'), 'ImportDataMode'), 'clients does not reference the import module');
    $declared = [];
    foreach (['clients', 'calendar', 'bonuses', 'orders', 'certificates'] as $m) {
        $declared[$m] = str_contains((string)file_get_contents($root . "/modules/{$m}/bootstrap.php"), 'import.pseudo.purge.targets');
    }
    $assert(!in_array(false, $declared, true), 'every module with client-keyed tables registers its purge targets');
} finally {
    // Whatever happened, leave the database as found.
    try {
        Config::set('import', 'purge_extra_tables', $zzTable . ':client_id');
        if (ImportDataMode::isPseudonymized()) {
            ImportPseudoExit::runToEnd(60.0);
        }
        if ($serviceLocal > 0) {
            $pdo->prepare('DELETE FROM base_products WHERE id = ?')->execute([$serviceLocal]);
            $pdo->prepare('DELETE FROM base_import_id_map WHERE SOURCE IN (?, ?)')->execute(['zzpseudo', 'zzpseudo2']);
            $pdo->prepare('DELETE FROM base_import_batch_items WHERE ID_BATCH IN (SELECT ID FROM base_import_batches WHERE SOURCE IN (?, ?))')->execute(['zzpseudo', 'zzpseudo2']);
            $pdo->prepare('DELETE FROM base_import_batches WHERE SOURCE IN (?, ?)')->execute(['zzpseudo', 'zzpseudo2']);
        }
        $pdo->exec("DROP TABLE IF EXISTS `{$zzTable}`");
    } catch (Throwable $e) {
        echo 'WARN cleanup: ' . $e->getMessage() . "\n";
    }
    Config::load($realCfg);
    foreach (glob($tmp . '/modules/*') ?: [] as $f) {
        @unlink($f);
    }
    @unlink($tmp . '/config.ini');
    @unlink($tmp . '/secret.key');
    @rmdir($tmp . '/modules');
    @rmdir($tmp);
}

echo $failed === 0 ? "\nAll sec-pseudo checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
