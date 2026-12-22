<?php
declare(strict_types=1);

/**
 * "Who and what can get in, and what went out": platform credentials as facts, connections that other modules
 * report through EventBus `security.access.collect`, and the count of data exports from the journal.
 * Metadata only — never a token, a hash or a record.
 *
 * Provider contract: append to `$payload['sections']` a row
 *   {id, owner, title, columns: list<string>, rows: list<list<string>>, note?: string}
 * (already translated; values are metadata such as names, scopes and dates).
 */
final class SecurityAccess
{
    /**
     * @return array{sections:list<array<string,mixed>>,exports:list<array{type:string,severity:string,n:int,last_at:string}>,days:int}
     */
    public static function build(int $days = 30): array
    {
        $sections = [self::platformSection()];
        $res = EventBus::emit('security.access.collect', ['sections' => []]);
        foreach (is_array($res['sections'] ?? null) ? $res['sections'] : [] as $s) {
            if (is_array($s) && isset($s['id'], $s['title'], $s['columns'], $s['rows'])) {
                $sections[] = $s;
            }
        }
        $exports = array_values(array_filter(
            SecurityEventsRepository::summary($days),
            static fn (array $r): bool => strncmp($r['type'], 'export.', 7) === 0
        ));

        return ['sections' => $sections, 'exports' => $exports, 'days' => $days];
    }

    /** @return array<string,mixed> */
    private static function platformSection(): array
    {
        $rows = [];
        if (class_exists('AgentAuth', false)) {
            if (!AgentAuth::isConfigured()) {
                $rows[] = [t('security.access.agent_token'), t('security.access.agent_token.off')];
            } else {
                $rows[] = [t('security.access.agent_token'), strlen(AgentAuth::configuredToken()) >= 32 ? t('security.access.agent_token.ok') : t('security.access.agent_token.short')];
            }
        }
        $n = SecurityAudit::superadmins();
        if ($n !== null) {
            $rows[] = [t('security.access.superadmins'), (string)$n];
        }
        $rows[] = [t('security.access.session_idle'), (string)(int)Config::get('app', 'session_idle_minutes', 120) . ' ' . t('security.access.minutes')];

        return [
            'id' => 'security.platform',
            'owner' => 'security',
            'title' => t('security.access.platform'),
            'columns' => [t('security.access.col.item'), t('security.access.col.value')],
            'rows' => $rows,
            'note' => t('security.access.platform_note'),
        ];
    }
}
