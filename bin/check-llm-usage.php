#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * LLM spending (module `llm`): price, peak hours, record of every call, limits per day / month / user.
 * Requests go to a small local server started here; the config is a temp file and the counted rows are
 * written inside a transaction that is rolled back.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!is_dir(dirname(__DIR__) . '/modules/llm')) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}
foreach (['LlmConfig', 'LlmUsage', 'LlmClient'] as $lib) {
    require_once dirname(__DIR__) . '/modules/llm/lib/' . $lib . '.php';
}
if (!LlmUsage::ready()) {
    echo "SKIP base_llm_usage is not created\n";
    exit(0);
}
$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};
$near = static fn(float $a, float $b): bool => abs($a - $b) < 1e-9;
$refused = static function (array $in): bool {
    try {
        LlmUsage::save($in);
    } catch (InvalidArgumentException $e) {
        return true;
    }

    return false;
};

// --- price
$p = ['in' => 1.0, 'cached' => 0.1, 'out' => 2.0, 'peak' => 2.0, 'peak_hours' => '1-5 01:00-04:00, 06:00-10:00'];
$t = ['in' => 1000000, 'cached' => 400000, 'out' => 500000];
$at = static fn(string $s): int => (int)strtotime($s . ' UTC');
$ok($near(LlmUsage::cost($p, $t, $at('2026-12-21 05:00')), 1.64), 'price: cached, new and answer tokens are priced apart');
$ok($near(LlmUsage::cost($p, $t, $at('2026-12-21 06:00')), 3.28) && $near(LlmUsage::cost($p, $t, $at('2026-12-21 10:00')), 1.64), 'price: doubled inside peak hours, the end is not included');
$ok($near(LlmUsage::cost($p, $t, $at('2026-12-26 07:00')), 1.64), 'price: no peak at the weekend');

// --- a local server in the OpenAI format
$dir = sys_get_temp_dir() . '/fs-llm-usage-' . bin2hex(random_bytes(4));
mkdir($dir . '/modules', 0700, true);
file_put_contents($dir . '/s.php', <<<'PHP'
<?php
$b = json_decode((string)file_get_contents('php://input'), true);
$q = (string)$b['messages'][0]['content'];
if ($q === 'fail') { http_response_code(500); echo 'no'; return; }
$u = ['prompt_tokens' => 1000, 'completion_tokens' => 100, 'total_tokens' => 1100, 'prompt_tokens_details' => ['cached_tokens' => 600]];
if (!empty($b['stream'])) {
    header('Content-Type: text/event-stream');
    echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => 'hello']]]]) . "\n\n";
    if ($q !== 'silent') { echo 'data: ' . json_encode(['choices' => [], 'usage' => $u]) . "\n\n"; }
    echo "data: [DONE]\n\n";
    return;
}
echo json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'hello'], 'finish_reason' => 'stop']], 'usage' => $u]);
PHP);
$s = stream_socket_server('tcp://127.0.0.1:0');
$addr = (string)stream_socket_get_name($s, false);
fclose($s);
$srv = proc_open([PHP_BINARY, '-S', $addr, $dir . '/s.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', (int)substr((string)strrchr($addr, ':'), 1)); $i++) {
    usleep(100000);
}
$real = Config::path();
$cfg = static function (string $llm, string $base) use ($dir): void {
    file_put_contents($dir . '/config.ini', "[app]\nname=t\n[llm]\ndefault_profile=t\nprofiles='" . json_encode(['t' => ['enabled' => true, 'api_key' => 'k', 'model_chat' => 'm', 'api_base' => $base]]) . "'\n{$llm}\n");
    Config::load($dir . '/config.ini');
};
$local = 'http://' . $addr . '/v1';
$price = 'prices=\'{"m":{"in":1,"cached":0.5,"out":10}}\'' . "\n";
$one = (400 * 1 + 600 * 0.5 + 100 * 10) / 1e6;
$pdo = Database::pdo();
$uid = (int)$pdo->query("SELECT id FROM base_users WHERE enabled = '1' ORDER BY id LIMIT 1")->fetchColumn();
$ask = static fn(string $q): array => LlmClient::chat(['messages' => [['role' => 'user', 'content' => $q]]]);
$row = static fn(int $u): array => $pdo->query("SELECT SUM(CALLS) c, SUM(ERRORS) e, SUM(TOK_IN) i, SUM(TOK_CACHED) h, SUM(TOK_OUT) o, SUM(COST) s FROM base_llm_usage WHERE MODEL = 'm' AND ID_USER = {$u}")->fetch(PDO::FETCH_ASSOC);

$pdo->beginTransaction();
try {
    $pdo->exec('DELETE FROM base_llm_usage');
    $cfg('', $local);
    $r = $ask('hi');
    $w = $row(0);
    $ok($r['ok'] && (int)$w['c'] === 1 && [(int)$w['i'], (int)$w['h'], (int)$w['o']] === [1000, 600, 100] && (float)$w['s'] === 0.0, 'local model without a price: tokens are counted, no money');
    $cfg($price, $local);
    $r = $ask('hi');
    $ok($r['ok'] && $near((float)$r['usage']['cost'], $one) && $near(round((float)$row(0)['s'], 9), $one), 'a priced call returns and stores its cost');
    $r = LlmClient::chatStream(['messages' => [['role' => 'user', 'content' => 'hi']]], static function (): void {
    });
    $ok($r['ok'] && $r['usage']['in'] === 1000 && (int)$row(0)['c'] === 3, 'a streamed answer is counted');
    $r = LlmClient::chatStream(['messages' => [['role' => 'user', 'content' => 'silent']]], static function (): void {
    });
    $ok($r['ok'] && $r['usage']['in'] > 0 && $r['usage']['out'] > 0, 'a stream without usage is estimated, not free');
    $r = $ask('fail');
    $w = $row(0);
    $ok(!$r['ok'] && (int)$w['e'] === 1 && (int)$w['c'] === 5, 'a failed call is counted as an error');

    // limits
    $cfg($price . 'limit_day=0.000001', $local);
    $before = (int)$row(0)['c'];
    $r = $ask('hi');
    $s = LlmClient::chatStream(['messages' => [['role' => 'user', 'content' => 'hi']]], static function (): void {
    });
    $ok(!$r['ok'] && !$s['ok'] && $r['error'] === t('llm.usage.err.limit_day') && (int)$row(0)['c'] === $before, 'day limit reached: nothing is sent');
    $cfg('limit_day=0.000001', $local);
    $ok($ask('hi')['ok'], 'a local model without a price works past the limit');
    $cfg($price . 'limit_user_day=' . sprintf('%.7F', $one), $local);
    $own = static fn() => Auth::runAs($uid, static fn(): array => $ask('hi'));
    $ok($ask('hi')['ok'] && $own()['ok'] && !$own()['ok'], "user limit counts only that user's calls");
    $ok($ask('hi')['ok'], 'background jobs are not stopped by a user limit');
    $pdo->exec("UPDATE base_llm_usage SET DAY = DATE_SUB('" . date('Y-m-01') . "', INTERVAL 1 DAY)");
    $ok($own()['ok'], 'a new month starts from zero');

    // settings
    $cfg('', 'https://203.0.113.10/v1');
    $ok($refused(['limit_day' => '1']), 'a limit is refused while an external model has no price');
    $ok(LlmUsage::blockReason(['api_base' => 'https://203.0.113.10/v1'], 'm') === '', 'no limits: an unpriced external model works');
    LlmUsage::save(['limit_day' => '1,5', 'prices' => [['model' => 'm', 'in' => '1', 'out' => '2', 'cached' => '']]]);
    $ok(LlmUsage::limits()['limit_day'] === 1.5 && LlmUsage::prices()['m']['cached'] === 1.0, 'settings are saved, comma is a decimal point');
    $ok(LlmUsage::blockReason(['api_base' => 'https://203.0.113.10/v1'], 'other') !== '', 'with a limit an unpriced external model is stopped');
    $ok($refused(['limit_day' => '-1']) && $refused(['prices' => [['model' => 'm', 'in' => 'x', 'out' => '1']]])
        && $refused(['prices' => [['model' => 'm', 'in' => '1', 'out' => '1', 'peak_hours' => 'nights']]]), 'bad numbers and hours are refused');
} finally {
    $pdo->rollBack();
    Config::load($real);
    proc_terminate($srv);
    foreach (array_merge(glob($dir . '/modules/*') ?: [], glob($dir . '/*.*') ?: []) as $f) {
        @unlink($f);
    }
    @rmdir($dir . '/modules');
    @rmdir($dir);
}
echo $failed === 0 ? "All checks passed\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
