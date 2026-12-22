<?php
declare(strict_types=1);

/**
 * Security assessment report for an IT department: a readable rendering of SecurityAudit::run().
 * Markdown or JSON; contains settings, counts and file facts only, never content of any data.
 */
final class SecurityReport
{
    /** @param array<string,mixed> $audit SecurityAudit::run() */
    public static function markdown(array $audit): string
    {
        $s = (array)$audit['summary'];
        $profile = SecurityProfiles::get((string)$audit['profile']);
        $lines = [];
        $lines[] = '# ' . t('security.report.title');
        $lines[] = '';
        $lines[] = '- ' . t('security.report.instance') . ': ' . self::cell((string)$audit['instance']);
        $lines[] = '- ' . t('security.report.generated') . ': ' . (string)$audit['generated_at'];
        $lines[] = '- ' . t('security.report.profile') . ': `' . $audit['profile'] . '`' . ($profile !== null ? ' — ' . t((string)$profile['title']) : '')
            . ($audit['applied_profile'] !== $audit['profile'] ? ' (' . t('security.report.applied') . ': `' . $audit['applied_profile'] . '`)' : '');
        $lines[] = '- ' . t('security.report.verdict') . ': **' . t('security.report.verdict.' . $audit['verdict']) . '**';
        $lines[] = '- ' . t('security.report.summary') . ': ' . sprintf('%d ok, %d warn, %d fail, %d info', $s['ok'], $s['warn'], $s['fail'], $s['info']);
        $lines[] = '';

        $open = array_values(array_filter((array)$audit['checks'], static fn (array $c): bool => in_array($c['status'], ['fail', 'warn'], true)));
        $lines[] = '## ' . t('security.report.attention');
        $lines[] = '';
        if ($open === []) {
            $lines[] = t('security.report.attention_none');
            $lines[] = '';
        } else {
            usort($open, static fn (array $a, array $b): int => [$a['status'] === 'fail' ? 0 : 1, $a['area']] <=> [$b['status'] === 'fail' ? 0 : 1, $b['area']]);
            foreach ($open as $c) {
                $lines[] = '- **' . strtoupper((string)$c['status']) . '** `' . $c['id'] . '` — ' . self::cell((string)$c['message'])
                    . (!empty($c['required']) ? ' _(' . t('security.report.required') . ')_' : '');
                if ((string)$c['fix'] !== '') {
                    $lines[] = '  - ' . t('security.report.fix') . ': ' . self::cell((string)$c['fix']);
                }
            }
            $lines[] = '';
        }

        $lines[] = '## ' . t('security.report.all');
        $lines[] = '';
        $lines[] = '| ' . t('security.report.col.status') . ' | ' . t('security.report.col.area') . ' | ID | ' . t('security.report.col.message') . ' |';
        $lines[] = '|---|---|---|---|';
        foreach ((array)$audit['checks'] as $c) {
            $lines[] = '| ' . $c['status'] . ' | ' . $c['area'] . ' | `' . $c['id'] . '` | ' . self::cell((string)$c['message']) . ' |';
        }
        $lines[] = '';
        $lines[] = '## ' . t('security.report.limits');
        $lines[] = '';
        foreach (['security.report.limit.1', 'security.report.limit.2', 'security.report.limit.3', 'security.report.limit.4'] as $k) {
            $lines[] = '- ' . t($k);
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** @param array<string,mixed> $audit */
    public static function json(array $audit): string
    {
        return (string)json_encode($audit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    private static function cell(string $v): string
    {
        return trim(str_replace(["\r", "\n", '|'], [' ', ' ', '/'], $v));
    }
}
