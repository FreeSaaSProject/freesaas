#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Retrieval benchmark on a fixed stratified LongMemEval-S sample. Own database, one owner per question.
 *
 *   php bin/memory-lab/longmemeval.php <longmemeval_s_cleaned.json> <out-dir> [per_type=10] [methods=fulltext,lexical]
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
ini_set('memory_limit', '4G');
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

[$file, $out] = [$argv[1] ?? '', $argv[2] ?? ''];
$perType = (int)($argv[3] ?? 10);
$methods = explode(',', $argv[4] ?? 'fulltext,lexical');
$labDb = 'freesaas_memlab';
if (!is_file($file) || !is_dir($out)) {
    fwrite(STDERR, "usage: longmemeval.php <dataset.json> <out-dir> [per_type] [methods]\n");
    exit(1);
}

$mainDb = Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
Database::pdo()->exec("CREATE DATABASE IF NOT EXISTS {$labDb} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
Database::pdo()->exec("USE {$labDb}");
if (Database::pdo()->query('SELECT DATABASE()')->fetchColumn() !== $labDb) {
    exit(1);
}
Database::pdo()->exec("CREATE TABLE IF NOT EXISTS base_projects LIKE `{$mainDb}`.base_projects");
(require dirname(__DIR__, 2) . '/modules/memory/migrations/001_memory_tables.php')(Database::pdo());

$data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$byType = [];
foreach ($data as $q) {
    if (substr((string)$q['question_id'], -4) !== '_abs') {
        $byType[$q['question_type']][] = $q;
    }
}
unset($data);
ksort($byType);
$sample = [];
foreach ($byType as $list) {
    // Order by hash of the id: fixed, independent of file order and of any result.
    usort($list, static fn(array $a, array $b): int => strcmp(sha1('memory-rnd-1' . $a['question_id']), sha1('memory-rnd-1' . $b['question_id'])));
    $sample = array_merge($sample, array_slice($list, 0, $perType));
}
unset($byType);

$pdo = Database::pdo();
$res = [];
$ks = [5, 10, 20];
foreach ($sample as $n => $q) {
    $owner = 1000 + (int)hexdec(substr(sha1((string)$q['question_id']), 0, 6));
    $scope = MemScope::forJob($owner);
    $store = new MemStore($scope);
    $t = microtime(true);
    $have = $pdo->query("SELECT EXT_ID, ID FROM base_mem_chats WHERE OWNER_USER_ID = {$owner}")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($q['haystack_sessions'] as $i => $turns) {
        $ext = substr($i . '-' . $q['haystack_session_ids'][$i], 0, 80);
        if (isset($have[$ext])) {
            continue;
        }
        MemStore::tx(static function () use ($pdo, $store, $owner, $ext, $turns, $q, $i): void {
            $dt = (int)strtotime((string)preg_replace('/\s*\(\w+\)\s*/', ' ', $q['haystack_dates'][$i]));
            $pdo->prepare("INSERT INTO base_mem_chats (OWNER_USER_ID, SOURCE, EXT_ID, DT_CREATE, DT_UPDATE) VALUES (?, 'lme', ?, ?, ?)")->execute([$owner, $ext, $dt, $dt]);
            $chat = (int)$pdo->lastInsertId();
            $st = $pdo->prepare('INSERT INTO base_mem_messages (OWNER_USER_ID, CHAT_ID, EXT_ID, ROLE, CONTENT, DT) VALUES (?,?,?,?,?,?)');
            foreach ($turns as $j => $m) {
                $st->execute([$owner, $chat, (string)$j, $m['role'], $m['content'], $dt]);
                $store->indexMessage((int)$pdo->lastInsertId(), $chat, $m['role'], (string)$m['content'], $dt, true);
            }
        });
    }
    $tIndex = microtime(true) - $t;
    $tEmbed = 0.0;
    if (array_intersect(['dense', 'hybrid'], $methods) !== []) {
        $t = microtime(true);
        MemEmbed::fill($scope);
        $tEmbed = microtime(true) - $t;
    }
    $gold = array_flip($q['answer_session_ids']);
    $ext = array_map(static fn(string $e): string => substr($e, strpos($e, '-') + 1), $pdo->query("SELECT ID, EXT_ID FROM base_mem_chats WHERE OWNER_USER_ID = {$owner}")->fetchAll(PDO::FETCH_KEY_PAIR));
    $search = new MemSearch($scope);
    foreach ($methods as $method) {
        $t = microtime(true);
        $rows = $search->search((string)$q['question'], ['method' => $method, 'limit' => 100]);
        $ms = (microtime(true) - $t) * 1000;
        $sess = [];
        foreach ($rows as $r) {
            $sess[$ext[(int)$r['chat_id']]] = true;
        }
        $sess = array_keys($sess);
        $row = ['id' => $q['question_id'], 'type' => $q['question_type'], 'method' => $method, 'ms' => round($ms, 1), 'mrr' => 0.0, 'index_s' => round($tIndex, 2), 'embed_s' => round($tEmbed, 2)];
        foreach ($sess as $rank => $sid) {
            if (isset($gold[$sid])) {
                $row['mrr'] = 1 / ($rank + 1);
                break;
            }
        }
        foreach ($ks as $k) {
            $found = count(array_filter(array_slice($sess, 0, $k), static fn($x): bool => isset($gold[$x])));
            $row["r{$k}"] = $found / count($gold);
            $row["hit{$k}"] = $found > 0 ? 1 : 0;
        }
        $res[] = $row;
    }
    fwrite(STDERR, sprintf("%d/%d %s index %.1fs embed %.1fs\n", $n + 1, count($sample), $q['question_type'], $tIndex, $tEmbed));
}

$avg = static fn(array $r, string $f): float => array_sum(array_column($r, $f)) / max(1, count($r));
printf("%-9s %-27s %3s %6s %6s %6s %6s %6s %8s\n", 'method', 'type', 'n', 'R@5', 'R@10', 'R@20', 'Hit@5', 'MRR', 'p95 ms');
foreach ($methods as $method) {
    $rows = array_values(array_filter($res, static fn(array $r): bool => $r['method'] === $method));
    $groups = ['ALL' => $rows];
    foreach ($rows as $r) {
        $groups[$r['type']][] = $r;
    }
    foreach ($groups as $g => $r) {
        $ms = array_column($r, 'ms');
        sort($ms);
        printf("%-9s %-27s %3d %6.3f %6.3f %6.3f %6.3f %6.3f %8.0f\n", $method, $g, count($r), $avg($r, 'r5'), $avg($r, 'r10'), $avg($r, 'r20'), $avg($r, 'hit5'), $avg($r, 'mrr'), $ms[(int)ceil(0.95 * count($ms)) - 1]);
    }
}
$c = $pdo->query('SELECT COUNT(*), SUM(LENGTH(BODY)) FROM base_mem_chunks')->fetch(PDO::FETCH_NUM);
printf("chunks %d, text %.1f MB\n", $c[0], $c[1] / 1e6);
$cfg = ['dataset_sha256' => hash_file('sha256', $file), 'per_type' => $perType, 'methods' => $methods, 'embed_model' => MemEmbed::model(), 'commit' => trim((string)shell_exec('git rev-parse --short HEAD')), 'code' => sha1(implode('', array_map('file_get_contents', glob(dirname(__DIR__, 2) . '/modules/memory/lib/*.php') ?: [])))];
$name = $out . '/lme-' . date('Ymd-His') . '-' . substr(sha1((string)json_encode($cfg)), 0, 8) . '.json';
file_put_contents($name, json_encode(['config' => $cfg, 'rows' => $res], JSON_PRETTY_PRINT));
echo $name . "\n";
