#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Needs configurator guard (filesystem only, no DB, no network):
 *   1. every public module carries a valid `configurator` block in module.json;
 *   2. customer wording (title / pitch) lives in the module's own lang files in ru + en + zh
 *      and stays ultra-short;
 *   3. nothing a customer can pick depends on a module the configurator cannot see;
 *   4. the engine rules hold (dependencies, queues, options, integrations, rollout order).
 *
 * Private instance packs (default `fp_berd`, `likespa`, extra via PRIVATE_MODULES=id1,id2) must NOT
 * carry the block: they are never offered.
 *
 * Usage: php bin/check-configurator.php
 * Exit: 0 ok, 1 fail
 */
$root = dirname(__DIR__);
if (!is_dir($root . '/modules/configurator')) {
    echo "SKIP modules/configurator is not on disk\n";
    exit(0);
}
foreach (['Manifest', 'Catalog', 'Engine', 'Plan', 'Scope'] as $cls) {
    require_once $root . '/modules/configurator/lib/Configurator' . $cls . '.php';
}

$private = ['fp_berd' => true, 'likespa' => true];
$privateEnv = getenv('PRIVATE_MODULES');
foreach (explode(',', is_string($privateEnv) ? $privateEnv : '') as $p) {
    $p = trim($p);
    if ($p !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $p)) {
        $private[$p] = true;
    }
}

$errors = [];
$manifests = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $path) {
    $meta = json_decode((string)file_get_contents($path), true);
    if (is_array($meta) && is_string($meta['id'] ?? null) && $meta['id'] !== '') {
        $manifests[$meta['id']] = $meta;
    }
}
ksort($manifests);

$lang = static function (string $id, string $locale) use ($root): array {
    static $cache = [];
    $key = $id . ':' . $locale;
    if (!isset($cache[$key])) {
        $path = $root . '/modules/' . $id . '/lang/' . $locale . '.php';
        $data = is_file($path) ? require $path : [];
        $cache[$key] = is_array($data) ? $data : [];
    }

    return $cache[$key];
};
$roleOf = static fn (string $id): string => (string)($manifests[$id]['configurator']['role'] ?? '');
$len = static fn (string $s): int => function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);

// 1–2. Blocks and wording.
foreach ($manifests as $id => $meta) {
    if (isset($private[$id])) {
        if (array_key_exists('configurator', $meta)) {
            $errors[] = "{$id}: private module must not carry a configurator block";
        }
        continue;
    }
    if (!is_array($meta['configurator'] ?? null)) {
        $errors[] = "{$id}: module.json has no `configurator` block (role: " . implode('|', ConfiguratorManifest::ROLES) . ')';
        continue;
    }
    foreach (ConfiguratorManifest::validate($meta, $roleOf) as $e) {
        $errors[] = "{$id}: {$e}";
    }
    $block = ConfiguratorManifest::parse($meta);
    foreach (['title' => ConfiguratorManifest::TITLE_MAX, 'pitch' => ConfiguratorManifest::PITCH_MAX] as $field => $max) {
        $key = (string)($block[$field] ?? '');
        if ($key === '') {
            continue;
        }
        if (strpos($key, $id . '.') !== 0) {
            $errors[] = "{$id}: configurator.{$field} key must belong to the module ({$id}.…)";
            continue;
        }
        foreach (['ru', 'en', 'zh'] as $locale) {
            $text = $lang($id, $locale)[$key] ?? null;
            if (!is_string($text) || trim($text) === '') {
                $errors[] = "{$id}: lang/{$locale}.php has no text for {$key}";
            } elseif ($len($text) > $max) {
                $errors[] = "{$id}: {$key} [{$locale}] is {$len($text)} chars, limit {$max}";
            }
        }
    }
}

// 3. A pick must not drag in something invisible to the configurator.
$rows = [];
foreach ($manifests as $id => $meta) {
    if (isset($private[$id])) {
        continue;
    }
    $row = ConfiguratorCatalog::rowFromManifest($meta, static fn (string $key): string => (string)($lang($id, 'en')[$key] ?? ''));
    if ($row !== null) {
        $rows[] = $row;
    }
}
$catalog = ConfiguratorCatalog::fromRows($rows);
$silent = [ConfiguratorManifest::ROLE_SYSTEM, ConfiguratorManifest::ROLE_HIDDEN];
foreach ($catalog['modules'] as $id => $m) {
    if (in_array($m['role'], $silent, true)) {
        continue;
    }
    foreach ($m['requires'] as $dep) {
        if (isset($private[$dep])) {
            $errors[] = "{$id}: requires private module {$dep}";
        } elseif (!isset($catalog['modules'][$dep])) {
            $errors[] = "{$id}: requires {$dep}, which has no configurator block";
        } elseif ($catalog['modules'][$dep]['role'] === ConfiguratorManifest::ROLE_HIDDEN) {
            $errors[] = "{$id}: requires {$dep}, which is hidden from the configurator";
        }
    }
}
// 4. Engine rules on a small fixed catalog.
$mk = static function (string $id, string $role, array $extra = []): array {
    return $extra + [
        'id' => $id, 'role' => $role, 'of' => '', 'group' => '', 'area' => '', 'num' => 100,
        'title' => $id, 'pitch' => '', 'name' => $id, 'industries' => [], 'only' => [],
        'maturity' => 'release', 'requires' => ['core'], 'installed' => true, 'enabled' => false,
    ];
};
$toy = ConfiguratorCatalog::fromRows([
    $mk('core', 'system', ['requires' => []]),
    $mk('ledger', 'feature', ['area' => 'finance', 'industries' => ['beauty' => 1]]),
    $mk('recons', 'part', ['of' => 'ledger', 'requires' => ['core', 'ledger']]),
    $mk('banks', 'feature', ['area' => 'finance', 'requires' => ['core', 'ledger'], 'industries' => ['beauty' => 2]]),
    $mk('banks_x', 'option', ['of' => 'banks', 'requires' => ['core', 'banks'], 'maturity' => 'alpha']),
    $mk('units', 'base'),
    $mk('stocks', 'feature', ['area' => 'finance', 'requires' => ['core', 'units']]),
    $mk('booking', 'feature', ['area' => 'sales']),
    $mk('maps', 'integration', ['group' => 'maps', 'requires' => ['core', 'booking']]),
    $mk('ads', 'integration', ['group' => 'ads']),
    $mk('clinicx', 'integration', ['group' => 'aggregators', 'only' => ['clinic']]),
    $mk('secret', 'hidden'),
]);
$check = static function (bool $ok, string $what) use (&$errors): void {
    if (!$ok) {
        $errors[] = 'engine: ' . $what;
    }
};
$r = ConfiguratorEngine::resolve($toy, ['banks' => 'next']);
$check(($r['modules']['banks'] ?? '') === 'next' && ($r['modules']['ledger'] ?? '') === 'next', 'a dependency joins in the queue of its dependant');
$check(($r['modules']['recons'] ?? '') === 'next', 'a part comes with its parent');
$check(($r['items']['ledger']['origin'] ?? '') === 'dependency' && $r['items']['ledger']['by'] === ['banks'], 'a joined tile is marked as dependency');
$check(($r['modules']['core'] ?? '') === 'now', 'system modules are always in the first queue');
$check(($r['open']['options']['banks'] ?? []) === ['banks_x'], 'options of a chosen tile are asked');
$check($r['open']['integrations'] === ['clinicx', 'ads'], 'integrations of tiles that are not chosen are not asked');

$r = ConfiguratorEngine::resolve($toy, ['banks' => 'later', 'ledger' => 'no', 'banks_x' => 'now']);
$check(($r['modules']['ledger'] ?? '') === 'now' && ($r['modules']['banks'] ?? '') === 'now', 'the earliest dependant sets the queue; `no` on a needed dependency loses');
$check(!in_array('ledger', $r['queues']['no'], true), 'a needed dependency is not listed as declined');

$r = ConfiguratorEngine::resolve($toy, ['banks_x' => 'now', 'stocks' => 'now', 'secret' => 'now', 'units' => 'now', 'ghost' => 'now']);
$check($r['dropped'] === ['banks_x'] && !isset($r['modules']['banks']), 'an option without its parent is dropped');
$check(($r['modules']['units'] ?? '') === 'now' && !isset($r['items']['units']), 'a base module joins silently');
$check(!isset($r['modules']['secret']) && !isset($r['modules']['ghost']), 'hidden and unknown ids are ignored');

$r = ConfiguratorEngine::resolve($toy, ['booking' => 'now', 'ads' => 'no'], 'beauty');
$check($r['open']['integrations'] === ['maps'], 'an answered or industry-bound integration is not asked again');
$check($r['queues']['no'] === ['ads'], 'a declined item is kept in the matrix');
$check(ConfiguratorEngine::preset($toy, 'beauty') == ['ledger' => 'now', 'banks' => 'next', 'stocks' => 'no', 'booking' => 'no'], 'industry preset marks the rest as no');
$check(ConfiguratorEngine::preset($toy, '') === [], 'free choice has no preset');
$packed = ConfiguratorScope::pack(['industry' => 'beauty', 'items' => ['ledger' => 'now', 'banks' => 'no'], 'other' => 'excel', 'from' => 'freesaas.ru']);
$back = ConfiguratorScope::unpack($packed);
$check(is_array($back) && $back['industry'] === 'beauty' && ($back['items']['ledger'] ?? '') === 'now' && ($back['items']['banks'] ?? '') === 'no' && $back['other'] === 'excel' && $back['from'] === 'freesaas.ru', 'scope token round-trip');
$check(ConfiguratorScope::unpack('nope') === null, 'a broken scope token is ignored');
$check(ConfiguratorScope::handoffUrl('https://freesaas63.ru/configurator/') !== '' && ConfiguratorScope::handoffUrl('/configurator') === '', 'handoff address is absolute');

$plan = ConfiguratorPlan::build($toy, ConfiguratorEngine::resolve($toy, ['banks_x' => 'next', 'banks' => 'next', 'stocks' => 'now']));
$check(array_column($plan['now'], 'id') === ['units', 'stocks'], 'rollout: what is needed comes first');
$check(array_column($plan['next'], 'id') === ['ledger', 'banks', 'banks_x', 'recons'], 'rollout: second queue in dependency order');
$check(($plan['next'][2]['commands'] ?? []) === ['php bin/freesaas.php module activate banks_x --accept-risk'], 'rollout: alpha needs risk acknowledgement');

$pub = ConfiguratorCatalog::publicItems($toy);
$check(array_column($pub, 'id') === ['booking', 'banks', 'ledger', 'stocks', 'banks_x', 'clinicx', 'maps', 'ads'], 'only features, options and integrations are public, in reading order');

if ($errors !== []) {
    foreach ($errors as $e) {
        fwrite(STDERR, "FAIL {$e}\n");
    }
    echo count($errors) . " failed\n";
    exit(1);
}
$counts = array_count_values(array_column($catalog['modules'], 'role'));
ksort($counts);
$parts = [];
foreach ($counts as $role => $n) {
    $parts[] = "{$role} {$n}";
}
echo 'OK  configurator: ' . count($catalog['modules']) . ' modules (' . implode(', ', $parts) . ")\n";
exit(0);
