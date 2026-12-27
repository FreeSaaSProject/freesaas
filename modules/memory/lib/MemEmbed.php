<?php
declare(strict_types=1);

/**
 * Embeddings from own machines only: an edge host with the service `llm` (workers/plugins/llm) or, when none is registered,
 * a model server in the local network (Ollama API). History never goes to a third party here.
 */
final class MemEmbed
{
    public const DIM = 1024;
    public const SERVICE = 'llm';
    /** What the worker accepts in one call. */
    private const MAX_CHARS = 20000;

    /** @var array<string,list<float>> vectors of questions of this request */
    private static array $queries = [];

    public static function model(): string
    {
        return (string)Config::get('memory', 'embed_model', 'qwen3-embedding:0.6b');
    }

    /** @return list<float> */
    public static function query(string $text, string $model): array
    {
        self::prepare([$text], $model);

        return self::$queries[$model . "\n" . $text];
    }

    /** Several questions in one call of the model server. @param list<string> $texts */
    public static function prepare(array $texts, string $model): void
    {
        $texts = array_values(array_unique(array_filter($texts, static fn(string $t): bool => !isset(self::$queries[$model . "\n" . $t]))));
        if ($texts === []) {
            return;
        }
        $instruct = stripos($model, 'qwen3') !== false
            ? "Instruct: Given a user message, retrieve past conversation fragments that help answer it\nQuery: "
            : '';
        foreach (self::embed(array_map(static fn(string $t): string => $instruct . $t, $texts), $model, 12) as $i => $v) {
            self::$queries[$model . "\n" . $texts[$i]] = $v;
        }
    }

    /** @param list<string> $texts @return list<list<float>> unit vectors */
    public static function embed(array $texts, string $model, int $timeout = 60): array
    {
        $texts = array_map(static fn(string $t): string => mb_substr($t, 0, self::MAX_CHARS, 'UTF-8'), $texts);
        $hosts = EdgeHosts::forService(self::SERVICE);
        $raw = $hosts !== [] ? self::fromHost($hosts, $texts, $model, $timeout) : self::fromServer($texts, $model);
        if (count($raw) !== count($texts)) {
            throw new RuntimeException('Embedding server gave a wrong answer');
        }

        return array_map(static function (array $v): array {
            $v = array_map('floatval', array_slice($v, 0, self::DIM));
            $norm = sqrt(array_sum(array_map(static fn(float $x): float => $x * $x, $v))) ?: 1.0;

            return array_map(static fn(float $x): float => $x / $norm, $v);
        }, $raw);
    }

    /**
     * A registered host that does not answer is not replaced by another server: the search goes by words until it is back.
     *
     * @param list<array<string,mixed>> $hosts @param list<string> $texts @return list<list<float>>
     */
    private static function fromHost(array $hosts, array $texts, string $model, int $timeout): array
    {
        $error = 'no connection';
        foreach ($hosts as $h) {
            $path = EdgeHosts::path($h, self::SERVICE, '/jobs');
            if ($path === null || (int)$h['BACKOFF_UNTIL'] > time()) {
                continue;
            }
            $r = EdgeHostClient::call($h, 'POST', $path, ['op' => 'embed', 'model' => $model, 'texts' => array_map(static fn(string $t): string => mb_scrub($t, 'UTF-8'), $texts)], $timeout);
            if ($r['ok'] && !empty($r['data']['ok'])) {
                if ((int)$h['FAILS'] > 0) {
                    EdgeHosts::noteSuccess((int)$h['ID'], self::SERVICE, ['ok' => true]);
                }

                return array_map(static fn($b): array => array_values((array)unpack('g*', (string)base64_decode((string)$b, true))), array_values((array)($r['data']['vectors'] ?? [])));
            }
            $error = $r['error'] !== '' ? $r['error'] : (string)($r['data']['error'] ?? '');
            if ($r['http'] === 0) {
                EdgeHosts::noteFailure((int)$h['ID'], 'llm: ' . $error);
            }
        }
        throw new RuntimeException('Embedding host unavailable (' . $error . ')');
    }

    /** @param list<string> $texts @return list<list<float>> */
    private static function fromServer(array $texts, string $model): array
    {
        $base = rtrim((string)Config::get('memory', 'embed_base', 'http://127.0.0.1:11434'), '/');
        if (LlmConfig::isExternalUrl($base)) {
            throw new RuntimeException('Embedding server must be local');
        }
        $ch = curl_init($base . '/api/embed');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['model' => $model, 'input' => $texts, 'truncate' => true], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 300,
        ]);
        $r = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $d = is_string($r) ? json_decode($r, true) : null;
        if ($code !== 200 || !is_array($d['embeddings'] ?? null)) {
            throw new RuntimeException('Embedding server unavailable (HTTP ' . $code . ')');
        }

        return array_values($d['embeddings']);
    }

    /** Cron: vectors of messages added since the last run, for every owner. @return array{ok:bool,processed:int,message:string} */
    public static function catchUp(int $seconds = 25): array
    {
        $until = microtime(true) + $seconds;
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT k.OWNER_USER_ID FROM base_mem_chunks k LEFT JOIN base_mem_vectors v ON v.OWNER_USER_ID = k.OWNER_USER_ID AND v.MODEL = ? AND v.CHUNK_ID = k.ID WHERE v.CHUNK_ID IS NULL'
        );
        $st->execute([self::model()]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            try {
                Auth::runAs((int)$uid, static function () use (&$n, $until): void {
                    while (microtime(true) < $until && ($new = self::fill(MemScope::current(), 32)) > 0) {
                        $n += $new;
                    }
                });
            } catch (RuntimeException $e) {
                // A disabled user or no model server now: search by words works meanwhile, the next run tries again.
                return ['ok' => true, 'processed' => $n, 'message' => $e->getMessage()];
            }
        }

        return ['ok' => true, 'processed' => $n, 'message' => $n > 0 ? 'vectors: ' . $n : ''];
    }

    /** @param list<float> $v @return list<string> 16 hex words of sign bits */
    public static function bits(array $v): array
    {
        $s = '';
        for ($i = 0; $i < self::DIM; $i += 4) {
            $n = 0;
            for ($j = 0; $j < 4; $j++) {
                $n = ($n << 1) | (($v[$i + $j] ?? 0.0) > 0 ? 1 : 0);
            }
            $s .= dechex($n);
        }

        return str_split($s, 16);
    }

    /** Embeds chunks that have no vector yet. @return int number of new vectors */
    public static function fill(MemScope $scope, int $max = 0, int $batch = 32, ?string $model = null): int
    {
        $model = $model ?? self::model();
        $pdo = Database::pdo();
        $sel = $pdo->prepare(
            "SELECT k.ID, k.BODY, c.TITLE FROM base_mem_chunks k JOIN base_mem_chats c ON c.ID = k.CHAT_ID AND c.OWNER_USER_ID = k.OWNER_USER_ID
             LEFT JOIN base_mem_vectors v ON v.OWNER_USER_ID = k.OWNER_USER_ID AND v.MODEL = ? AND v.CHUNK_ID = k.ID
             WHERE k.OWNER_USER_ID = ? AND v.CHUNK_ID IS NULL ORDER BY k.ID LIMIT {$batch}"
        );
        $done = 0;
        while ($max === 0 || $done < $max) {
            $sel->execute([$model, $scope->ownerId()]);
            $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $vecs = self::embed(array_map(static fn(array $r): string => trim($r['TITLE'] . "\n" . $r['BODY']), $rows), $model);
            $vals = [];
            $args = [];
            foreach ($rows as $i => $r) {
                $vals[] = '(?,?,?,?,0x' . implode(',0x', self::bits($vecs[$i])) . ',?)';
                array_push($args, $scope->ownerId(), $model, $r['ID'], count($vecs[$i]), pack('g*', ...$vecs[$i]));
            }
            $cols = implode(',', array_map(static fn(int $i): string => 'B' . $i, range(0, 15)));
            $pdo->prepare("INSERT IGNORE INTO base_mem_vectors (OWNER_USER_ID, MODEL, CHUNK_ID, DIM, {$cols}, VEC) VALUES " . implode(',', $vals))->execute($args);
            $done += count($rows);
        }

        return $done;
    }
}
