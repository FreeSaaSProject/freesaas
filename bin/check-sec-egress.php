#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/security")) {
    echo "SKIP modules/security is not on disk\n";
    exit(0);
}
if (!is_dir(dirname(__DIR__) . "/modules/llm")) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}

/**
 * AI egress control (module `security`) and its wiring: LlmClient announces `llm.request.guard`, the
 * module decides. No network: blocking happens before any request is built. The config is swapped for a
 * temp file (restored in finally); journal rows are written inside a transaction that is rolled back.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/modules/llm/lib/LlmConfig.php';
require_once dirname(__DIR__) . '/modules/llm/lib/LlmUsage.php';
require_once dirname(__DIR__) . '/modules/llm/lib/LlmClient.php';
foreach (['SecurityEventsRepository', 'DataClass', 'DataPatterns', 'DataMap', 'AiEgress', 'SecurityListeners'] as $lib) {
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
$root = dirname(__DIR__);

(require $root . '/modules/security/migrations/001_create_security_events.php')(Database::pdo());

$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-egress-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
/** Write a temp config: first arg is the [security] section, second the [llm] section. */
$cfg = static function (string $security, string $llm = '') use ($tmp): void {
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n[security]\n" . $security . "\n[llm]\n" . $llm . "\n");
    Config::load($tmp . '/config.ini');
};
$ext = 'https://203.0.113.10/v1/chat/completions';
$health = ['messages' => [['role' => 'user', 'content' => 'Диагноз: гастрит. Пациент Иванов, ivan@example.com']]];
$persOnly = ['messages' => [['role' => 'user', 'content' => 'Напишите клиенту ivan@example.com про запись']]];
$clean = ['messages' => [['role' => 'user', 'content' => 'Составь расписание на неделю']]];

$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    // off / absent / invalid = legacy
    $cfg('');
    $r = AiEgress::evaluate($health, ['url' => $ext]);
    $assert($r['allow'] && $r['classes'] === [] && $r['payload'] === $health && $r['mode'] === 'off', 'off (absent): nothing scanned, request untouched');
    $cfg('ai_egress_mode=bogus');
    $assert(AiEgress::mode() === 'off', 'invalid mode falls back to off');
    $g = AiEgress::guardLlm($health, ['id' => 'x', 'api_base' => $ext]);
    $assert($g['allow'] && $g['body'] === $health, 'guardLlm: off lets the body through unchanged');

    // destinations
    $cfg('ai_egress_mode=observe' . "\n" . 'ai_egress_trusted_hosts=llm.clinic.example,.trusted.example');
    $assert(AiEgress::isLocalDestination('http://127.0.0.1:8000/v1/chat/completions'), 'local: loopback');
    $assert(AiEgress::isLocalDestination('http://192.168.1.50:11434/v1/chat/completions'), 'local: RFC1918 address');
    $assert(AiEgress::isLocalDestination('http://llm/v1/chat/completions'), 'local: single-label intranet name');
    $assert(AiEgress::isLocalDestination('http://gpu.clinic.local/v1'), 'local: *.local');
    $assert(AiEgress::isLocalDestination('https://llm.clinic.example/v1'), 'local: trusted host');
    $assert(AiEgress::isLocalDestination('https://a.trusted.example/v1'), 'local: trusted suffix');
    $assert(!AiEgress::isLocalDestination($ext), 'external: public IP');
    $assert(!AiEgress::isLocalDestination('not a url'), 'external: garbage is never local');

    // observe: journal, never block
    $r = AiEgress::evaluate($health, ['url' => $ext]);
    $assert($r['allow'] === true && ($r['verdict'] ?? '') === 'would_block' && isset($r['classes']['health']), 'observe: external health data is flagged but allowed');
    $r = AiEgress::evaluate($clean, ['url' => $ext]);
    $assert($r['allow'] && $r['classes'] === [] && !isset($r['verdict']), 'observe: clean request produces no finding');

    // enforce by content
    $cfg('ai_egress_mode=enforce');
    $r = AiEgress::evaluate($health, ['url' => $ext]);
    $assert($r['allow'] === false && ($r['verdict'] ?? '') === 'blocked', 'enforce: health data to an external host is blocked');
    $r = AiEgress::evaluate($health, ['url' => 'http://127.0.0.1:8000/v1']);
    $assert($r['allow'] === true && $r['local'] === true, 'enforce: the same data to a local model server is allowed');
    $r = AiEgress::evaluate(['messages' => [['role' => 'user', 'content' => 'use sk-abcdefghijklmnopqrstuvwxyz012345']]], ['url' => $ext]);
    $assert($r['allow'] === false, 'enforce: a secret to an external host is blocked');
    $r = AiEgress::evaluate($persOnly, ['url' => $ext]);
    $assert($r['allow'] === true && isset($r['classes']['personal']), 'enforce: personal data is not blocked by the default class list');
    $r = AiEgress::evaluate($clean, ['url' => $ext]);
    $assert($r['allow'] === true, 'enforce: clean request passes');

    $cfg("ai_egress_mode=enforce\nai_egress_block_classes=personal,health");
    $r = AiEgress::evaluate($persOnly, ['url' => $ext]);
    $assert($r['allow'] === false, 'enforce: operator can add personal to the block list');

    $cfg("ai_egress_mode=enforce\nai_egress_block_classes=personal,health\nai_egress_action=mask");
    $r = AiEgress::evaluate($persOnly, ['url' => $ext]);
    $assert(
        $r['allow'] === true && $r['masked'] === true && strpos(json_encode($r['payload']), 'ivan@example.com') === false,
        'mask action: personal data is redacted and the request goes on'
    );
    $assert($persOnly['messages'][0]['content'] !== $r['payload']['messages'][0]['content'], 'mask action: original body is not modified in place');
    $r = AiEgress::evaluate($health, ['url' => $ext]);
    $assert($r['allow'] === false, 'mask action: health data cannot be masked and stays blocked');

    // enforce by destination: no recognition needed
    $cfg("ai_egress_mode=enforce\nai_egress_external=deny");
    $evaded = ['messages' => [['role' => 'user', 'content' => 'д и а г н о з : г а с т р и т ; почта i v a n @ e x a m p l e . c o m']]];
    $r = AiEgress::evaluate($evaded, ['url' => $ext]);
    $assert($r['allow'] === false && $r['classes'] === [] && $r['reason'] === 'external destination denied', 'external=deny: text that evades every pattern is still blocked');
    $r = AiEgress::evaluate($clean, ['url' => $ext]);
    $assert($r['allow'] === false, 'external=deny: even a harmless request does not leave');
    $r = AiEgress::evaluate($health, ['url' => 'http://127.0.0.1:8000/v1']);
    $assert($r['allow'] === true, 'external=deny: a local model server keeps working');
    $cfg("ai_egress_mode=enforce\nai_egress_external=deny\nai_egress_trusted_hosts=203.0.113.10");
    $r = AiEgress::evaluate($clean, ['url' => $ext]);
    $assert($r['allow'] === true, 'external=deny: a trusted host is treated as local');
    $cfg("ai_egress_mode=enforce\nai_egress_external=deny\nai_egress_action=mask");
    $r = AiEgress::evaluate($persOnly, ['url' => $ext]);
    $assert($r['allow'] === false, 'external=deny: masking never turns a denied destination into an allowed one');
    $cfg("ai_egress_mode=observe\nai_egress_external=deny");
    $r = AiEgress::evaluate($clean, ['url' => $ext]);
    $assert($r['allow'] === true && ($r['verdict'] ?? '') === 'would_block', 'external=deny in observe: reported, not blocked');

    // hook veto and failure behaviour
    $cfg('ai_egress_mode=enforce');
    $veto = EventBus::without(['ai.egress.check'], static function () use ($clean): array {
        EventBus::on('ai.egress.check', static function ($p) {
            $p['allow'] = false;
            $p['reason'] = 'contract';

            return $p;
        });

        return AiEgress::evaluate($clean, ['url' => 'http://127.0.0.1:8000/v1']);
    });
    $assert($veto['allow'] === false && $veto['reason'] === 'contract', 'hook: ai.egress.check can veto even a local destination');
    $boom = static function (): array {
        return EventBus::without(['ai.egress.check'], static function (): array {
            EventBus::on('ai.egress.check', static function ($p) {
                throw new RuntimeException('listener failed');
            });

            return AiEgress::evaluate(['messages' => [['role' => 'user', 'content' => 'hi']]], ['url' => 'https://203.0.113.10/v1']);
        });
    };
    $prevLog = ini_set('error_log', '/dev/null');
    $f = $boom();
    $assert($f['allow'] === false, 'fail closed: an internal error in enforce mode blocks the request');
    $cfg('ai_egress_mode=observe');
    $f = $boom();
    $assert($f['allow'] === true, 'fail open: the same error in observe mode lets the request go');
    if ($prevLog !== false) {
        ini_set('error_log', (string)$prevLog);
    }

    // guard + journal: content never reaches the journal
    $cfg('ai_egress_mode=enforce');
    $gb = AiEgress::guardLlm($health, ['id' => 'ext', 'api_base' => $ext], 'Check::probe');
    $assert($gb['allow'] === false && $gb['error'] !== '' && $gb['body'] === $health, 'guardLlm: blocked result carries a message and the untouched body');
    $rows = SecurityEventsRepository::list(['type' => 'ai.egress'], ['limit' => 20])['items'];
    $mine = array_values(array_filter($rows, static fn (array $x): bool => ($x['data']['purpose'] ?? '') === 'Check::probe'));
    $assert(count($mine) === 1 && $mine[0]['severity'] === 'alert', 'guardLlm: one alert row for a block');
    $blob = json_encode($mine, JSON_UNESCAPED_UNICODE);
    $assert(strpos((string)$blob, 'ivan@example.com') === false && strpos((string)$blob, 'гастрит') === false, 'journal: row carries class counts, never content');
    $assert(($mine[0]['data']['host'] ?? '') === '203.0.113.10' && ($mine[0]['data']['verdict'] ?? '') === 'blocked', 'journal: destination host and verdict recorded');

    // LlmClient wiring: the client announces, the module decides; blocked before any request is built
    $cfg(
        'ai_egress_mode=enforce',
        'profiles={"ext":{"label":"X","api_key":"k-test","api_base":"' . $ext . '","model_chat":"m","enabled":true}}' . "\ndefault_profile=ext"
    );
    $seen = [];
    EventBus::without(['llm.request.guard'], static function () use (&$seen, $health, &$assert): void {
        EventBus::on('llm.request.guard', static function ($p) use (&$seen) {
            $seen[] = $p;

            return $p;
        });
        EventBus::on('llm.request.guard', [SecurityListeners::class, 'onLlmGuard']);
        $res = LlmClient::chat($health + ['model' => 'm'], ['profile' => 'ext', 'purpose' => 'probe.chat']);
        $assert($res['ok'] === false && $res['error'] === t('security.egress.blocked'), 'LlmClient::chat: egress block returns an error without a request');
        $res = LlmClient::chatStream($health + ['model' => 'm'], null, ['profile' => 'ext']);
        $assert($res['ok'] === false && $res['error'] === t('security.egress.blocked'), 'LlmClient::chatStream: egress block returns an error without a request');
    });
    $assert(count($seen) === 2 && $seen[0]['purpose'] === 'probe.chat' && $seen[0]['profile'] === 'ext' && $seen[0]['api_base'] === $ext, 'llm.request.guard: payload names the profile, destination and purpose');
    $assert(strpos((string)$seen[1]['purpose'], '::') !== false, 'llm.request.guard: purpose falls back to the calling class::method');

    // a masking listener changes what is sent; with no listener nothing changes
    $m = EventBus::without(['llm.request.guard'], static function (): array {
        EventBus::on('llm.request.guard', static function ($p) {
            $p['body']['messages'] = [['role' => 'user', 'content' => 'masked']];

            return $p;
        });
        $r = new ReflectionMethod('LlmClient', 'guard');

        return $r->invoke(null, ['messages' => [['role' => 'user', 'content' => 'x']]], ['id' => 'a', 'api_base' => 'https://x.example/v1'], 'p');
    });
    $assert($m['allow'] === true && $m['body']['messages'][0]['content'] === 'masked', 'LlmClient::guard: a listener may replace the body');
    $plain = EventBus::without(['llm.request.guard'], static function (): array {
        $r = new ReflectionMethod('LlmClient', 'guard');

        return $r->invoke(null, ['k' => 1], ['id' => 'a', 'api_base' => 'https://x.example/v1'], 'p');
    });
    $assert($plain === ['allow' => true, 'body' => ['k' => 1], 'error' => ''], 'LlmClient::guard: no listener, no change');

    // profile fallback
    $two = 'profiles={"main":{"label":"A","api_key":"k1","api_base":"https://203.0.113.10/a","model_chat":"m","enabled":false},'
        . '"other":{"label":"B","api_key":"k2","api_base":"https://203.0.113.11/b","model_chat":"m","enabled":true}}' . "\ndefault_profile=main";
    $cfg('', $two);
    $assert((LlmConfig::resolve(null)['id'] ?? '') === 'other', 'fallback (legacy default): a disabled default falls back to another profile');
    $cfg('', $two . "\nprofile_fallback=0");
    $assert(LlmConfig::resolve(null) === null, 'profile_fallback=0: a disabled default does not re-route to another provider');
    $assert((LlmConfig::resolve('other')['id'] ?? '') === 'other', 'profile_fallback=0: an enabled profile still resolves');
} finally {
    $pdo->rollBack();
    if ($realCfg !== '') {
        Config::load($realCfg);
    }
    @unlink($tmp . '/config.ini');
    @rmdir($tmp . '/modules');
    @rmdir($tmp);
}

// The platform carries no security product code: only generic events.
$leaks = [];
foreach (array_merge(glob($root . '/app/*.php') ?: [], glob($root . '/modules/core/**/*.php') ?: []) as $f) {
    $src = (string)file_get_contents($f);
    if (preg_match('/\b(AiEgress|DataClass|SecurityEvent|SecurityEventsRepository)\b/', $src) === 1) {
        $leaks[] = basename($f);
    }
}
$assert($leaks === [], 'separation: app/ and core do not reference security classes' . ($leaks ? ' (' . implode(', ', $leaks) . ')' : ''));
$client = (string)file_get_contents($root . '/modules/llm/lib/LlmClient.php');
$assert(substr_count($client, 'self::guard(') === 2 && substr_count($client, "EventBus::emit('llm.request.guard'") === 1, 'wiring: chat and chatStream both go through the single llm.request.guard gate');

exit($failed > 0 ? 1 : 0);
