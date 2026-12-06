<?php
declare(strict_types=1);

/**
 * Registry of file-statement adapters (PSB CSV, 1C ClientBank, Tochka CSV, …).
 *
 * Each format: sniff(raw) → bool, parse(raw) → normalized pack for ingestNormalized.
 */
final class BankStatementFormats
{
    /** @var array<string,array<string,mixed>> */
    private static array $formats = [];

    /**
     * @param array{
     *   label_key:string,
     *   extensions:list<string>,
     *   sniff:callable(string):bool,
     *   parse:callable(string):array,
     *   day_slack?:int,
     *   skip_purpose?:bool
     * } $meta
     */
    public static function register(string $id, array $meta): void
    {
        $id = strtolower(trim($id));
        if ($id === '' || !isset($meta['sniff'], $meta['parse'], $meta['label_key'])) {
            return;
        }
        $ext = [];
        foreach ((array)($meta['extensions'] ?? []) as $e) {
            $e = strtolower(ltrim(trim((string)$e), '.'));
            if ($e !== '') {
                $ext[] = $e;
            }
        }
        self::$formats[$id] = [
            'id' => $id,
            'label_key' => (string)$meta['label_key'],
            'extensions' => $ext !== [] ? array_values(array_unique($ext)) : ['csv'],
            'sniff' => $meta['sniff'],
            'parse' => $meta['parse'],
            'day_slack' => max(0, min(31, (int)($meta['day_slack'] ?? 3))),
            'skip_purpose' => !empty($meta['skip_purpose']),
        ];
    }

    /** @return list<string> */
    public static function ids(): array
    {
        self::collectFormatsFromEventBus();
        return array_keys(self::$formats);
    }

    /**
     * @return list<array{id:string,label:string}>
     */
    public static function options(): array
    {
        self::collectFormatsFromEventBus();
        $out = [];
        foreach (self::$formats as $id => $meta) {
            $out[] = [
                'id' => $id,
                'label' => t((string)$meta['label_key']),
            ];
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function meta(string $id): ?array
    {
        self::collectFormatsFromEventBus();
        $id = strtolower(trim($id));
        return self::$formats[$id] ?? null;
    }

    public static function has(string $id): bool
    {
        return self::meta($id) !== null;
    }

    /** EventBus banks.statement_formats → register payloads. */
    public static function collectFormatsFromEventBus(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (!class_exists('EventBus', false)) {
            return;
        }
        $payload = EventBus::emit('banks.statement_formats', ['formats' => []]);
        $list = is_array($payload['formats'] ?? null) ? $payload['formats'] : [];
        foreach ($list as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            self::register((string)$row['id'], $row);
        }
    }

    /** Comma-joined accept= for file inputs (e.g. ".csv,.txt,text/csv,text/plain"). */
    public static function acceptAttr(): string
    {
        self::collectFormatsFromEventBus();
        $ext = [];
        foreach (self::$formats as $meta) {
            foreach ((array)$meta['extensions'] as $e) {
                $ext[$e] = '.' . $e;
            }
        }
        $parts = array_values($ext);
        $parts[] = 'text/csv';
        $parts[] = 'text/plain';
        return implode(',', $parts);
    }

    /** First matching format id, or null. */
    public static function sniff(string $raw): ?string
    {
        self::collectFormatsFromEventBus();
        foreach (self::$formats as $id => $meta) {
            $fn = $meta['sniff'];
            if (is_callable($fn) && (bool)$fn($raw)) {
                return $id;
            }
        }
        return null;
    }

    /**
     * @return array{
     *   account_number:string,
     *   closing_balance:?float,
     *   opening_balance:?float,
     *   period_from:string,
     *   period_to:string,
     *   txs:list<array<string,mixed>>
     * }
     */
    public static function parse(string $id, string $raw): array
    {
        $meta = self::meta($id);
        if ($meta === null || !is_callable($meta['parse'])) {
            throw new InvalidArgumentException(t('banks.import.err.format'));
        }
        $parsed = ($meta['parse'])($raw);
        if (!is_array($parsed) || !isset($parsed['txs']) || !is_array($parsed['txs'])) {
            throw new InvalidArgumentException(t('banks.import.err.format'));
        }
        return $parsed;
    }

    public static function daySlack(string $id): int
    {
        $meta = self::meta($id);
        return $meta !== null ? (int)$meta['day_slack'] : 3;
    }

    public static function usesSkipPurpose(string $id): bool
    {
        $meta = self::meta($id);
        return $meta !== null && !empty($meta['skip_purpose']);
    }
}
