<?php
declare(strict_types=1);

/** Embeddings from a model server on this machine (Ollama API). History never leaves the host here. */
final class MemEmbed
{
    public const DIM = 1024;

    public static function model(): string
    {
        return (string)Config::get('memory', 'embed_model', 'qwen3-embedding:0.6b');
    }

    /** @return list<float> */
    public static function query(string $text, string $model): array
    {
        $instruct = stripos($model, 'qwen3') !== false
            ? "Instruct: Given a user message, retrieve past conversation fragments that help answer it\nQuery: "
            : '';

        return self::embed([$instruct . $text], $model)[0];
    }

    /** @param list<string> $texts @return list<list<float>> unit vectors */
    public static function embed(array $texts, string $model): array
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
        if ($code !== 200 || !is_array($d['embeddings'] ?? null) || count($d['embeddings']) !== count($texts)) {
            throw new RuntimeException('Embedding server unavailable (HTTP ' . $code . ')');
        }
        $out = [];
        foreach ($d['embeddings'] as $v) {
            $v = array_map('floatval', array_slice($v, 0, self::DIM));
            $norm = sqrt(array_sum(array_map(static fn(float $x): float => $x * $x, $v))) ?: 1.0;
            $out[] = array_map(static fn(float $x): float => $x / $norm, $v);
        }

        return $out;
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
