#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/security")) {
    echo "SKIP modules/security is not on disk\n";
    exit(0);
}

/**
 * Data detection: rule packs (shipped per country/language + instance packs), rule validation, the
 * field map declared in module manifests, key-based classification of structured data.
 * No database writes. Instance packs are read from a temp directory; the config is not touched.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
foreach (['DataClass', 'DataPatterns', 'DataMap'] as $lib) {
    require_once dirname(__DIR__) . '/modules/security/lib/' . $lib . '.php';
}

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

$tmp = sys_get_temp_dir() . '/fs-sec-patterns-' . bin2hex(random_bytes(4));
mkdir($tmp, 0755, true);
DataPatterns::useCustomDir($tmp);

try {
    $d = static fn (string $t): array => DataClass::detect($t);

    // ----------------------------------------------------- shipped packs: several countries and languages
    $ids = array_column(DataPatterns::packs(), 'id');
    $assert(count(array_intersect(['generic', 'ru', 'en', 'zh'], $ids)) === 4, 'packs: generic, ru, en, zh are shipped');
    $assert(DataPatterns::errors() === [], 'packs: every shipped rule compiles and passes the probe');

    $assert(isset($d('Пишите на ivan.petrov@example.com')['personal']), 'generic: e-mail');
    $assert(($d('Call +49 151 2345 6789 now')['personal'] ?? 0) === 1, 'generic: international phone outside Russia');
    $assert(($d('Тел. +7 (912) 345-67-89')['personal'] ?? 0) === 1, 'ru: phone counted once although two rules could match');
    $assert(isset($d('звоните 8 912 345 67 89')['personal']), 'ru: phone with leading 8');
    $assert(isset($d('СНИЛС 112-233-445 95')['personal']), 'ru: SNILS');
    $assert(isset($d('Паспорт 45 12 123456 выдан')['personal']), 'ru: passport after keyword');
    $assert(isset($d('ИНН 770112345678')['personal']), 'ru: INN after keyword');
    $assert(isset($d('SSN 078-05-1120')['personal']), 'en: US social security number');
    $assert(isset($d('Call me at (415) 555-2671')['personal']), 'en: US phone');
    $assert(isset($d('手机号 13812345678')['personal']), 'zh: mainland mobile number');
    $assert(isset($d('身份证 11010519491231002X')['personal']), 'zh: resident ID number');
    $assert(($d('Оплата картой 4111 1111 1111 1111')['financial'] ?? 0) === 1, 'generic: Luhn-valid card number');
    $assert(!isset($d('Номер 4111 1111 1111 1112')['financial']), 'generic: Luhn-invalid digits are not a card');
    $assert(!isset($d('метка 1700000000000')['financial']), 'generic: epoch millis are not a card');
    $assert(isset($d('key sk-abcdefghijklmnopqrstuvwxyz012345')['secret']), 'generic: sk- key');
    $assert(isset($d('Authorization: Bearer abcdefghijklmnopqrstuvwxyz0123')['secret']), 'generic: bearer credential');
    $assert(isset($d('api' . '_key=' . 'abcd1234' . 'efgh5678')['secret']), 'generic: api_key assignment');
    $assert(isset($d('gho_' . str_repeat('a', 36))['secret']), 'generic: GitHub token');
    $assert(isset($d('mysql://root:' . 'pw12' . '@host/db')['secret']) && isset($d('eyJ' . str_repeat('a', 12) . '.' . str_repeat('b', 12) . '.' . str_repeat('c', 12))['secret']), 'generic: password in a URL and JWT');
    $assert(isset($d('Диагноз: ОРВИ, назначено лечение')['health']), 'ru health: card label alone');
    $assert(isset($d('Diagnosis: acute bronchitis')['health']), 'en health: card label alone');
    $assert(isset($d('诊断：急性支气管炎')['health']), 'zh health: card label alone');
    $assert(isset($d('Пациент жалуется на симптомы, нужен рецепт')['health']), 'ru health: two weak markers');
    $assert(isset($d('The patient reports symptoms and needs a prescription')['health']), 'en health: two weak markers');
    $assert($d('Жалобы клиентов на очередь на ресепшене') === [], 'health: one weak marker is not enough');
    $assert($d('Запишите меня на массаж завтра в 15:00, версия 8.1.2') === [], 'ordinary text yields nothing');
    $assert($d('') === [], 'empty text yields nothing');

    $m = DataClass::mask('Иван, ivan@example.com, +7 912 345 67 89, карта 4111 1111 1111 1111, sk-abcdefghijklmnopqrstuvwxyz012345');
    $assert(
        strpos($m['text'], 'ivan@example.com') === false && strpos($m['text'], '4111') === false
        && strpos($m['text'], 'sk-abc') === false && strpos($m['text'], '912 345') === false,
        'mask: personal, card and secret values are gone'
    );
    $assert(($m['counts']['personal'] ?? 0) === 2 && ($m['counts']['financial'] ?? 0) === 1 && ($m['counts']['secret'] ?? 0) === 1, 'mask: counts per class');
    $hMask = DataClass::mask('Диагноз: ОРВИ');
    $assert($hMask['text'] === 'Диагноз: ОРВИ' && $hMask['counts'] === [], 'mask: health text is left untouched');

    // ----------------------------------------------------------------- rule validation
    $ok = ['id' => 'x1', 'class' => 'personal', 'regex' => '\\d{4}'];
    $assert(DataPatterns::validateRule($ok) === '', 'validate: a sane rule passes');
    $assert(DataPatterns::validateRule(['regex' => '(unclosed'] + $ok) !== '', 'validate: invalid regex is refused');
    $assert(DataPatterns::validateRule(['regex' => 'a*'] + $ok) !== '', 'validate: a regex matching the empty string is refused');
    $assert(DataPatterns::validateRule(['regex' => '(a+)+$'] + $ok) !== '', 'validate: catastrophic backtracking is refused');
    $assert(DataPatterns::validateRule(['class' => 'bogus'] + $ok) !== '', 'validate: unknown class is refused');
    $assert(DataPatterns::validateRule(['class' => 'public'] + $ok) !== '', 'validate: class public is refused');
    $assert(DataPatterns::validateRule(['flags' => 'x'] + $ok) !== '', 'validate: unsupported flags are refused');
    $assert(DataPatterns::validateRule(['id' => 'bad id!'] + $ok) !== '', 'validate: odd ids are refused');
    $assert(DataPatterns::validateRule(['regex' => str_repeat('a', 700)] + $ok) !== '', 'validate: oversized regex is refused');
    $assert(DataPatterns::validateRule(['regex' => "a\x01b"] + $ok) !== '', 'validate: control characters are refused');
    $assert(DataPatterns::validateRule(['id' => 't', 'class' => 'secret', 'words' => []]) !== '', 'validate: empty word list is refused');

    // ------------------------------------------------------- instance rules: custom pack, terms, broken rules
    $assert(DataPatterns::saveCustomRule(['id' => 'order_no', 'class' => 'internal', 'regex' => 'ORD-\\d{6}', 'mask' => '']) === '', 'custom: regex rule saved');
    $assert(isset($d('see ORD-123456 please')['internal']), 'custom: the new rule is active at once');
    $assert(DataPatterns::saveCustomRule(['id' => 'secret_projects', 'class' => 'secret', 'words' => ["Project Aurora", "Проект Север"], 'flags' => 'i', 'mask' => '[project]']) === '', 'custom: term list saved');
    $assert(isset($d('discussing project aurora budget')['secret']) && isset($d('по проекту: Проект Север')['secret']), 'terms: whole phrases match, case-insensitive, any script');
    $assert(!isset($d('Aurorashop is unrelated')['secret']), 'terms: only whole words match');
    $assert(strpos(DataClass::mask('about Project Aurora')['text'], 'Aurora') === false, 'terms: masked with their token');
    $assert(DataPatterns::saveCustomRule(['id' => 'broken', 'class' => 'personal', 'regex' => '(']) !== '', 'custom: an invalid rule is not saved');
    $assert(DataPatterns::deleteCustomRule('order_no') === '' && !isset($d('see ORD-123456 please')['internal']), 'custom: delete removes the rule');
    $assert(DataPatterns::saveCustomRule(['id' => 'secret_projects', 'class' => 'secret', 'words' => ['Other']]) === '' && !isset($d('project aurora')['secret']) && isset($d('about Other things')['secret']), 'custom: saving an existing id replaces it');

    file_put_contents($tmp . '/vendor.json', json_encode([
        'id' => 'vendor',
        'patterns' => [
            ['id' => 'good', 'class' => 'personal', 'regex' => 'VND-\\d{5}'],
            ['id' => 'bad', 'class' => 'personal', 'regex' => '(['],
        ],
    ]));
    file_put_contents($tmp . '/garbage.json', '{not json');
    DataPatterns::reset();
    $errs = DataPatterns::errors();
    $assert(isset($d('ref VND-12345')['personal']), 'pack file: a good rule next to a broken one still works');
    $assert(count($errs) === 2, 'pack file: the broken rule and the unreadable file are reported, nothing throws');

    file_put_contents($tmp . '/en.json', json_encode(['id' => 'en', 'patterns' => []]));
    DataPatterns::reset();
    $assert(!isset($d('SSN 078-05-1120')['personal']), 'override: an instance pack replaces the shipped pack with the same id');
    unlink($tmp . '/en.json');
    DataPatterns::reset();

    // packs_disabled comes from [security]; emulate with the config API on a temp file
    $realCfg = Config::path();
    $cfgDir = $tmp . '/cfg';
    mkdir($cfgDir . '/modules', 0755, true);
    file_put_contents($cfgDir . '/config.ini', "[app]\nname=t\n[security]\npacks_disabled=zh\n");
    try {
        Config::load($cfgDir . '/config.ini');
        DataPatterns::reset();
        $assert(!isset($d('手机号 13812345678')['personal']) && isset($d('SSN 078-05-1120')['personal']), 'packs_disabled: a switched-off pack stops matching, others stay');
        $zh = array_values(array_filter(DataPatterns::packs(), static fn (array $p): bool => $p['id'] === 'zh'))[0] ?? [];
        $assert(($zh['enabled'] ?? true) === false, 'packs_disabled: the pack is listed as off');
    } finally {
        if ($realCfg !== '') {
            Config::load($realCfg);
        }
        DataPatterns::reset();
    }

    // ------------------------------------------------------------------ field map from manifests
    $manifests = [
        'demo_a' => [
            '_enabled' => 1,
            'tables' => ['base_demo_people'],
            'data' => [
                'tables' => [
                    'base_demo_people' => ['TEL' => 'personal', 'diagnosis_note' => 'health', 'name' => 'personal', 'token' => 'secret'],
                    'base_demo_logs' => ['*' => 'biometric'],
                ],
                'keys' => ['telefon' => 'personal'],
                'ignore' => ['base_demo_people.mail_template'],
            ],
        ],
        'demo_off' => ['_enabled' => 0, 'data' => ['tables' => ['base_demo_off' => ['secretcol' => 'secret']]]],
    ];
    DataMap::useManifests(static fn (): array => $manifests);
    $assert(DataMap::fieldClass('demo_people', 'tel') === 'personal' && DataMap::fieldClass('base_demo_people', 'TEL') === 'personal', 'fieldClass: by table and column, any case, with or without base_');
    $assert(DataMap::fieldClass('demo_logs', 'anything') === 'biometric', 'fieldClass: "*" is the table default');
    $assert(DataMap::fieldClass('demo_people', 'created_at') === 'internal' && DataMap::fieldClass('nope', 'x') === 'internal', 'fieldClass: unknown is internal');
    $assert(DataMap::fieldClass('demo_off', 'secretcol') === 'internal', 'fieldClass: disabled modules declare nothing');
    $assert(DataMap::keyClass('TEL') === 'personal' && DataMap::keyClass('telefon') === 'personal' && DataMap::keyClass('token') === 'secret', 'keys: columns and extra keys are indexed, case-insensitive');
    $assert(DataMap::keyClass('name') === '' && DataMap::keyClass('id') === '', 'keys: generic names are never classified by key alone');
    $over = EventBus::without(['core.data.classify'], static function (): string {
        EventBus::on('core.data.classify', static function ($p) {
            if (is_array($p) && $p['entity'] === 'nope') {
                $p['class'] = 'financial';
            }

            return $p;
        });

        return DataMap::fieldClass('nope', 'x');
    });
    $assert($over === 'financial', 'fieldClass: modules refine through core.data.classify');

    $assert(DataMap::validateManifest(['data' => ['tables' => ['base_x' => ['a' => 'personal']]]]) === [], 'manifest: a valid data section passes');
    $assert(DataMap::validateManifest(['data' => ['tables' => ['base_x' => ['a' => 'bogus']]]]) !== [], 'manifest: unknown class is an error');
    $assert(DataMap::validateManifest(['data' => ['tables' => ['users' => ['a' => 'personal']]]]) !== [], 'manifest: only base_* tables are accepted');
    $assert(DataMap::validateManifest([]) === [], 'manifest: data is optional');

    // ----------------------------------------------- structured data is classified by key, not by value
    $tool = json_encode(['rows' => [['id' => 5, 'name' => 'Zed', 'TEL' => 'abc-not-a-number', 'diagnosis_note' => 'x']]]);
    $found = DataClass::detectDeep(['messages' => [['role' => 'tool', 'content' => $tool]]], ['role']);
    $assert(($found['personal'] ?? 0) >= 1 && ($found['health'] ?? 0) >= 1, 'deep: values under declared keys inside a JSON tool result are found whatever they look like');
    $none = DataClass::detectDeep(['messages' => [['role' => 'tool', 'content' => json_encode(['rows' => [['id' => 5, 'name' => 'Zed', 'title' => 'Hello']]])]]], ['role']);
    $assert($none === [], 'deep: generic keys alone do not trigger');
    $empty = DataClass::detectDeep(['rows' => [['TEL' => '', 'telefon' => null]]]);
    $assert($empty === [], 'deep: empty values under declared keys are ignored');
    $arr = DataClass::detectDeep(['telefon' => '000']);
    $assert(($arr['personal'] ?? 0) === 1, 'deep: plain arrays work too');
    $md = DataClass::maskDeep(['messages' => [['role' => 'tool', 'content' => $tool]]], ['role']);
    $assert(strpos(json_encode($md['value']), 'abc-not-a-number') === false && ($md['counts']['personal'] ?? 0) >= 1, 'maskDeep: values under declared keys are hidden, including inside JSON text');
    $assert(strpos(json_encode($md['value']), 'Zed') !== false, 'maskDeep: other values stay');

    $skip = DataClass::detectDeep(['model' => 'sk-abcdefghijklmnopqrstuvwxyz012345', 'messages' => [['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AAAA']]]]]], ['model', 'role', 'type']);
    $assert(($skip['biometric'] ?? 0) === 1 && !isset($skip['secret']), 'deep: images count as possible biometric data; skipped request keys are not scanned');

    // undeclared columns need the database: only the shape is checked here
    $assert(is_array(DataMap::undeclared('demo_a')), 'undeclared: returns a list (tables that do not exist are skipped)');
} finally {
    DataMap::useManifests(null);
    DataPatterns::useCustomDir(null);
    foreach (glob($tmp . '/cfg/modules/*') ?: [] as $f) {
        @unlink($f);
    }
    foreach (array_merge(glob($tmp . '/cfg/*') ?: [], glob($tmp . '/*') ?: []) as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    @rmdir($tmp . '/cfg/modules');
    @rmdir($tmp . '/cfg');
    @rmdir($tmp);
}

exit($failed > 0 ? 1 : 0);
