#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * ai_employees_bot regressions: callback grammar, text safety, digest text, config validation and
 * i18n coverage of every key the module uses. No HTTP, no DB writes (Config [ai_employees_bot] is
 * overridden in memory). Exit 0 ok, 1 fail.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        $fail++;
    }
};

$root = dirname(__DIR__) . '/modules/ai_employees_bot';

// ---- i18n coverage (pure file scan, works with the module disabled) --------------------------
$ru = require $root . '/lang/ru.php';
$en = require $root . '/lang/en.php';
$check('lang_ru_en_same_keys', array_diff_key($ru, $en) === [] && array_diff_key($en, $ru) === []);

$used = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $f) {
    $path = (string)$f;
    if (substr($path, -4) !== '.php' && substr($path, -5) !== '.json') {
        continue;
    }
    if (strpos($path, '/lang/') !== false) {
        continue;
    }
    if (preg_match_all('/[\'"](ai_employees_bot\.[a-z_]+(?:\.[a-z_]+)*)[\'"]/', (string)file_get_contents($path), $m)) {
        foreach ($m[1] as $k) {
            $used[$k] = true;
        }
    }
}
// Identifiers that look like keys but are cron / agent op ids, not translations.
$notKeys = ['ai_employees_bot.digest', 'ai_employees_bot.debug_flush', 'ai_employees_bot.status', 'ai_employees_bot.settings.save'];
$missing = [];
foreach (array_keys($used) as $k) {
    if (in_array($k, $notKeys, true)) {
        continue;
    }
    if (!isset($ru[$k]) || !isset($en[$k])) {
        $missing[] = $k;
    }
}
$check('lang_keys_used_exist' . ($missing !== [] ? ' [' . implode(', ', $missing) . ']' : ''), $missing === []);

// Dynamic key families built in code.
$families = [
    'ai_employees_bot.exec.' => ['pending', 'running', 'deferred', 'waiting_event', 'waiting_approval', 'done', 'cancelled'],
    'ai_employees_bot.presence.' => ['online', 'idle', 'offline'],
    'ai_employees_bot.cat.' => ['outreach', 'proposal', 'discount', 'financial', 'contract', 'delete', 'other'],
    'ai_employees_bot.err.' => ['forbidden', 'internal_error', 'not_found', 'task_not_found', 'approval_not_found', 'approval_already_decided',
        'task_not_waiting', 'task_already_finished', 'task_not_uncertain', 'answer_required', 'title_required', 'secret_detected', 'session_expired'],
    'ai_employees_bot.settings.' => ['push_approval', 'push_help', 'push_report', 'push_status', 'digest_enabled'],
    'ai_employees_bot.ago.' => ['never', 'now', 'min', 'hour', 'day'],
];
$famMissing = [];
foreach ($families as $prefix => $ids) {
    foreach ($ids as $id) {
        if (!isset($ru[$prefix . $id]) || !isset($en[$prefix . $id])) {
            $famMissing[] = $prefix . $id;
        }
    }
}
$check('lang_dynamic_keys_exist' . ($famMissing !== [] ? ' [' . implode(', ', $famMissing) . ']' : ''), $famMissing === []);

// ---- callback grammar -------------------------------------------------------------------------
require_once $root . '/lib/AiEmpBotCallback.php';
$check('cb_build_parse_roundtrip', AiEmpBotCallback::parse(AiEmpBotCallback::build('t', 7, '3')) === ['action' => 't', 'n' => 7, 'x' => '3']);
$check('cb_home_no_args', AiEmpBotCallback::parse('aie:home') === ['action' => 'home', 'n' => 0, 'x' => '']);
$check('cb_required_n', AiEmpBotCallback::parse('aie:e') === null && AiEmpBotCallback::parse('aie:ad') === null);
$check('cb_foreign_rejected', AiEmpBotCallback::parse('nt:1:a') === null && AiEmpBotCallback::parse('cabinet') === null);
$check('cb_unknown_action_rejected', AiEmpBotCallback::parse('aie:zz:1') === null && AiEmpBotCallback::parse('aie:e:1:a:b') === null);
$check('cb_injection_rejected', AiEmpBotCallback::parse('aie:e:1; DROP') === null && AiEmpBotCallback::parse("aie:e:1\n") === null);
$check('cb_too_long_rejected', AiEmpBotCallback::parse('aie:e:' . str_repeat('9', 70)) === null);
$longest = AiEmpBotCallback::build('gc', 999999999999, 'n');
$check('cb_longest_fits_telegram_limit', strlen($longest) <= 64);

// ---- text helpers -----------------------------------------------------------------------------
require_once $root . '/lib/AiEmpBotText.php';
$check('text_clean_escapes_html', AiEmpBotText::clean('<b>x</b> & y') === '&lt;b&gt;x&lt;/b&gt; &amp; y');
$check('text_plain_not_escaped', AiEmpBotText::plain("a  <b>\n\n\n\nb") === "a <b>\n\nb");
$check('text_cut_unicode', AiEmpBotText::cut('Привет, мир', 6) === 'Приве…' && AiEmpBotText::cut('ok', 6) === 'ok');
$check('text_clean_cut_before_escape', AiEmpBotText::clean('<<<<', 2) === '&lt;…');
$check('text_for_telegram_strips', AiEmpBotText::forPlatform('<b>a &amp; b</b>', 'telegram') === 'a & b'
    && AiEmpBotText::forPlatform('<b>a</b>', 'max') === '<b>a</b>');
$joined = AiEmpBotText::join(array_fill(0, 400, str_repeat('я', 30)));
$check('text_join_capped', mb_strlen($joined, 'UTF-8') <= AiEmpBotText::SCREEN_MAX + 2 && mb_substr($joined, -2, null, 'UTF-8') === "\n…");
$markup = AiEmpBotText::markup([
    [['text' => 'ok', 'callback_data' => 'aie:home'], ['text' => 'long', 'callback_data' => str_repeat('a', 65)], ['text' => '', 'callback_data' => 'aie:l']],
    [['text' => 'drop', 'callback_data' => str_repeat('b', 80)]],
]);
$check('markup_drops_oversized_and_empty', $markup === ['inline_keyboard' => [[['text' => 'ok', 'callback_data' => 'aie:home']]]]);
$check('btn_label_cut', mb_strlen(AiEmpBotText::btn(str_repeat('x', 100), 'aie:home')['text'], 'UTF-8') <= 40);
$check('status_icon_known', AiEmpBotText::statusIcon('active') === '🟢' && AiEmpBotText::statusIcon('zzz') === '⚪');

// ---- config (in-memory) -----------------------------------------------------------------------
require_once $root . '/lib/AiEmpBotConfig.php';
$ref = new ReflectionProperty('Config', 'data');
$ref->setAccessible(true);
$data = $ref->getValue();
$data[AiEmpBotConfig::SECTION] = ['push_report' => '1', 'push_help' => '0', 'digest_at' => '7:05'];
$ref->setValue(null, $data);
$check('cfg_flags', AiEmpBotConfig::flag('push_report') && !AiEmpBotConfig::flag('push_help') && AiEmpBotConfig::flag('push_approval'));
$check('cfg_digest_at_padded', AiEmpBotConfig::digestAt() === '07:05');
$data[AiEmpBotConfig::SECTION]['digest_at'] = '99:99';
$ref->setValue(null, $data);
$check('cfg_digest_at_bad_falls_back', AiEmpBotConfig::digestAt() === '09:00');
$thrown = false;
try {
    AiEmpBotConfig::save(['digest_at' => '25:61']);
} catch (InvalidArgumentException $e) {
    $thrown = true;
}
$check('cfg_save_rejects_bad_time', $thrown);

// ---- digest text ------------------------------------------------------------------------------
if (ModuleManager::isEnabled('ai_employees_bot')) {
    $snap = [
        'since' => time() - 86400,
        'employees' => [
            ['id' => 1, 'name' => 'Ivan <AI>', 'status' => 'active', 'last_active_at' => time() - 60, 'manager_user_id' => 5,
                'open_tasks' => 2, 'waiting' => 1, 'uncertain' => 0, 'pending_approvals' => 1, 'done' => 3, 'reports' => 2],
            ['id' => 2, 'name' => 'Olga', 'status' => 'paused', 'last_active_at' => 0, 'manager_user_id' => 9,
                'open_tasks' => 0, 'waiting' => 0, 'uncertain' => 0, 'pending_approvals' => 0, 'done' => 0, 'reports' => 0],
            ['id' => 3, 'name' => 'NoBoss', 'status' => 'active', 'last_active_at' => 0, 'manager_user_id' => 0,
                'open_tasks' => 1, 'waiting' => 0, 'uncertain' => 0, 'pending_approvals' => 0, 'done' => 1, 'reports' => 0],
        ],
        'totals' => [],
    ];
    $text5 = AiEmpBotPush::digestText($snap, 5);
    $check('digest_own_and_unmanaged_only', strpos($text5, 'Ivan') !== false && strpos($text5, 'NoBoss') !== false && strpos($text5, 'Olga') === false);
    $check('digest_escapes_names', strpos($text5, 'Ivan &lt;AI&gt;') !== false && strpos($text5, '<AI>') === false);
    $check('digest_empty_for_unrelated_manager_with_no_unmanaged', AiEmpBotPush::digestText(['employees' => [$snap['employees'][1]], 'since' => 0, 'totals' => []], 5) === '');
}

echo $fail === 0 ? "ALL OK\n" : "FAILURES: $fail\n";
exit($fail === 0 ? 0 : 1);
