<?php
declare(strict_types=1);

/** Domain error with a machine code (error_code) and HTTP status for AgentHttp. */
final class AiEmpException extends RuntimeException
{
    /** @var string */
    public $codeName;
    /** @var int */
    public $http;

    public function __construct(string $codeName, int $http = 400)
    {
        parent::__construct($codeName);
        $this->codeName = $codeName;
        $this->http = $http;
    }
}

/** Shared helpers for ai_employees (no HTTP, no SQL). */
final class AiEmpSupport
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_ARCHIVED = 'archived';
    /** Statuses that block every operation performed on behalf of the employee. */
    public const BLOCKED_STATUSES = [self::STATUS_PAUSED, self::STATUS_DISABLED, self::STATUS_ARCHIVED];

    public const SOURCE_MANAGER = 'manager_ui';
    public const SOURCE_AGENT = 'agent_mcp';
    public const SOURCE_IMPORT = 'import';

    public const MEMORY_TYPES = [
        'fact', 'observation', 'experience', 'winning_strategy', 'failed_strategy', 'mistake_lesson',
        'preference', 'decision', 'agreement', 'hypothesis', 'self_advice', 'significant_event',
        'experience_summary',
    ];
    public const CONFIDENCE = ['hypothesis', 'plausible', 'confirmed', 'canonical'];
    public const EXEC_STATUSES = [
        'pending', 'running', 'deferred', 'waiting_event', 'waiting_approval', 'done', 'error', 'cancelled',
    ];
    public const APPROVAL_CATEGORIES = ['outreach', 'proposal', 'discount', 'financial', 'contract', 'delete', 'other'];
    public const LINK_TARGETS = ['client', 'crm_company', 'crm_deal', 'ticket', 'goal', 'skill', 'custom'];
    public const METRIC_KINDS = ['manual', 'crm_deals_count', 'crm_deals_amount', 'bi_recipe'];

    public static function now(): int
    {
        return time();
    }

    /** Stable public identity of an employee (does not change with runtime). */
    public static function newUid(): string
    {
        return 'ai-' . bin2hex(random_bytes(6));
    }

    public static function newToken(): string
    {
        return 'fsae_' . bin2hex(random_bytes(24));
    }

    public static function int($v, int $min, int $max, int $def): int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return $def;
        }
        return max($min, min($max, (int)$v));
    }

    /** Trim + cut to $max characters (0 = no cut). */
    public static function str($v, int $max = 0): string
    {
        $s = trim((string)($v ?? ''));
        if ($max > 0 && mb_strlen($s, 'UTF-8') > $max) {
            $s = mb_substr($s, 0, $max, 'UTF-8');
        }
        return $s;
    }

    public static function bool($v): bool
    {
        if (is_string($v)) {
            return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
        }
        return !empty($v);
    }

    public static function json($v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $s === false ? '{}' : $s;
    }

    /** @return array<string,mixed> */
    public static function decode(?string $s): array
    {
        if ($s === null || $s === '') {
            return [];
        }
        $d = json_decode($s, true);
        return is_array($d) ? $d : [];
    }

    /**
     * Request parameters for the current in-process or HTTP call: JSON body wins over query string.
     *
     * @return array<string,mixed>
     */
    public static function input(): array
    {
        $out = array_merge($_GET ?? [], $_POST ?? []);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            $raw = function_exists('request_raw_body') ? request_raw_body() : '';
            if ($raw !== '' && $raw[0] === '{') {
                $body = json_decode($raw, true);
                if (is_array($body)) {
                    $out = array_merge($out, $body);
                }
            }
        }
        return $out;
    }

    /** Tags given as array or comma/space separated string → normalized list (max 20). @return list<string> */
    public static function tags($v): array
    {
        $items = is_array($v) ? $v : (preg_split('/[,;]+/u', (string)($v ?? '')) ?: []);
        $out = [];
        foreach ($items as $t) {
            $t = mb_strtolower(self::str($t, 64), 'UTF-8');
            if ($t !== '' && !in_array($t, $out, true)) {
                $out[] = $t;
            }
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    /** @param list<string> $tags */
    public static function tagsText(array $tags): string
    {
        return mb_substr(implode(' ', $tags), 0, 500, 'UTF-8');
    }

    /** Escape a string for LIKE with the default escape character. */
    public static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }
}
