<?php
declare(strict_types=1);

/** Small HTML helpers for ai_employees views (escaping stays with e()). */
final class AiEmpView
{
    /**
     * Revisions list with rollback buttons (persona / instructions).
     *
     * @param list<array<string,mixed>> $revs
     */
    public static function revisionsHtml(int $id, string $kind, array $revs, bool $canManage): string
    {
        if ($revs === []) {
            return '';
        }
        $html = '<details class="ai-emp-revisions"><summary>' . e(t('ai_employees.revisions.title'))
            . ' (' . count($revs) . ')</summary><ul class="ai-emp-list">';
        foreach ($revs as $r) {
            $html .= '<li>v' . (int)$r['VERSION'] . ' <span class="muted">' . e(date('d.m.Y H:i', (int)$r['CREATED_AT']))
                . ' · ' . e((string)$r['CHANGE_SOURCE']) . ' · ' . e((string)$r['CHANGE_NOTE']) . '</span>';
            if ($canManage) {
                $html .= '<form method="post" action="/ai-employees/' . $id . '" class="inline-form">'
                    . '<input type="hidden" name="action" value="rollback">'
                    . '<input type="hidden" name="kind" value="' . e($kind) . '">'
                    . '<input type="hidden" name="version" value="' . (int)$r['VERSION'] . '">'
                    . '<button class="btn-link" type="submit">' . e(t('ai_employees.revisions.rollback')) . '</button></form>';
            }
            $html .= '</li>';
        }
        return $html . '</ul></details>';
    }
}
