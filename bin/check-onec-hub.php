#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * The 1C hub (`onec`) end to end on the OData simulator and the synthetic fixtures of the BIT.UMC plugin:
 * - registry and contract: a plugin that keeps personal data, uses a denied key, an unknown sink or a cash sink
 *   without a ledger side is refused; overrides rename listed names but never add a field;
 * - the field policy: what is requested from 1C ($select) in each data mode — names, addresses, passports, SNILS,
 *   diagnoses and payment purposes are never asked for, a careless server that returns them anyway is not trusted;
 * - the pseudonymized run lands in the STANDARD tables; a scanner searches every table the sync touched (clients,
 *   staff, visits, ledger, id map, import journal, hub state and journal, the run result) for the synthetic names,
 *   phones, addresses, diagnoses and raw 1C ids and must find nothing;
 * - cursors and idempotency: re-run writes nothing, an idle run leaves no journal row, a bounded run (max_pages)
 *   resumes from the saved cursor, a changed data mode or a purged id map restarts the cursor;
 * - errors are codes only, the password never reaches a view, the journal or the state; a dry run writes nothing;
 * - cash entities wait for the ledger account/type (skipped with a note) instead of failing.
 * Uses a temp config (mode / key never touch cfg/modules/import.ini) and removes every row it created.
 * Skipped when the host lacks clients / procedures / the hub tables.
 *
 * Exit: 0 ok, 1 fail
 */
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
foreach ([
    'OnecConfigurations', 'OnecValue', 'OnecTransport', 'OnecWriteTransport', 'OnecWritable', 'OnecODataTransport', 'OnecMockTransport',
    'OnecConnectionsRepository', 'OnecStateRepository', 'OnecOutboxRepository', 'OnecSyncContext', 'OnecProjector', 'OnecSync',
    'OnecOutboxPusher',
] as $lib) {
    require_once $root . '/modules/onec/lib/' . $lib . '.php';
}
require_once $root . '/modules/onec_bit_umc/lib/OnecBitUmcConfiguration.php';
require_once $root . '/modules/onec_buh/lib/OnecBuhConfiguration.php';
if (is_file($root . '/modules/onec_stoma/lib/OnecStomaConfiguration.php')) {
    require_once $root . '/modules/onec_stoma/lib/OnecStomaConfiguration.php';
}
if (!OnecConnectionsRepository::tableReady() || !Database::tableExists('base_onec_runs') || !Database::tableExists('base_onec_sync_state')
    || !ImportBatchesRepository::tableReady() || !ImportIdMapRepository::tableReady() || !Database::columnExists('base_import_id_map', 'PSEUDO')) {
    echo "SKIP onec / import tables are not migrated\n";
    exit(0);
}
if (!Database::columnExists('base_onec_connections', 'PUSH_ENABLED') || !Database::tableExists('base_onec_outbox')) {
    echo "SKIP onec dual-run migration is not applied\n";
    exit(0);
}
if (!ModuleManager::isEnabled('import')) {
    EventBus::on('clients.write.guard', [ImportDataMode::class, 'onClientWriteGuard']);
}

$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-onec-hub-' . bin2hex(random_bytes(4));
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

$tenants = ['zzonec', 'zzonec2', 'zzonec3', 'zzonec4'];
$overrideFile = $root . '/var/onec/overrides/onec_bit_umc.json';
$overrideWritten = false;
$connIds = [];

$count = static fn (string $t): int => Database::tableExists($t) ? (int)$pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn() : 0;
$dump = static function (string $sql) use ($pdo): string {
    return (string)json_encode($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
};
$inList = static fn (array $ids): string => $ids === [] ? '0' : implode(',', array_map('intval', $ids));
/** @return array<string,list<int>> entity => local ids, for every tenant of this test */
$mapIds = static function () use ($pdo, $tenants): array {
    $st = $pdo->prepare("SELECT ENTITY, LOCAL_ID FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT IN ('" . implode("','", $tenants) . "')");
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['ENTITY']][] = (int)$r['LOCAL_ID'];
    }

    return $out;
};
$cleanup = static function () use ($pdo, $tenants, $mapIds, $inList, &$connIds): void {
    $m = $mapIds();
    $del = static function (string $table, string $where) use ($pdo): void {
        if (Database::tableExists($table)) {
            $pdo->exec("DELETE FROM `{$table}` WHERE {$where}");
        }
    };
    $moves = array_merge($m['cash_move'] ?? [], $m['refund'] ?? []);
    $del('base_procedure_restores', 'ID_PROCEDURE IN (' . $inList($m['procedure'] ?? []) . ')');
    $del('base_procedures', 'ID IN (' . $inList($m['procedure'] ?? []) . ')');
    $del('base_account_move_splits', 'ID_MOVE IN (' . $inList($moves) . ')');
    $del('base_ledger_move_revisions', 'ID_MOVE IN (' . $inList($moves) . ')');
    $del('base_account_moves', 'ID IN (' . $inList($moves) . ')');
    $del('base_users', 'id IN (' . $inList($m['staff'] ?? []) . ')');
    $del('base_clients', 'id IN (' . $inList($m['client'] ?? []) . ')');
    $del('base_products', 'id IN (' . $inList($m['service'] ?? []) . ')');
    $quoted = "'" . implode("','", $tenants) . "'";
    $del('base_import_batch_items', "ID_BATCH IN (SELECT ID FROM base_import_batches WHERE SOURCE = 'onec' AND TENANT IN ({$quoted}))");
    $del('base_import_batches', "SOURCE = 'onec' AND TENANT IN ({$quoted})");
    $del('base_import_id_map', "SOURCE = 'onec' AND TENANT IN ({$quoted})");
    foreach (OnecConnectionsRepository::all() as $c) {
        if (in_array($c['code'], $tenants, true)) {
            OnecConnectionsRepository::delete((int)$c['id']);
        }
    }
    $connIds = [];
};

$baseline = [];
$watched = ['base_clients', 'base_procedures', 'base_account_moves', 'base_users', 'base_products', 'base_import_id_map', 'base_import_batches', 'base_onec_connections', 'base_onec_sync_state', 'base_onec_runs'];
foreach ($watched as $t) {
    $baseline[$t] = $count($t);
}

try {
    $cleanup(); // leftovers of a crashed earlier run

    // --- registry and contract -----------------------------------------------------------------------
    $bit = new OnecBitUmcConfiguration();
    $buh = new OnecBuhConfiguration();
    OnecConfigurations::reset();
    OnecConfigurations::register($bit, 'onec_bit_umc');
    OnecConfigurations::register($buh, 'onec_buh');
    $assert(OnecConfigurations::validate($bit) === [], 'plugin onec_bit_umc passes the contract (' . implode('; ', OnecConfigurations::validate($bit)) . ')');
    $assert(OnecConfigurations::validate($buh) === [], 'plugin onec_buh passes the contract (' . implode('; ', OnecConfigurations::validate($buh)) . ')');
    $assert($bit->draft() && $buh->draft(), 'both plugins are marked as drafts until checked against a real base');
    $assert(OnecConfigurations::detect(array_keys($bit->fixtures())) === ['onec_bit_umc'] && OnecConfigurations::detect(array_keys($buh->fixtures())) === ['onec_buh'], 'detect() tells the configurations apart by their entity sets');
    $assert(OnecConfigurations::detect(['Catalog_Something']) === [], 'detect() does not guess on an unknown base');

    $make = static function (array $entities, array $fixtures = [], string $id = 'zz_bad'): OnecConfiguration {
        return new class ($entities, $fixtures, $id) implements OnecConfiguration {
            /** @var array<string,mixed> */
            private $e;
            /** @var array<string,mixed> */
            private $f;
            /** @var string */
            private $id;

            public function __construct(array $e, array $f, string $id)
            {
                $this->e = $e;
                $this->f = $f;
                $this->id = $id;
            }

            public function id(): string
            {
                return $this->id;
            }

            public function labelKey(): string
            {
                return 'zz.label';
            }

            public function draft(): bool
            {
                return true;
            }

            public function sniff(array $entitySets): bool
            {
                return false;
            }

            public function entities(): array
            {
                return $this->e;
            }

            public function map(string $entity, array $fields): ?array
            {
                return null;
            }

            public function fixtures(): array
            {
                return $this->f;
            }
        };
    };
    $okField = ['src' => 'X', 'class' => 'internal', 'pseudo' => 'keep'];
    $base = static fn (array $over = [], array $fields = ['value' => ['src' => 'X', 'class' => 'internal', 'pseudo' => 'keep']]): array => [
        'visit' => array_merge(['sink' => 'procedure', 'set' => 'Document_X', 'key' => 'Ref_Key', 'cursor' => ['type' => 'datetime', 'field' => 'Date'], 'fields' => $fields], $over),
    ];
    $problems = static fn (OnecConfiguration $c): string => implode(' | ', OnecConfigurations::validate($c));
    $assert(OnecConfigurations::validate($make($base())) === [], 'the negative-test baseline plugin is valid (' . $problems($make($base())) . ')');
    $assert(str_contains($problems($make($base([], ['value' => ['src' => 'X', 'class' => 'personal', 'pseudo' => 'keep']]))), 'cannot be kept'), 'a personal field with pseudo=keep is refused');
    $assert(str_contains($problems($make($base([], ['value' => ['src' => 'X', 'class' => 'health', 'pseudo' => 'input']]))), 'health'), 'a health field that is not dropped is refused');
    $assert(str_contains($problems($make($base([], ['phone' => $okField]))), 'identifying canonical key'), 'a denied canonical key (phone) cannot be kept');
    $assert(str_contains($problems($make($base(['sink' => 'nowhere']))), 'sink'), 'an unknown sink is refused');
    $assert(str_contains($problems($make($base(['sink' => 'cash_move']))), 'ledger'), 'a cash sink without a ledger side is refused');
    $assert(str_contains($problems($make($base(['ledger' => 'in']))), 'non-cash'), 'a ledger side on a non-cash sink is refused');
    $assert(str_contains($problems($make($base(['cursor' => ['type' => 'whenever']]))), 'cursor'), 'an unknown cursor type is refused');
    $assert(str_contains($problems($make($base([], ['value' => ['src' => 'a;b', 'class' => 'internal', 'pseudo' => 'keep']]))), 'src'), 'a source name with odd characters is refused');
    $assert(str_contains($problems($make($base(), ['Document_Other' => [['a' => 1]]])), 'unknown set'), 'a fixture for a set the plugin does not declare is refused');
    $assert(str_contains($problems($make($base(), [], 'Bad Id')), 'id'), 'a malformed plugin id is refused');

    // Overrides: rename what is listed, never add.
    if (!is_file($overrideFile)) {
        @mkdir(dirname($overrideFile), 0775, true);
        file_put_contents($overrideFile, json_encode(['entities' => ['patient' => [
            'set' => 'Catalog_Patients', 'fields' => ['phone' => 'Phone', 'zz_new_field' => 'Secret', 'name' => 'a;b'],
        ]]]));
        $overrideWritten = true;
        $defs = OnecConfigurations::entityDefs($bit);
        $assert($defs['patient']['set'] === 'Catalog_Patients' && $defs['patient']['fields']['phone']['src'] === 'Phone', 'overrides rename the entity set and a listed field');
        $assert(!isset($defs['patient']['fields']['zz_new_field']) && $defs['patient']['fields']['name']['src'] === 'Description', 'overrides can neither add a field nor use an invalid name');
        $assert($defs['patient']['fields']['phone']['class'] === 'personal' && $defs['patient']['fields']['phone']['pseudo'] === 'input', 'overrides cannot change the class or the pseudonymization rule');
        @unlink($overrideFile);
        $overrideWritten = false;
    } else {
        echo "SKIP overrides (a real override file exists)\n";
    }

    // --- the field policy (what is asked from 1C) -----------------------------------------------------
    $defs = OnecConfigurations::entityDefs($bit);
    $never = ['Адрес', 'Паспорт', 'СНИЛС', 'Диагноз', 'Жалобы'];
    foreach (['identified' => false, 'pseudonymized' => true] as $label => $pseudo) {
        $bad = [];
        foreach ($defs as $entity => $def) {
            $sel = OnecProjector::plan($def, $pseudo, false)['select'];
            foreach ($never as $f) {
                if (in_array($f, $sel, true)) {
                    $bad[] = $entity . ':' . $f;
                }
            }
        }
        $assert($bad === [], "{$label}: default:false fields (address, passport, SNILS, diagnosis, complaints) are never requested" . ($bad ? ' (' . implode(',', $bad) . ')' : ''));
    }
    $idPatient = OnecProjector::plan($defs['patient'], false, false)['select'];
    $psPatient = OnecProjector::plan($defs['patient'], true, false)['select'];
    $assert(in_array('Description', $idPatient, true) && !in_array('Description', $psPatient, true) && in_array('Телефон', $psPatient, true), 'patients: the name is requested only in the identified mode; the phone (input) in both');
    $assert(!in_array('Description', OnecProjector::plan($defs['doctor'], true, false)['select'], true) && in_array('Description', OnecProjector::plan($defs['doctor'], true, true)['select'], true), 'doctors: the name is requested in the pseudonymized mode only with keep_staff_names');
    $rec = ['Ref_Key' => '00000000-0000-0000-0000-000000000000', 'Description' => 'Zz', 'Extra' => 'leak', 'Телефон' => ['nested']];
    $proj = OnecProjector::project(OnecProjector::plan($defs['patient'], true, false), $rec, $defs['patient']);
    $assert($proj['external_id'] === '' && !isset($proj['name']) && !in_array('leak', $proj, true) && $proj['phone'] === '', 'projection: unlisted fields, dropped fields and nested values are discarded; the empty GUID is an empty id');

    // --- connections -----------------------------------------------------------------------------------
    $r = OnecConnectionsRepository::save(0, ['code' => 'ZZ bad', 'transport' => 'mock']);
    $assert(!$r['ok'] && $r['error'] === 'bad_code', 'connection: a bad code is refused');
    $r = OnecConnectionsRepository::save(0, ['code' => 'zzonec', 'transport' => 'odata', 'base_url' => 'http://1c.example.invalid/odata']);
    $assert(!$r['ok'] && $r['error'] === 'bad_url', 'connection: plain http is refused');
    $r = OnecConnectionsRepository::save(0, ['code' => 'zzonec', 'transport' => 'mock', 'config_id' => 'no_such_plugin']);
    $assert(!$r['ok'] && $r['error'] === 'unknown_config', 'connection: an unknown configuration is refused');
    $r = OnecConnectionsRepository::save(0, ['code' => 'zzonec', 'name' => 'ZZ clinic', 'transport' => 'mock', 'config_id' => 'onec_bit_umc', 'allow_private' => 1]);
    $assert($r['ok'] && $r['id'] > 0, 'connection: saved');
    $connIds['a'] = $r['id'];
    $idA = $r['id'];
    $r = OnecConnectionsRepository::save($idA, ['code' => 'zzonec-renamed']);
    $assert(!$r['ok'] && $r['error'] === 'code_locked', 'connection: the code is the id-map tenant and cannot change');
    $secret = 'ZZ-SECRET-PW-' . bin2hex(random_bytes(3));
    OnecConnectionsRepository::save($idA, ['password' => $secret, 'username' => 'zzuser']);
    OnecConnectionsRepository::save($idA, ['name' => 'ZZ clinic 2']); // partial update from an agent
    $c = OnecConnectionsRepository::find($idA) ?? [];
    $assert((int)$c['allow_private'] === 1 && $c['has_password'] === true && OnecConnectionsRepository::password($idA) === $secret, 'connection: a partial update keeps allow_private and the stored password');
    $assert(!str_contains((string)json_encode(OnecConnectionsRepository::publicView($c)), $secret) && !array_key_exists('password', OnecConnectionsRepository::publicView($c)), 'connection: the public view never carries the password');
    $assert((int)$c['pull_enabled'] === 1 && (int)$c['push_enabled'] === 0 && (string)$c['appointment_sot'] === 'onec', 'connection: pull is on and push is off by default');
    $assert($bit instanceof OnecWritable && $bit->usesHttpApi() === false && !($buh instanceof OnecWritable), 'BIT.UMC can push over OData; accounting stays pull-only');
    if (class_exists('OnecStomaConfiguration', false)) {
        $stoma = new OnecStomaConfiguration();
        $assert($stoma instanceof OnecWritable && $stoma->usesHttpApi() === true, 'dentistry can push over the HTTP booking API');
    }
    OnecConnectionsRepository::save($idA, ['push_enabled' => 1]);
    $flush = OnecOutboxPusher::flush($idA);
    $assert(!empty($flush['ok']) && (int)$flush['processed'] === 0, 'outbox: an empty flush succeeds when push is on');
    OnecConnectionsRepository::save($idA, ['push_enabled' => 0]);

    // --- pseudonymized run -----------------------------------------------------------------------------
    Config::set('import', 'data_mode', 'pseudonymized');
    Pseudonymizer::ensureKey();
    $assert(ImportDataMode::isPseudonymized(), 'the pseudonymized mode is on for the hub checks');
    $fixtures = $bit->fixtures();
    $mock = new OnecMockTransport($fixtures, true); // a careless server: returns whole records whatever $select says
    OnecSync::useTransport($mock);
    $t = OnecSync::test($idA);
    $assert($t['ok'] && $t['draft'] === true && $t['detected'] === ['onec_bit_umc'] && $t['error'] === '', 'test connection: reachable, plugin detected, flagged as a draft');

    $res = OnecSync::run($idA, ['max_pages' => 50, 'by' => 'test']);
    $e = $res['entities'];
    $assert($res['ok'] && $res['done'] && $res['errors'] === 0, 'run 1 (no ledger configured) succeeds and is complete (' . json_encode(array_map(static fn (array $x): string => $x['error'], $e)) . ')');
    $assert(($e['doctor']['created'] ?? 0) === 2 && ($e['service']['created'] ?? 0) === 3 && ($e['patient']['created'] ?? 0) === 3, 'doctors, services and patients are created (2 / 3 / 3)');
    $assert(($e['visit']['created'] ?? 0) === 5 && ($e['visit']['skipped'] ?? 0) === 1, 'visits: 5 posted are created, the unposted one is skipped');
    $assert(($e['payment']['note'] ?? '') === 'ledger_not_configured' && ($e['refund']['note'] ?? '') === 'ledger_not_configured' && ($e['payment']['created'] ?? 1) === 0, 'cash entities wait for the ledger account/type instead of failing');
    $assert($mock->requests !== [] && count(array_filter($mock->requests, static fn (array $q): bool => in_array($q['set'], ['Document_ОплатаПациента', 'Document_ВозвратОплаты'], true))) === 0, 'a skipped entity makes no request');

    $leaked = [];
    $forbidden = array_merge($never, ['НазначениеПлатежа']);
    foreach ($mock->requests as $q) {
        foreach ($forbidden as $f) {
            if (in_array($f, (array)$q['select'], true)) {
                $leaked[] = $q['set'] . ':' . $f;
            }
        }
        if ($q['set'] === 'Catalog_Пациенты' && (in_array('Description', (array)$q['select'], true) || !in_array('Телефон', (array)$q['select'], true))) {
            $leaked[] = 'patient select shape';
        }
        if ($q['set'] === 'Catalog_Врачи' && in_array('Description', (array)$q['select'], true)) {
            $leaked[] = 'doctor name requested';
        }
    }
    $assert($leaked === [], 'requests: no name / address / passport / SNILS / diagnosis / complaint is ever asked for in the mode' . ($leaked ? ' (' . implode(',', $leaked) . ')' : ''));

    $m = $mapIds();
    $assert(count($m['client'] ?? []) === 3 && count($m['procedure'] ?? []) === 5 && count($m['staff'] ?? []) === 2 && count($m['service'] ?? []) === 3, 'the id map holds 3 clients, 5 visits, 2 doctors, 3 services');
    $linked = (int)$pdo->query('SELECT COUNT(*) FROM base_procedures WHERE ID IN (' . $inList($m['procedure'] ?? []) . ') AND id_user > 0 AND id_operator > 0 AND id_good > 0')->fetchColumn();
    $assert($linked === 5, 'visits are linked to their client, doctor and service through the id map (' . $linked . '/5)');

    $scan = static function () use ($pdo, $dump, $inList, $mapIds, &$connIds): string {
        $m = $mapIds();
        $quoted = "'zzonec','zzonec2','zzonec3'";
        $ids = $inList(array_values($connIds));
        $all = $dump('SELECT * FROM base_clients WHERE id IN (' . $inList($m['client'] ?? []) . ')')
            . $dump('SELECT * FROM base_users WHERE id IN (' . $inList($m['staff'] ?? []) . ')')
            . $dump('SELECT * FROM base_procedures WHERE ID IN (' . $inList($m['procedure'] ?? []) . ')')
            . $dump('SELECT * FROM base_account_moves WHERE ID IN (' . $inList(array_merge($m['cash_move'] ?? [], $m['refund'] ?? [])) . ')')
            . $dump("SELECT * FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT IN ({$quoted}) AND PSEUDO = 1")
            . $dump("SELECT * FROM base_import_batches WHERE SOURCE = 'onec' AND TENANT IN ({$quoted})")
            . $dump("SELECT * FROM base_import_batch_items WHERE ID_BATCH IN (SELECT ID FROM base_import_batches WHERE SOURCE = 'onec' AND TENANT IN ({$quoted}))")
            . $dump("SELECT * FROM base_onec_sync_state WHERE ID_CONNECTION IN ({$ids})")
            . $dump("SELECT * FROM base_onec_runs WHERE ID_CONNECTION IN ({$ids})");

        return $all;
    };
    $needles = [
        'Тестов', 'Образцова', 'Пробный', 'Врачёв', 'Лечебная', '9990000001', '9990000002', '9990000003', '999) 000', 'Вымышленск',
        'вымышленный диагноз', 'вымышленные жалобы', 'вымышленное назначение', '000-000-000',
        '8000-000000000001', '8000-000000000002', '8000-000000000003', '8000-000000000101', '8000-000000000102', '8000-00000000030', '8000-00000000040', '8000-000000000501',
    ];
    $all = $scan() . (string)json_encode($res, JSON_UNESCAPED_UNICODE);
    $hits = array_values(array_filter($needles, static fn (string $n): bool => stripos($all, $n) !== false));
    $assert($hits === [], 'scanner: nothing identifying in clients / staff / visits / ledger / id map / import journal / hub state and journal / the run result' . ($hits ? ' (found: ' . implode(', ', $hits) . ')' : ''));
    $assert(stripos($all, 'Консультация') !== false || (int)$pdo->query("SELECT COUNT(*) FROM base_products WHERE id IN (" . $inList($m['service'] ?? []) . ") AND name = 'Консультация'")->fetchColumn() === 1, 'services keep their catalogue names (not personal data)');
    $cl = $pdo->query('SELECT * FROM base_clients WHERE id IN (' . $inList($m['client'] ?? []) . ')')->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($cl) === 3 && count(array_filter($cl, static fn (array $r): bool => Pseudonymizer::isToken((string)$r['tel']) && str_starts_with((string)$r['name'], 'ps_'))) === 3, 'clients are pseudonyms (ps: token, ps_<hex> name)');
    $assert(count(array_filter($cl, static fn (array $r): bool => (string)$r['birthday'] !== '' && substr((string)$r['birthday'], 5) === '01-01')) === 3, 'birth dates are generalised to the year');

    // --- cursors, idempotency, idle runs ----------------------------------------------------------------
    $runsBefore = count(OnecStateRepository::runs($idA));
    $rowsBefore = [$count('base_clients'), $count('base_procedures'), $count('base_users'), $count('base_products')];
    $res2 = OnecSync::run($idA, ['max_pages' => 50, 'by' => 'test']);
    $assert($res2['ok'] && $res2['created'] === 0 && $res2['updated'] === 0, 're-run: nothing created or updated');
    $assert($rowsBefore === [$count('base_clients'), $count('base_procedures'), $count('base_users'), $count('base_products')], 're-run: no new clients / visits / staff / services');
    $assert(count(OnecStateRepository::runs($idA)) === $runsBefore, 're-run: an idle run leaves no journal row');
    $assert(($res2['entities']['patient']['note'] ?? '') === 'not_due', 're-run: a full-list entity waits for its refresh window');
    $cur = OnecStateRepository::get($idA, 'visit');
    $assert(($cur['cursor']['after'] ?? '') === '2026-05-06T10:30:00' && ($cur['data_mode'] ?? '') === 'pseudonymized', 'the visit cursor points at the newest record seen (posted or not) and remembers the data mode (' . json_encode($cur['cursor'] ?? null) . ')');

    // --- ledger -----------------------------------------------------------------------------------------
    $acct = Database::tableExists('base_accounts') ? (int)$pdo->query('SELECT id FROM base_accounts ORDER BY id LIMIT 1')->fetchColumn() : 0;
    $mtype = Database::tableExists('base_account_move_types') && class_exists('AccountMoveTypesRepository', false)
        ? AccountMoveTypesRepository::firstReportLeafId()
        : 0;
    if ($acct > 0 && $mtype > 0 && Config::moduleEnabled('ledger') && class_exists('LedgerMovesRepository', false)) {
        OnecConnectionsRepository::save($idA, ['ledger_account_id' => $acct, 'ledger_type_in' => $mtype, 'ledger_type_out' => $mtype, 'ledger_type_refund' => $mtype]);
        $res3 = OnecSync::run($idA, ['max_pages' => 50, 'by' => 'test']);
        $e3 = $res3['entities'];
        $assert(($e3['payment']['created'] ?? 0) === 4 && ($e3['refund']['created'] ?? 0) === 1 && $res3['errors'] === 0, 'with the ledger configured: 4 payments and 1 refund are created');
        $m = $mapIds();
        $moves = $pdo->query('SELECT direction, summ FROM base_account_moves WHERE ID IN (' . $inList($m['cash_move'] ?? []) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $ref = $pdo->query('SELECT direction, summ FROM base_account_moves WHERE ID IN (' . $inList($m['refund'] ?? []) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $assert(count($moves) === 4 && count(array_filter($moves, static fn (array $r): bool => (int)$r['direction'] === 1)) === 4, 'payments are ledger moves with direction +1');
        $assert(count($ref) === 1 && (int)$ref[0]['direction'] === -1 && (float)$ref[0]['summ'] === 1000.0, 'the refund is a ledger move with direction -1 and a positive amount');
        $all = $scan();
        $assert(stripos($all, '8000-00000000040') === false && stripos($all, 'вымышленное') === false, 'scanner: the payments leave no raw 1C id in the ledger or the journal');
    } else {
        echo "SKIP ledger scenario (no account / move type / ledger module)\n";
    }

    // --- dry run, errors, password ----------------------------------------------------------------------
    $r = OnecConnectionsRepository::save(0, ['code' => 'zzonec2', 'name' => 'ZZ two', 'transport' => 'mock', 'config_id' => 'onec_bit_umc', 'password' => $secret, 'username' => 'zzuser']);
    $idB = $r['id'];
    $connIds['b'] = $idB;
    $rowsBefore = [$count('base_clients'), $count('base_procedures'), $count('base_users'), $count('base_products'), $count('base_account_moves')];
    $mockB = new OnecMockTransport($fixtures, true);
    OnecSync::useTransport($mockB);
    $dry = OnecSync::run($idB, ['dry_run' => true, 'by' => 'test']);
    $assert($dry['ok'] && $dry['fetched'] > 0, 'dry run: reads a sample of every entity');
    $assert($rowsBefore === [$count('base_clients'), $count('base_procedures'), $count('base_users'), $count('base_products'), $count('base_account_moves')], 'dry run: writes no client / visit / staff / service / ledger row');
    $assert(OnecStateRepository::all($idB) === [], 'dry run: saves no cursor');
    $assert((int)$pdo->query("SELECT COUNT(*) FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT = 'zzonec2'")->fetchColumn() === 0, 'dry run: leaves no id-map row');
    $runsB = OnecStateRepository::runs($idB);
    $assert(count($runsB) === 1 && $runsB[0]['kind'] === 'dry_run' && $runsB[0]['dry_run'] === 1, 'dry run: is journaled as a dry run');

    $mockB->failWith('http_401');
    $bad = OnecSync::run($idB, ['by' => 'test']);
    $assert(!$bad['ok'] && $bad['error'] === 'entity_errors' && $bad['created'] === 0, 'a failing 1C ends the run with entity_errors, nothing written');
    $st = OnecStateRepository::get($idB, 'visit');
    $assert(($st['last_error'] ?? '') === 'http_401', 'the error is a code only (http_401) in the state');
    $tt = OnecSync::test($idB);
    $assert(!$tt['ok'] && $tt['error'] === 'http_401', 'test connection reports the same code');
    $leak = (string)json_encode(OnecStateRepository::runs($idB)) . (string)json_encode(OnecStateRepository::all($idB)) . (string)json_encode($bad) . (string)json_encode(OnecConnectionsRepository::publicView(OnecConnectionsRepository::find($idB) ?? []));
    $assert(stripos($leak, $secret) === false && stripos($leak, 'zzuser') !== false, 'the password is nowhere in the journal, state, run result or public view (the username is shown)');
    $mockB->failWith('');
    $ok = OnecSync::run($idB, ['by' => 'test', 'max_pages' => 50]);
    $assert($ok['ok'] && $ok['created'] > 0, 'after the failure the next run recovers');
    OnecConnectionsRepository::save($idB, ['enabled' => 0]);
    $assert(OnecSync::run($idB)['error'] === 'disabled', 'a disabled connection is not synced');

    // --- bounded runs resume from the cursor -------------------------------------------------------------
    $visits = [];
    for ($i = 1; $i <= 25; $i++) {
        $visits[] = [
            'Ref_Key' => sprintf('00000000-0000-4000-8000-%012d', 700 + $i), 'DeletionMark' => false, 'Posted' => true,
            'Date' => sprintf('2026-06-%02dT09:00:00', $i), 'ДлительностьСек' => 1800, 'СуммаДокумента' => 100,
            'Пациент_Key' => '', 'Врач_Key' => '', 'Услуга_Key' => '',
        ];
    }
    $r = OnecConnectionsRepository::save(0, ['code' => 'zzonec3', 'transport' => 'mock', 'config_id' => 'onec_bit_umc', 'page_size' => 10, 'entities' => ['visit']]);
    $idC = $r['id'];
    $connIds['c'] = $idC;
    $mockC = new OnecMockTransport(['Document_Прием' => $visits], true);
    OnecSync::useTransport($mockC);
    $steps = [];
    $created = 0;
    for ($i = 0; $i < 6; $i++) {
        $s = OnecSync::run($idC, ['max_pages' => 1, 'by' => 'test']);
        $created += $s['created'];
        $steps[] = $s['done'];
        if ($s['done']) {
            break;
        }
    }
    $assert($steps === [false, false, true] && $created === 25, 'a run bounded to 1 page resumes from the cursor: 10 + 10 + 5 = 25 visits in 3 steps (' . json_encode($steps) . ', ' . $created . ')');
    $skips = array_map(static fn (array $q): int => (int)$q['skip'], array_slice($mockC->requests, 0, 3));
    $assert($skips === [0, 10, 20], 'the pages were requested with $skip 0, 10, 20 (' . json_encode($skips) . ')');
    $assert(array_unique(array_map(static fn (array $q): string => (string)$q['top'], $mockC->requests)) === ['10'], 'page size 10 is honoured');
    $assert((int)$pdo->query("SELECT COUNT(*) FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT = 'zzonec3' AND ENTITY = 'procedure'")->fetchColumn() === 25, 'all 25 visits are in the id map of the connection');

    // --- the identified mode keeps working (names and phones are the point there) ------------------------------
    Config::set('import', 'data_mode', 'identified');
    $r = OnecConnectionsRepository::save(0, ['code' => 'zzonec4', 'transport' => 'mock', 'config_id' => 'onec_bit_umc', 'entities' => ['patient', 'doctor']]);
    $idD = $r['id'];
    $connIds['d'] = $idD;
    $mockD = new OnecMockTransport($fixtures, true);
    OnecSync::useTransport($mockD);
    $resD = OnecSync::run($idD, ['by' => 'test']);
    $assert($resD['ok'] && ($resD['entities']['patient']['created'] ?? 0) === 3 && ($resD['entities']['doctor']['created'] ?? 0) === 2, 'identified mode: patients and doctors are created');
    $named = (int)$pdo->query("SELECT COUNT(*) FROM base_clients WHERE name = 'Тестов Тест Тестович' AND tel = '79990000001'")->fetchColumn();
    $assert($named === 1, 'identified mode: the real name and the normalised phone are stored');
    $selD = array_merge(...array_map(static fn (array $q): array => (array)$q['select'], $mockD->requests));
    $assert(in_array('Description', $selD, true) && !array_intersect($never, $selD), 'identified mode: names are requested, the never-list still is not');
    OnecSync::useTransport($mockC);

    // --- data mode change and purge restart the cursor ---------------------------------------------------
    $d = OnecSync::run($idC, ['dry_run' => true, 'entity' => 'visit', 'by' => 'test']);
    $assert(($d['entities']['visit']['note'] ?? '') === 'cursor_reset_mode', 'a changed data mode restarts the cursor (nothing from the other mode is assumed)');
    Config::set('import', 'data_mode', 'pseudonymized');
    // what a purge does: the rows and their id-map entries go together
    $purged = array_map('intval', $pdo->query("SELECT LOCAL_ID FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT = 'zzonec3' AND ENTITY = 'procedure'")->fetchAll(PDO::FETCH_COLUMN));
    $pdo->exec('DELETE FROM base_procedures WHERE ID IN (' . $inList($purged) . ')');
    $pdo->exec("DELETE FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT = 'zzonec3' AND ENTITY = 'procedure'");
    $d = OnecSync::run($idC, ['dry_run' => true, 'entity' => 'visit', 'by' => 'test']);
    $assert(($d['entities']['visit']['note'] ?? '') === 'cursor_reset_purged', 'a purged id map (leaving the mode) restarts the cursor');

    // --- static wiring ---------------------------------------------------------------------------------
    $mj = json_decode((string)file_get_contents($root . '/modules/onec/module.json'), true) ?: [];
    $perms = array_column((array)($mj['permissions'] ?? []), 'id');
    $assert(count(array_diff(array_column((array)($mj['agent']['ops'] ?? []), 'permission'), $perms)) === 0, 'every agent op of the hub uses a declared permission');
    $assert(in_array('security.access.collect', (array)($mj['hooks']['subscribe'] ?? []), true) && in_array('onec.configurations', (array)($mj['hooks']['publish'] ?? []), true), 'module.json declares the hooks of the hub');
    $assert(in_array('PASSWORD', (array)($mj['data']['sealed']['base_onec_connections'] ?? []), true) && ($mj['data']['tables']['base_onec_connections']['password'] ?? '') === 'secret', 'module.json classifies the credential columns and declares the password as sealed');
    foreach (['onec_bit_umc', 'onec_buh'] as $pm) {
        $pj = json_decode((string)file_get_contents($root . "/modules/{$pm}/module.json"), true) ?: [];
        $assert(($pj['type'] ?? '') === 'onec' && isset($pj['requires']['onec']) && ($pj['tables'] ?? null) === [], "plugin {$pm}: type onec, requires the hub, owns no tables");
    }
} finally {
    try {
        OnecSync::useTransport(null);
        @unlink($overrideFile);
        $cleanup();
        $pdo->exec("DELETE FROM base_onec_runs WHERE ID_CONNECTION NOT IN (SELECT ID FROM base_onec_connections)");
        $pdo->exec("DELETE FROM base_onec_sync_state WHERE ID_CONNECTION NOT IN (SELECT ID FROM base_onec_connections)");
        foreach ($watched as $t) {
            if ($count($t) !== $baseline[$t]) {
                echo "WARN cleanup: {$t} has " . $count($t) . ' rows, expected ' . $baseline[$t] . "\n";
            }
        }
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

echo $failed === 0 ? "\nAll onec-hub checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
