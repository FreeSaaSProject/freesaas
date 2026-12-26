<?php
declare(strict_types=1);

/**
 * What LLM requests cost: counts every LlmClient call in base_llm_usage, prices it by model and stops
 * paid requests once a day or month limit is reached. Money is USD, prices are per 1M tokens.
 * Local models without a price are counted in tokens only and are never stopped.
 */
final class LlmUsage
{
    /** [llm] keys => who and when the limit covers. */
    public const LIMITS = ['limit_day', 'limit_month', 'limit_user_day', 'limit_user_month'];

    public static function ready(): bool
    {
        return Database::tableExists('base_llm_usage');
    }

    // ---- settings -------------------------------------------------------------------------

    /** @return array<string,array{in:float,cached:float,out:float,peak:float,peak_hours:string}> by model */
    public static function prices(): array
    {
        $out = [];
        foreach ((array)json_decode((string)Config::get('llm', 'prices', ''), true) as $model => $p) {
            if (is_array($p)) {
                $out[(string)$model] = [
                    'in' => (float)($p['in'] ?? 0),
                    'cached' => (float)($p['cached'] ?? $p['in'] ?? 0),
                    'out' => (float)($p['out'] ?? 0),
                    'peak' => max(1.0, (float)($p['peak'] ?? 1)),
                    'peak_hours' => (string)($p['peak_hours'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /** @return array<string,float> 0 = no limit */
    public static function limits(): array
    {
        $out = [];
        foreach (self::LIMITS as $k) {
            $out[$k] = max(0.0, (float)Config::get('llm', $k, 0));
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $in limit_* and prices[] rows {model,in,cached,out,peak,peak_hours}; an absent key keeps its value
     */
    public static function save(array $in): void
    {
        $prices = self::prices();
        if (is_array($in['prices'] ?? null)) {
            foreach ($in['prices'] as $row) {
                $model = trim((string)($row['model'] ?? ''));
                if ($model === '') {
                    continue;
                }
                if (trim((string)($row['in'] ?? '')) === '' && trim((string)($row['out'] ?? '')) === '') {
                    unset($prices[$model]);
                    continue;
                }
                $p = ['in' => self::number($row['in'] ?? ''), 'out' => self::number($row['out'] ?? '')];
                $p['cached'] = trim((string)($row['cached'] ?? '')) === '' ? $p['in'] : self::number($row['cached']);
                $hours = trim((string)($row['peak_hours'] ?? ''));
                if ($hours !== '' && self::parseHours($hours) === null) {
                    throw new InvalidArgumentException(t('llm.usage.err.hours', ['value' => $hours]));
                }
                $prices[$model] = $p + ['peak' => max(1.0, self::number($row['peak'] ?? '')), 'peak_hours' => $hours];
            }
        }
        $limits = self::limits();
        foreach (self::LIMITS as $k) {
            if (array_key_exists($k, $in)) {
                $limits[$k] = self::number($in[$k]);
            }
        }
        if (array_sum($limits) > 0) {
            // An unpriced paid model would make the limit a promise nobody keeps.
            $missing = array_diff(self::externalModels(), array_keys($prices));
            if ($missing !== []) {
                throw new InvalidArgumentException(t('llm.usage.err.price_required', ['models' => implode(', ', $missing)]));
            }
        }
        ksort($prices);
        Config::set('llm', 'prices', $prices === [] ? '' : (string)json_encode($prices, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($limits as $k => $v) {
            Config::set('llm', $k, (string)$v);
        }
    }

    /** @param mixed $v */
    private static function number($v): float
    {
        $s = str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim((string)$v));
        if ($s === '') {
            return 0.0;
        }
        if (!is_numeric($s) || (float)$s < 0) {
            throw new InvalidArgumentException(t('llm.usage.err.number', ['value' => (string)$v]));
        }

        return (float)$s;
    }

    /** One month with limits and prices, as JSON callers get it. @return array<string,mixed> */
    public static function overview(string $month, int $userId): array
    {
        $prices = self::prices();

        return [
            'currency' => 'USD',
            'month' => $month,
            'report' => self::report($month . '-01', date('Y-m-t', (int)strtotime($month . '-01'))),
            'limits' => self::limits(),
            'spent' => self::spent($userId),
            'prices' => $prices,
            'unpriced_models' => array_values(array_diff(self::externalModels(), array_keys($prices))),
        ];
    }

    /** Models of enabled profiles that lead outside. @return list<string> */
    public static function externalModels(): array
    {
        $out = [];
        foreach (LlmConfig::listForUi() as $p) {
            if ($p['enabled'] && $p['has_key'] && LlmConfig::isExternalUrl($p['api_base'])) {
                $out[$p['model_chat']] = $p['model_chat'];
            }
        }

        return array_values($out);
    }

    // ---- price ----------------------------------------------------------------------------

    /**
     * "1-5 01:00-04:00, 06:00-10:00" (UTC, ISO week days, days optional) as week days and minute ranges.
     *
     * @return array{days:array{0:int,1:int},ranges:list<array{0:int,1:int}>}|null
     */
    private static function parseHours(string $s): ?array
    {
        if (!preg_match('/^(?:([1-7])-([1-7])\s+)?((?:\d{2}:\d{2}-\d{2}:\d{2})(?:\s*,\s*\d{2}:\d{2}-\d{2}:\d{2})*)$/', trim($s), $m)) {
            return null;
        }
        $ranges = [];
        foreach (preg_split('/\s*,\s*/', $m[3]) ?: [] as $r) {
            sscanf($r, '%d:%d-%d:%d', $h1, $m1, $h2, $m2);
            $ranges[] = [$h1 * 60 + $m1, $h2 * 60 + $m2];
        }

        return ['days' => [(int)($m[1] ?: 1), (int)($m[2] ?: 7)], 'ranges' => $ranges];
    }

    /** @param array{in:float,cached:float,out:float,peak:float,peak_hours:string} $price @param array{in:int,cached:int,out:int} $t */
    public static function cost(array $price, array $t, int $ts): float
    {
        $cost = (max(0, $t['in'] - $t['cached']) * $price['in'] + $t['cached'] * $price['cached'] + $t['out'] * $price['out']) / 1e6;
        $h = $price['peak'] > 1 ? self::parseHours($price['peak_hours']) : null;
        if ($h !== null) {
            $day = (int)gmdate('N', $ts);
            $min = (int)gmdate('G', $ts) * 60 + (int)gmdate('i', $ts);
            foreach ($h['ranges'] as [$from, $to]) {
                if ($day >= $h['days'][0] && $day <= $h['days'][1] && $min >= $from && $min < $to) {
                    return $cost * $price['peak'];
                }
            }
        }

        return $cost;
    }

    /** Tokens of an OpenAI-compatible answer. @param array<string,mixed> $data @return array{in:int,cached:int,out:int} */
    public static function tokens(array $data): array
    {
        $u = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $base = LlmClient::usageFromResponse($data);

        return [
            'in' => $base['prompt_tokens'],
            'cached' => min($base['prompt_tokens'], max(0, (int)($u['prompt_cache_hit_tokens'] ?? $u['prompt_tokens_details']['cached_tokens'] ?? 0))),
            'out' => $base['completion_tokens'],
        ];
    }

    // ---- limit and record -----------------------------------------------------------------

    /** Empty string = the request may go. @param array<string,mixed> $cfg resolved profile */
    public static function blockReason(array $cfg, string $model): string
    {
        $limits = self::limits();
        if (array_sum($limits) <= 0 || !self::ready()) {
            return '';
        }
        $price = self::prices()[$model] ?? null;
        if ($price === null) {
            return LlmConfig::isExternalUrl((string)$cfg['api_base']) ? t('llm.usage.err.price_required', ['models' => $model]) : '';
        }
        if ($price['in'] + $price['out'] <= 0) {
            return '';
        }
        foreach (self::spent(Auth::userId()) as $k => $sum) {
            if ($limits[$k] > 0 && $sum >= $limits[$k]) {
                return t('llm.usage.err.' . $k);
            }
        }

        return '';
    }

    /** Spent so far in the period of each limit. @return array<string,float> */
    public static function spent(int $userId): array
    {
        if (!self::ready()) {
            return array_fill_keys(self::LIMITS, 0.0);
        }
        $st = Database::pdo()->prepare(
            'SELECT SUM(IF(DAY = ?, COST, 0)), SUM(COST), SUM(IF(DAY = ? AND ID_USER = ?, COST, 0)), SUM(IF(ID_USER = ?, COST, 0))
             FROM base_llm_usage WHERE DAY >= ?'
        );
        $st->execute([date('Y-m-d'), date('Y-m-d'), $userId, $userId, date('Y-m-01')]);
        $sums = array_combine(self::LIMITS, array_map('floatval', $st->fetch(PDO::FETCH_NUM)));
        if ($userId < 1) {
            // Background jobs have no user: only the common limits apply.
            $sums['limit_user_day'] = $sums['limit_user_month'] = 0.0;
        }

        return $sums;
    }

    /**
     * Counts one request. Never breaks the call it counts.
     *
     * @param array<string,mixed> $cfg resolved profile
     * @param array{in:int,cached:int,out:int}|null $tokens null = the request failed
     * @return array{in:int,cached:int,out:int,ms:int,cost:float,calls:int,model:string}
     */
    public static function record(array $cfg, string $model, ?array $tokens, float $startedAt): array
    {
        $t = $tokens ?? ['in' => 0, 'cached' => 0, 'out' => 0];
        $ms = (int)round((microtime(true) - $startedAt) * 1000);
        $price = self::prices()[$model] ?? null;
        $cost = $price !== null ? self::cost($price, $t, (int)$startedAt) : 0.0;
        try {
            if (self::ready()) {
                Database::pdo()->prepare(
                    'INSERT INTO base_llm_usage (DAY, ID_USER, PROFILE, MODEL, MODULE, CALLS, ERRORS, TOK_IN, TOK_CACHED, TOK_OUT, COST, MS)
                     VALUES (?,?,?,?,?,1,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE CALLS = CALLS + 1, ERRORS = ERRORS + VALUES(ERRORS), TOK_IN = TOK_IN + VALUES(TOK_IN),
                        TOK_CACHED = TOK_CACHED + VALUES(TOK_CACHED), TOK_OUT = TOK_OUT + VALUES(TOK_OUT), COST = COST + VALUES(COST), MS = MS + VALUES(MS)'
                )->execute([
                    date('Y-m-d'), Auth::userId(), (string)$cfg['id'], mb_substr($model, 0, 100), self::callerModule(),
                    $tokens === null ? 1 : 0, $t['in'], $t['cached'], $t['out'], sprintf('%.8F', $cost), $ms,
                ]);
            }
        } catch (Throwable $e) {
            error_log('[llm usage] ' . $e->getMessage());
        }

        return $t + ['ms' => $ms, 'cost' => $cost, 'calls' => 1, 'model' => $model];
    }

    /** Module whose code asked for the request. */
    private static function callerModule(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $f) {
            $file = str_replace('\\', '/', (string)($f['file'] ?? ''));
            if (in_array(basename($file), ['LlmClient.php', 'LlmUsage.php'], true)) {
                continue;
            }

            return preg_match('#/modules/([a-z0-9_]+)/#', $file, $m) ? $m[1] : '';
        }

        return '';
    }

    /** Several requests as one. @param array<string,mixed> $sum @param array<string,mixed> $one @return array<string,mixed> */
    public static function add(array $sum, array $one): array
    {
        foreach (['in', 'cached', 'out', 'ms', 'cost', 'calls'] as $k) {
            $sum[$k] = ($sum[$k] ?? 0) + ($one[$k] ?? 0);
        }
        $sum['model'] = (string)($one['model'] ?? $sum['model'] ?? '');

        return $sum;
    }

    // ---- report ---------------------------------------------------------------------------

    /** @return array{total:array<string,mixed>,model:list<array<string,mixed>>,user:list<array<string,mixed>>,module:list<array<string,mixed>>,day:list<array<string,mixed>>} */
    public static function report(string $from, string $to): array
    {
        $sum = 'SUM(CALLS) calls, SUM(ERRORS) errors, SUM(TOK_IN) tok_in, SUM(TOK_CACHED) tok_cached, SUM(TOK_OUT) tok_out, SUM(COST) cost, SUM(MS) ms';
        $out = ['total' => [], 'model' => [], 'user' => [], 'module' => [], 'day' => []];
        if (!self::ready()) {
            return $out;
        }
        $read = static function (string $key) use ($sum, $from, $to): array {
            $st = Database::pdo()->prepare(
                "SELECT {$key} k, {$sum} FROM base_llm_usage WHERE DAY BETWEEN ? AND ? GROUP BY k ORDER BY " . ($key === 'DAY' ? 'k DESC' : 'cost DESC, tok_in DESC')
            );
            $st->execute([$from, $to]);

            return array_map(static function (array $r): array {
                $row = ['key' => (string)$r['k'], 'label' => (string)$r['k'], 'cost' => (float)$r['cost']];
                foreach (['calls', 'errors', 'tok_in', 'tok_cached', 'tok_out', 'ms'] as $k) {
                    $row[$k] = (int)$r[$k];
                }

                return $row;
            }, $st->fetchAll(PDO::FETCH_ASSOC));
        };
        $out['total'] = $read("''")[0] ?? [];
        foreach (['model' => 'MODEL', 'user' => 'ID_USER', 'module' => 'MODULE', 'day' => 'DAY'] as $k => $col) {
            $out[$k] = $read($col);
        }
        foreach ($out['user'] as $i => $r) {
            $name = (int)$r['key'] > 0 ? UsersRepository::nameById((int)$r['key']) : t('llm.usage.jobs');
            $out['user'][$i]['label'] = $name !== '' ? $name : '#' . $r['key'];
        }
        foreach ($out['module'] as $i => $r) {
            $name = $r['key'] !== '' ? t($r['key'] . '.module.name') : t('llm.usage.other');
            $out['module'][$i]['label'] = $name !== $r['key'] . '.module.name' ? $name : $r['key'];
        }

        return $out;
    }
}
