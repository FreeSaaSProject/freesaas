#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Answer quality with different memory search methods, on the sample already indexed by longmemeval.php.
 * Public data only. Paid: stops when the cost, counted at peak prices, reaches the cap.
 *
 *   php bin/memory-lab/answers.php prepare <dataset.json> <retrieval-run.json> <dir>
 *   php bin/memory-lab/answers.php run <dir> <shard> <shards> <cap-usd-per-shard> [questions=all]
 *   php bin/memory-lab/answers.php report <dir>
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
ini_set('memory_limit', '4G');
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

const VARIANTS = ['none', 'fulltext', 'lexical', 'dense', 'hybrid', 'oracle'];
const PROFILE = 'deepseek';
const ANSWER_MODEL = 'deepseek-flash';
const JUDGE_MODEL = 'deepseek-v4-pro';
const PRICES = ['deepseek-flash' => [0.3, 1.2], 'deepseek-v4-pro' => [1.32, 3.96]]; // USD per 1M tokens, peak, cache miss
$cmd = $argv[1] ?? '';

if ($cmd === 'prepare') {
    [$dataset, $run, $dir] = [$argv[2], $argv[3], $argv[4]];
    $ids = array_flip(array_column(json_decode((string)file_get_contents($run), true)['rows'], 'id'));
    $sample = [];
    foreach (json_decode((string)file_get_contents($dataset), true, 512, JSON_THROW_ON_ERROR) as $q) {
        if (isset($ids[$q['question_id']])) {
            $gold = [];
            foreach ($q['answer_session_ids'] as $sid) {
                $i = array_search($sid, $q['haystack_session_ids'], true);
                foreach ($i === false ? [] : $q['haystack_sessions'][$i] as $m) {
                    $gold[] = ['dt' => (int)strtotime((string)preg_replace('/\s*\(\w+\)\s*/', ' ', $q['haystack_dates'][$i])), 'role' => $m['role'], 'chat_title' => '', 'body' => $m['content']];
                }
            }
            $sample[] = ['id' => $q['question_id'], 'type' => $q['question_type'], 'question' => $q['question'], 'answer' => (string)$q['answer'], 'date' => $q['question_date'], 'gold' => $gold];
        }
    }
    @mkdir($dir, 0700);
    file_put_contents($dir . '/sample.json', json_encode($sample, JSON_UNESCAPED_UNICODE));
    echo count($sample), " questions\n";
    exit;
}

$dir = $argv[2] ?? '';
$sample = json_decode((string)file_get_contents($dir . '/sample.json'), true);

if ($cmd === 'run') {
    [$shard, $shards, $cap, $max] = [(int)$argv[3], (int)$argv[4], (float)$argv[5], (int)($argv[6] ?? 0)];
    $mainDb = Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
    Database::pdo()->exec('USE freesaas_memlab');
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS base_projects LIKE `{$mainDb}`.base_projects");
    $file = "{$dir}/shard-{$shard}.jsonl";
    $done = [];
    $spent = 0.0;
    foreach (glob($dir . '/shard-*.jsonl') ?: [] as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            $done[$r['id'] . $r['variant']] = true;
            $spent += $f === $file ? $r['cost_peak'] : 0.0;
        }
    }
    $ask = static function (string $model, string $system, string $user, int $maxTokens) use (&$spent): array {
        for ($try = 1; ; $try++) {
            $t = microtime(true);
            $r = LlmClient::chat([
                'model' => $model,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                'temperature' => 0,
                'max_tokens' => $maxTokens,
                'stream' => false,
                'thinking' => ['type' => 'disabled'],
            ], ['profile' => PROFILE, 'timeout' => 120]);
            $text = trim((string)($r['data']['choices'][0]['message']['content'] ?? ''));
            $u = LlmClient::usageFromResponse(is_array($r['data']) ? $r['data'] : []);
            $cost = ($u['prompt_tokens'] * PRICES[$model][0] + $u['completion_tokens'] * PRICES[$model][1]) / 1e6;
            $spent += $cost;
            if ($r['ok'] && $text !== '') {
                return ['text' => $text, 'in' => $u['prompt_tokens'], 'out' => $u['completion_tokens'], 'cost' => $cost, 'ms' => (int)((microtime(true) - $t) * 1000)];
            }
            if ($try === 3) {
                throw new RuntimeException('LLM: ' . $r['error']);
            }
            sleep(3 * $try);
        }
    };
    foreach ($sample as $n => $q) {
        if ($n % $shards !== $shard || ($max > 0 && $n >= $max)) {
            continue;
        }
        $search = new MemSearch(MemScope::forJob(1000 + (int)hexdec(substr(sha1((string)$q['id']), 0, 6))));
        foreach (VARIANTS as $v) {
            if (isset($done[$q['id'] . $v])) {
                continue;
            }
            if ($spent >= $cap) {
                fwrite(STDERR, "cap reached\n");
                exit(3);
            }
            $found = $v === 'none' ? [] : ($v === 'oracle' ? $q['gold'] : MemContext::pick($search->search((string)$q['question'], ['method' => $v, 'limit' => 30])));
            $a = $ask(ANSWER_MODEL, 'You are a personal assistant of the user. Today is ' . $q['date'] . '. Answer briefly. If the answer depends on facts about the user that you do not have, say that you do not know.' . MemContext::fragments($found), (string)$q['question'], 500);
            $j = $ask(JUDGE_MODEL, 'You grade answers. Reply with one word: yes or no.', "Question:\n{$q['question']}\n\n" . ($q['type'] === 'single-session-preference' ? 'Rubric of a good personalized answer' : 'Correct answer') . ":\n{$q['answer']}\n\nAnswer to grade:\n{$a['text']}\n\n"
                . ($q['type'] === 'single-session-preference' ? 'Does the answer use the user\'s personal information correctly, in the spirit of the rubric? Not every point is required.' : 'Does the answer contain the correct answer or an equivalent of it? If it gives an outdated value next to the current one, it is still correct. Ignore hedging, remarks about missing details and extra words: only the presence of the correct answer matters. If only a part of the required facts is given, it is not correct.'), 5);
            file_put_contents($file, json_encode(['id' => $q['id'], 'type' => $q['type'], 'variant' => $v, 'ok' => preg_match('/^\W*yes/i', $j['text']) ? 1 : 0, 'judge' => $j['text'], 'text' => $a['text'], 'in' => $a['in'], 'out' => $a['out'], 'ms' => $a['ms'], 'cost_peak' => round($a['cost'] + $j['cost'], 6), 'answer_cost_peak' => round($a['cost'], 6)], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        }
    }
    printf("shard %d done, up to $%.4f\n", $shard, $spent);
    exit;
}

$by = [];
$cost = 0.0;
foreach (glob($dir . '/shard-*.jsonl') ?: [] as $f) {
    foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $r = json_decode($line, true);
        $by[$r['variant']][$r['id']] = $r;
        $cost += $r['cost_peak'];
    }
}
$types = array_values(array_unique(array_column($sample, 'type')));
printf("%-9s %3s %6s %8s %8s  %s\n", 'variant', 'n', 'ok', 'tok in', 'ms med', implode(' ', array_map(static fn(string $t): string => substr($t, -14), $types)));
foreach (VARIANTS as $v) {
    $r = $by[$v] ?? [];
    if ($r === []) {
        continue;
    }
    $ms = array_column($r, 'ms');
    sort($ms);
    $line = [];
    foreach ($types as $t) {
        $x = array_column(array_filter($r, static fn(array $i): bool => $i['type'] === $t), 'ok');
        $line[] = str_pad(array_sum($x) . '/' . count($x), min(14, strlen($t)));
    }
    printf("%-9s %3d %6.3f %8d %8d  %s\n", $v, count($r), array_sum(array_column($r, 'ok')) / count($r), array_sum(array_column($r, 'in')) / count($r), $ms[intdiv(count($ms), 2)], implode(' ', $line));
}
mt_srand(1);
foreach ([['hybrid', 'none'], ['hybrid', 'fulltext'], ['hybrid', 'lexical'], ['hybrid', 'dense'], ['oracle', 'hybrid']] as [$a, $b]) {
    $d = [];
    foreach (array_intersect_key($by[$a] ?? [], $by[$b] ?? []) as $id => $r) {
        $d[] = $r['ok'] - $by[$b][$id]['ok'];
    }
    if (($n = count($d)) < 2) {
        continue;
    }
    $m = [];
    for ($i = 0; $i < 10000; $i++) {
        $s = 0;
        for ($k = 0; $k < $n; $k++) {
            $s += $d[mt_rand(0, $n - 1)];
        }
        $m[] = $s / $n;
    }
    sort($m);
    printf("%s - %s: %+.3f [%+.3f .. %+.3f]\n", $a, $b, array_sum($d) / $n, $m[250], $m[9749]);
}
printf("cost at peak prices: $%.4f\n", $cost);
