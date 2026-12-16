<?php
declare(strict_types=1);

/**
 * EventBus-backed registry of entity types that can be linked to a project.
 *
 * Modules subscribe to `projects.link_types.collect` and append entries to `$payload['types']`:
 *   [
 *     'type' => 'client',             // unique snake_case key
 *     'label' => t('...'),            // human-readable group label
 *     'module' => 'clients',          // owning module id
 *     'permission' => 'clients.view', // optional permission gate
 *     'resolve' => fn(array $ids): array => [id => ['title'=>..., 'subtitle'=>..., 'url'=>..., 'badge'=>...]],
 *     'search'  => fn(string $q, int $limit): array => [['id'=>..., 'title'=>..., 'subtitle'=>...], ...],
 *     'validate' => fn(int $id): ?string => null|translated error (optional, checked before attach),
 *   ]
 */
final class ProjectLinksRegistry
{
    /**
     * Collect all registered link types accessible to the current user.
     *
     * @return array<string,array<string,mixed>> keyed by normalized entity type
     */
    public static function types(bool $checkPermission = true): array
    {
        $payload = EventBus::emit('projects.link_types.collect', ['types' => []]);
        $raw = is_array($payload['types'] ?? null) ? $payload['types'] : [];
        $out = [];
        foreach ($raw as $def) {
            if (!is_array($def)) {
                continue;
            }
            $type = ProjectLinksRepository::normalizeType((string)($def['type'] ?? ''));
            if ($type === '') {
                continue;
            }
            $perm = trim((string)($def['permission'] ?? ''));
            if ($checkPermission && $perm !== '' && !Auth::can($perm)) {
                continue;
            }
            $out[$type] = [
                'type' => $type,
                'label' => (string)($def['label'] ?? $type),
                'module' => (string)($def['module'] ?? ''),
                'permission' => $perm,
                'resolve' => is_callable($def['resolve'] ?? null) ? $def['resolve'] : null,
                'search' => is_callable($def['search'] ?? null) ? $def['search'] : null,
                'validate' => is_callable($def['validate'] ?? null) ? $def['validate'] : null,
            ];
        }
        return $out;
    }

    /**
     * Resolve all links of a project, grouped by entity type.
     *
     * @param list<array<string,mixed>> $links raw rows from ProjectLinksRepository::listForProject()
     * @param array<string,array<string,mixed>>|null $types
     * @return list<array{type:string,label:string,items:list<array<string,mixed>>}>
     */
    public static function resolveGrouped(array $links, ?array $types = null): array
    {
        $types = $types ?? self::types(true);
        $byType = [];
        foreach ($links as $row) {
            $t = (string)($row['ENTITY_TYPE'] ?? '');
            if (!isset($types[$t])) {
                continue;
            }
            $byType[$t][] = $row;
        }

        $groups = [];
        foreach ($types as $type => $def) {
            if (empty($byType[$type])) {
                continue;
            }
            $rows = $byType[$type];
            $ids = array_values(array_unique(array_map(static fn (array $r): int => (int)$r['ENTITY_ID'], $rows)));
            $resolvedMap = [];
            if (is_callable($def['resolve'])) {
                try {
                    $res = ($def['resolve'])($ids);
                    if (is_array($res)) {
                        $resolvedMap = $res;
                    }
                } catch (Throwable $e) {
                    $resolvedMap = [];
                }
            }
            $items = [];
            foreach ($rows as $r) {
                $eid = (int)$r['ENTITY_ID'];
                $info = is_array($resolvedMap[$eid] ?? null) ? $resolvedMap[$eid] : null;
                $items[] = [
                    'link_id' => (int)$r['ID'],
                    'entity_type' => $type,
                    'entity_id' => $eid,
                    'title' => $info !== null && trim((string)($info['title'] ?? '')) !== ''
                        ? (string)$info['title']
                        : ('#' . $eid),
                    'subtitle' => $info !== null ? (string)($info['subtitle'] ?? '') : '',
                    'url' => $info !== null ? (string)($info['url'] ?? '') : '',
                    'badge' => $info !== null ? (string)($info['badge'] ?? '') : '',
                    'note' => (string)($r['NOTE'] ?? ''),
                    'missing' => $info === null,
                ];
            }
            $groups[] = [
                'type' => $type,
                'label' => (string)$def['label'],
                'items' => $items,
            ];
        }
        return $groups;
    }

    /**
     * Optional per-type attach check. Null = allowed, string = translated error.
     *
     * @param array<string,array<string,mixed>>|null $types
     */
    public static function validateAttach(string $entityType, int $entityId, ?array $types = null): ?string
    {
        $type = ProjectLinksRepository::normalizeType($entityType);
        $types = $types ?? self::types(true);
        if ($type !== '' && !isset($types[$type])) {
            // Hidden by permission: types with a validator must not be attachable around the gate.
            $all = self::types(false);
            if (isset($all[$type]) && is_callable($all[$type]['validate'] ?? null)) {
                return t('projects.err.forbidden');
            }
        }
        if ($type === '' || !isset($types[$type]) || !is_callable($types[$type]['validate'] ?? null)) {
            return null;
        }
        $err = ($types[$type]['validate'])($entityId);
        return is_string($err) && $err !== '' ? $err : null;
    }

    /**
     * Search entities of a given type for the link picker.
     *
     * @return list<array{id:int,title:string,subtitle:string}>
     */
    public static function search(string $entityType, string $query, int $limit = 20): array
    {
        $type = ProjectLinksRepository::normalizeType($entityType);
        $types = self::types(true);
        if ($type === '' || !isset($types[$type]) || !is_callable($types[$type]['search'])) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $res = ($types[$type]['search'])(trim($query), $limit);
        if (!is_array($res)) {
            return [];
        }
        $out = [];
        foreach ($res as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (int)($item['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'title' => (string)($item['title'] ?? ('#' . $id)),
                'subtitle' => (string)($item['subtitle'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Render "Projects" widget for an entity card (client / CRM company / CRM deal / calendar event):
     * linked project chips with direct links + active project selector to attach/detach.
     */
    public static function renderEntityProjectsHtml(
        string $entityType,
        int $entityId,
        int $viewerId,
        string $returnUrl = '',
        string $wrapClass = 'card'
    ): string {
        if (!Auth::can('projects.view') || $entityId <= 0) {
            return '';
        }
        $hasViewAll = Auth::can('projects.view_all');
        $canEdit = Auth::can('projects.edit');
        $linked = ProjectLinksRepository::listProjectsForEntity($entityType, $entityId, $viewerId, $hasViewAll);
        $linkedIds = [];
        foreach ($linked as $p) {
            $linkedIds[(int)$p['ID']] = true;
        }

        $activeOptions = [];
        if ($canEdit) {
            $res = ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200, 'offset' => 0], $viewerId, $hasViewAll);
            foreach ($res['rows'] as $row) {
                $pid = (int)$row['ID'];
                if (!isset($linkedIds[$pid])) {
                    $activeOptions[$pid] = (string)$row['NAME'];
                }
            }
        }

        if (empty($linked) && !$canEdit) {
            return '';
        }

        Assets::need('projects');
        $filled = !empty($linked);
        $fold = ($wrapClass === 'crm-panel' && !$filled);
        $tag = $fold ? 'details' : 'section';
        $out = '<' . $tag . ' class="' . e($wrapClass) . ($fold ? ' crm-panel-fold' : '') . '" style="margin-top:12px">';
        if ($fold) {
            $out .= '<summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title">'
                . te('projects.menu.list') . '</span><span class="muted">' . te('projects.empty') . '</span></summary>';
        } else {
            $out .= '<h3>' . te('projects.menu.list') . '</h3>';
        }

        if (!empty($linked)) {
            $out .= '<div class="projects-aliases" style="margin-bottom:10px">';
            foreach ($linked as $p) {
                $pid = (int)$p['ID'];
                $lid = (int)$p['LINK_ID'];
                $out .= '<span class="projects-badge projects-badge--' . e($p['STATUS']) . '" style="display:inline-flex;align-items:center;gap:6px">';
                $out .= '<a href="/projects/' . $pid . '" style="color:inherit;text-decoration:none">' . e($p['NAME']) . '</a>';
                if ($canEdit) {
                    $out .= '<form method="post" action="/projects/entity-links" style="display:inline;margin:0">'
                        . Csrf::field()
                        . '<input type="hidden" name="action" value="detach">'
                        . '<input type="hidden" name="project_id" value="' . $pid . '">'
                        . '<input type="hidden" name="link_id" value="' . $lid . '">'
                        . '<input type="hidden" name="return_to" value="' . e($returnUrl) . '">'
                        . '<button type="submit" title="' . te('projects.links.detach') . '" style="border:0;background:none;color:inherit;cursor:pointer;padding:0;font-weight:700;line-height:1">&times;</button>'
                        . '</form>';
                }
                $out .= '</span>';
            }
            $out .= '</div>';
        } else {
            $out .= '<p class="muted" style="margin-bottom:8px">' . te('projects.empty') . '</p>';
        }

        if ($canEdit && !empty($activeOptions)) {
            $out .= '<form class="filters" method="post" action="/projects/entity-links" style="margin:0">'
                . Csrf::field()
                . '<input type="hidden" name="action" value="attach">'
                . '<input type="hidden" name="entity_type" value="' . e($entityType) . '">'
                . '<input type="hidden" name="entity_id" value="' . $entityId . '">'
                . '<input type="hidden" name="return_to" value="' . e($returnUrl) . '">'
                . '<select name="project_id" required>'
                . '<option value="">' . te('projects.links.choose_item') . '</option>';
            foreach ($activeOptions as $pid => $pname) {
                $out .= '<option value="' . (int)$pid . '">' . e($pname) . '</option>';
            }
            $out .= '</select>'
                . '<button class="btn-secondary btn-sm" type="submit">' . te('projects.links.attach') . '</button>'
                . '</form>';
        }

        $out .= '</' . $tag . '>';
        return $out;
    }
}
