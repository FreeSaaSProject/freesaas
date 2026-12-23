<?php
declare(strict_types=1);

/**
 * Live platform health for the advisor: one `Health::run()` per request, turned into advisor items.
 * Severity map: fail -> danger, degraded -> warn. The header counts and the list of all checks come from
 * the same report, so they cannot disagree.
 *
 * Human wording for a check is optional: add lang keys `advisor.health.check.<check id>.title|why|risk`
 * (any module's lang file); without them a generic title is shown and the raw message goes to `detail`.
 */
final class AdvisorHealth
{
    /** Checks that a cheap provider already reports (avoid duplicate items). */
    private const SKIP = ['platform.cron_stale', 'platform.agent_token'];

    /** @var array<string,mixed>|null */
    private static $report = null;

    /** @return array<string,mixed> Health::run() report, cached for the request */
    public static function report(): array
    {
        if (self::$report === null) {
            try {
                self::$report = Health::run(null);
            } catch (Throwable $e) {
                error_log('[advisor] health failed: ' . $e->getMessage());
                self::$report = ['status' => 'fail', 'summary' => [], 'checks' => []];
            }
        }
        return self::$report;
    }

    /** Translated text for an optional per-check key, or '' when the catalog has none. */
    private static function human(string $checkId, string $part): string
    {
        $key = 'advisor.health.check.' . $checkId . '.' . $part;
        $text = t($key);
        return $text === $key ? '' : $text;
    }

    /**
     * @return list<array<string,mixed>> raw (not yet normalized) advisor items
     */
    public static function items(): array
    {
        $h = self::report();
        $items = [];
        foreach ((array)($h['checks'] ?? []) as $c) {
            $status = (string)($c['status'] ?? '');
            $cid = (string)($c['id'] ?? '');
            if (($status !== 'fail' && $status !== 'degraded') || in_array($cid, self::SKIP, true)) {
                continue;
            }
            $meta = is_array($c['meta'] ?? null) ? $c['meta'] : [];
            $hint = (string)($meta['fixbook'] ?? $meta['runbook'] ?? $meta['hint'] ?? '');
            $detail = (string)($c['message'] ?? '');
            if ($hint !== '') {
                $detail .= ($detail !== '' ? ' · ' : '') . $hint;
            }
            $title = self::human($cid, 'title');
            $why = self::human($cid, 'why');
            $risk = self::human($cid, 'risk');
            $items[] = [
                'id' => 'health:' . $cid,
                'owner' => (string)($c['module'] ?? 'core'),
                'severity' => $status === 'fail' ? 'danger' : 'warn',
                'title' => $title !== '' ? $title : t('advisor.health.item_title', ['check' => $cid]),
                'detail' => $detail,
                'why' => $why !== '' ? $why : t('advisor.health.why'),
                'risk' => $risk !== '' ? $risk : t($status === 'fail' ? 'advisor.health.risk_fail' : 'advisor.health.risk_degraded'),
                'href' => '/modules',
            ];
        }
        if ((string)($h['status'] ?? '') === 'ok') {
            $summary = is_array($h['summary'] ?? null) ? $h['summary'] : [];
            $items[] = [
                'id' => 'health:summary',
                'owner' => 'core',
                'severity' => 'ok',
                'title' => t('advisor.health.ok_title', ['n' => (string)(int)($summary['ok'] ?? 0)]),
                'detail' => t('advisor.health.ok_detail'),
                'href' => '/modules',
            ];
        }
        return $items;
    }

    /**
     * All checks for the "all checks" list (id, module, status, message).
     *
     * @return list<array{id:string,module:string,status:string,message:string,title:string}>
     */
    public static function checks(): array
    {
        $out = [];
        foreach ((array)(self::report()['checks'] ?? []) as $c) {
            $cid = (string)($c['id'] ?? '');
            $out[] = [
                'id' => $cid,
                'module' => (string)($c['module'] ?? ''),
                'status' => (string)($c['status'] ?? ''),
                'message' => (string)($c['message'] ?? ''),
                'title' => self::human($cid, 'title'),
            ];
        }
        return $out;
    }
}
