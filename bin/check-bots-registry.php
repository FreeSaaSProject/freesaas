#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * BotRegistry / purpose routing regressions (no HTTP, no DB, no ini writes —
 * the [bots] section is overridden in memory only).
 * Exit 0 ok, 1 fail.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        $fail++;
    }
};

if (!ModuleManager::isEnabled('bots')) {
    echo "SKIP bots module disabled\n";
    exit(0);
}

require_once base_path('modules/bots/lib/BotsConfig.php');
require_once base_path('modules/bots/lib/BotRegistry.php');

// In-memory override of Config [bots] (never persisted).
$ref = new ReflectionProperty('Config', 'data');
$ref->setAccessible(true);
$data = $ref->getValue();
$data['bots'] = [
    'staff_max_token' => 'staff-max-token',
    'staff_max_webhook_secret' => 'staff-secret',
    'bot.ai-employees.max.audience' => 'staff',
    'bot.ai-employees.max.title' => 'AI team',
    'bot.ai-employees.max.token' => 'ai-token',
    'bot.ai-employees.max.webhook_secret' => 'ai-secret',
    'bot.ai-employees.max.purposes' => 'ai_employees, bad purpose!,AI_EMPLOYEES',
    'bot.empty.max.audience' => 'nonsense',
];
$ref->setValue(null, $data);

$check('code_valid', BotRegistry::validCode('ai-employees') && BotRegistry::validCode('a1'));
$check('code_invalid', !BotRegistry::validCode('') && !BotRegistry::validCode('Bad') && !BotRegistry::validCode('a.b')
    && !BotRegistry::validCode('way-too-long-code-x'));
$check('legacy_codes', BotRegistry::isLegacyCode('staff') && BotRegistry::isLegacyCode('client') && !BotRegistry::isLegacyCode('ai-employees'));

$staff = BotRegistry::channel('staff', 'max');
$check('legacy_channel_virtual', $staff !== null && $staff['legacy'] === true && $staff['token'] === 'staff-max-token'
    && $staff['audience'] === 'staff' && BotRegistry::isGeneric($staff));

$ai = BotRegistry::channel('ai-employees', 'max');
$check('dedicated_channel', $ai !== null && $ai['token'] === 'ai-token' && $ai['audience'] === 'staff' && !$ai['legacy']);
$check('purposes_parsed', $ai !== null && $ai['purposes'] === ['ai_employees'] && !BotRegistry::isGeneric($ai));
$check('missing_platform_null', BotRegistry::channel('ai-employees', 'telegram') === null);
$check('bad_audience_null', BotRegistry::channel('empty', 'max') === null);
$check('unknown_platform_null', BotRegistry::channel('staff', 'icq') === null);
$check('parse_wildcard', BotRegistry::parsePurposes('*') === ['*'] && BotRegistry::isGeneric(['purposes' => ['*']]));

$codes = array_map(static fn (array $b): string => $b['code'] . '/' . $b['platform'], BotRegistry::all());
$check('all_lists_both', in_array('staff/max', $codes, true) && in_array('ai-employees/max', $codes, true)
    && !in_array('empty/max', $codes, true));

$check('for_purpose', (BotRegistry::forPurpose('ai_employees', 'max')['code'] ?? '') === 'ai-employees');
$check('for_purpose_other_platform', BotRegistry::forPurpose('ai_employees', 'telegram') === null);
$check('for_purpose_unknown', BotRegistry::forPurpose('nope', 'max') === null);
$check('resolve_dedicated', (BotRegistry::resolve('ai_employees', 'max')['code'] ?? '') === 'ai-employees');
$check('resolve_fallback_legacy', (BotRegistry::resolve('nope', 'max', 'staff')['code'] ?? '') === 'staff');
$check('code_for', BotRegistry::codeFor('', 'ai_employees', 'max') === 'ai-employees'
    && BotRegistry::codeFor('Custom', 'ai_employees', 'max') === 'custom'
    && BotRegistry::codeFor('', 'nope', 'max') === '');

$plain = ['id' => 'assistant'];
$aiPlugin = ['id' => 'ai_employees_bot', 'purpose' => 'ai_employees'];
$check('plain_on_generic', BotRegistry::pluginAllowed($plain, 'staff', 'max') === true);
$check('plain_off_dedicated', BotRegistry::pluginAllowed($plain, 'ai-employees', 'max') === false);
$check('purposed_on_dedicated', BotRegistry::pluginAllowed($aiPlugin, 'ai-employees', 'max') === true);
// Dedicated bot is pinned on max → generic max bot no longer serves the purposed plugin.
$check('purposed_off_generic_when_pinned', BotRegistry::pluginAllowed($aiPlugin, 'staff', 'max') === false);
// Telegram has no dedicated bot → generic telegram bot still serves it (graceful fallback).
$check('purposed_on_generic_when_not_pinned', BotRegistry::pluginAllowed($aiPlugin, 'staff', 'telegram') === true);
$check('no_bot_ctx_allows', BotRegistry::pluginAllowed($plain, '', 'max') === true);

$ui = BotRegistry::listForUi();
$dump = json_encode($ui, JSON_UNESCAPED_UNICODE);
$check('ui_masks_secrets', is_string($dump) && strpos($dump, 'ai-token') === false && strpos($dump, 'ai-secret') === false
    && strpos($dump, 'staff-secret') === false);
$check('webhook_path', BotRegistry::webhookPath('ai-employees', 'max') === '/bots/webhook/max/ai-employees');

$routes = ModuleManager::routes();
$check('webhook_route_generic_channel', isset($routes['/bots/webhook/max/{channel}']));

try {
    BotRegistry::save('staff', 'max', ['audience' => 'staff']);
    $check('save_legacy_code_refused', false);
} catch (InvalidArgumentException $e) {
    $check('save_legacy_code_refused', true);
}

exit($fail > 0 ? 1 : 0);
