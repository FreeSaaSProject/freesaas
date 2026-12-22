<?php
declare(strict_types=1);

/**
 * Editorial JSON ops for social.
 *
 * Two surfaces share the same handlers:
 * - Session / MCP: `/social/api/*` (Auth::can + optional capability) — ChatGPT /llm/mcp
 * - Agent-token: `/agent/social/*` via AgentOps::registerModuleOp + agent_http.php
 */
final class SocialAgentOps
{
    public static function register(): void
    {
        /** @var list<array{0:string,1:string,2:string,3:string,4:string,5?:string}> $ops */
        $ops = [
            ['GET', '/agent/social/status', 'social.status', 'status', 'social.view'],
            ['GET', '/agent/social/policy', 'social.policy.get', 'policyGet', 'social.view'],
            ['POST', '/agent/social/policy', 'social.policy.save', 'policySave', 'social.manage', 'SUPERADMIN_ACCESS'],
            ['GET', '/agent/social/materials', 'social.materials.list', 'materialsList', 'social.view'],
            ['POST', '/agent/social/materials', 'social.materials.create', 'materialsCreate', 'social.edit'],
            ['GET', '/agent/social/materials/get', 'social.materials.get', 'materialsGet', 'social.view'],
            ['POST', '/agent/social/materials/update', 'social.materials.update', 'materialsUpdate', 'social.edit'],
            ['POST', '/agent/social/materials/batch-get', 'social.materials.batch_get', 'materialsBatchGet', 'social.view'],
            ['GET', '/agent/social/materials/summary', 'social.materials.summary', 'materialsSummary', 'social.view'],
            ['POST', '/agent/social/materials/moderate', 'social.materials.moderate', 'materialsModerate', 'social.edit'],
            ['POST', '/agent/social/materials/bulk-update', 'social.materials.bulk_update', 'materialsBulkUpdate', 'social.edit'],
            ['GET', '/agent/social/series', 'social.series.list', 'seriesList', 'social.view'],
            ['POST', '/agent/social/series', 'social.series.create', 'seriesCreate', 'social.edit'],
            ['GET', '/agent/social/series/get', 'social.series.get', 'seriesGet', 'social.view'],
            ['POST', '/agent/social/series/update', 'social.series.update', 'seriesUpdate', 'social.edit'],
            ['POST', '/agent/social/series/delete', 'social.series.delete', 'seriesDelete', 'social.edit'],
            ['GET', '/agent/social/relations', 'social.relations.list', 'relationsList', 'social.view'],
            ['POST', '/agent/social/relations', 'social.relations.create', 'relationsCreate', 'social.edit'],
            ['POST', '/agent/social/relations/delete', 'social.relations.delete', 'relationsDelete', 'social.edit'],
            ['POST', '/agent/social/relations/bulk-create', 'social.relations.bulk_create', 'relationsBulkCreate', 'social.edit'],
            ['GET', '/agent/social/tags', 'social.tags.list', 'tagsList', 'social.view'],
            ['POST', '/agent/social/tags', 'social.tags.create', 'tagsCreate', 'social.edit'],
            ['POST', '/agent/social/tags/update', 'social.tags.update', 'tagsUpdate', 'social.edit'],
            ['POST', '/agent/social/tags/delete', 'social.tags.delete', 'tagsDelete', 'social.edit'],
            ['POST', '/agent/social/tags/merge', 'social.tags.merge', 'tagsMerge', 'social.edit'],
            ['GET', '/agent/social/posts', 'social.posts.list', 'postsList', 'social.view'],
            ['POST', '/agent/social/posts', 'social.posts.create', 'postsCreate', 'social.edit'],
            ['GET', '/agent/social/posts/get', 'social.posts.get', 'postsGet', 'social.view'],
            ['POST', '/agent/social/posts/update', 'social.posts.update', 'postsUpdate', 'social.edit'],
            ['POST', '/agent/social/posts/adapt', 'social.posts.adapt', 'postsAdapt', 'social.edit'],
            ['POST', '/agent/social/posts/approve', 'social.posts.approve', 'postsApprove', 'social.approve'],
            ['POST', '/agent/social/posts/schedule', 'social.posts.schedule', 'postsSchedule', 'social.publish'],
            ['POST', '/agent/social/posts/unschedule', 'social.posts.unschedule', 'postsUnschedule', 'social.publish'],
            ['POST', '/agent/social/posts/preview', 'social.posts.preview', 'postsPreview', 'social.view'],
            ['POST', '/agent/social/posts/preview-link', 'social.posts.preview_link', 'postsPreviewLink', 'social.edit'],
            ['POST', '/agent/social/posts/publish', 'social.posts.publish', 'postsPublish', 'social.publish'],
            ['GET', '/agent/social/channels', 'social.channels.list', 'channelsList', 'social.view'],
            ['POST', '/agent/social/channels', 'social.channels.create', 'channelsCreate', 'social.manage', 'SUPERADMIN_ACCESS'],
            ['GET', '/agent/social/outbox', 'social.outbox.list', 'outboxList', 'social.publish'],
            ['POST', '/agent/social/outbox/retry', 'social.outbox.retry', 'outboxRetry', 'social.publish'],
            ['POST', '/agent/social/outbox/mark-posted', 'social.outbox.mark_posted', 'outboxMarkPosted', 'social.publish'],
            ['GET', '/agent/social/journal', 'social.journal.list', 'journalList', 'social.view'],
            ['GET', '/agent/social/hashtags', 'social.hashtags.list', 'hashtagsList', 'social.view'],
            ['POST', '/agent/social/hashtags', 'social.hashtags.create', 'hashtagsCreate', 'social.edit'],
            ['POST', '/agent/social/hashtags/update', 'social.hashtags.update', 'hashtagsUpdate', 'social.edit'],
            ['GET', '/agent/social/assets', 'social.assets.list', 'assetsList', 'social.view'],
        ];

        $tokenRoutes = [];
        $sessionRoutes = [];
        foreach ($ops as $row) {
            [$method, $tokenPath, $opId, $handler, $perm] = $row;
            $cap = $row[5] ?? '';
            AgentOps::registerModuleOp($method, $tokenPath, $opId, [self::class, $handler], [
                'description' => $opId,
            ]);
            if (!isset($tokenRoutes[$tokenPath])) {
                $tokenRoutes[$tokenPath] = [];
            }
            $tokenRoutes[$tokenPath][] = $method;

            $sessionPath = self::sessionPath($tokenPath);
            if (!isset($sessionRoutes[$sessionPath])) {
                $sessionRoutes[$sessionPath] = [
                    'methods' => [],
                    'permission' => $perm,
                    'capability' => $cap,
                    'handlers' => [],
                ];
            }
            $sessionRoutes[$sessionPath]['methods'][] = $method;
            $sessionRoutes[$sessionPath]['handlers'][$method] = $handler;
            // Shared path: keep the strictest permission / capability among methods.
            if (self::permRank($perm) > self::permRank((string)$sessionRoutes[$sessionPath]['permission'])) {
                $sessionRoutes[$sessionPath]['permission'] = $perm;
            }
            if ($cap !== '') {
                $sessionRoutes[$sessionPath]['capability'] = $cap;
            }
        }

        foreach ($tokenRoutes as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'social',
                'public' => true,
                'csrf' => false,
                'methods' => array_values(array_unique($methods)),
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }

        foreach ($sessionRoutes as $path => $def) {
            $handlers = $def['handlers'];
            $route = [
                'module' => 'social',
                'methods' => array_values(array_unique($def['methods'])),
                'permission' => $def['permission'],
                // Session cookie callers get the central CSRF check; MCP/assistant call the handler
                // in-process (AssistantTools::dispatchOp) and never go through the router gate.
                'handler' => static function () use ($handlers): void {
                    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
                    $name = $handlers[$method] ?? null;
                    if (!is_string($name) || $name === '' || !method_exists(self::class, $name)) {
                        AgentHttp::error('method not allowed', 405);
                    }
                    self::emitHandlerResult(call_user_func([self::class, $name]));
                },
            ];
            if ($def['capability'] !== '') {
                $route['capability'] = $def['capability'];
            }
            ModuleManager::registerRoute($path, $route);
        }
    }

    private static function sessionPath(string $tokenPath): string
    {
        if (strpos($tokenPath, '/agent/social') === 0) {
            return '/social/api' . substr($tokenPath, strlen('/agent/social'));
        }

        return $tokenPath;
    }

    private static function permRank(string $perm): int
    {
        $rank = [
            'social.view' => 1,
            'social.edit' => 2,
            'social.approve' => 3,
            'social.publish' => 4,
            'social.manage' => 5,
        ];

        return $rank[$perm] ?? 0;
    }

    /** @param array<string,mixed> $out */
    private static function emitHandlerResult(array $out): void
    {
        $http = (int)($out['http'] ?? 200);
        unset($out['http']);
        if (empty($out['ok'])) {
            AgentHttp::error((string)($out['error'] ?? 'error'), $http >= 400 ? $http : 400, $out);
        }
        if ($http > 0 && $http !== 200) {
            http_response_code($http);
        }
        AgentHttp::emit($out);
    }

    /** @return array<string,mixed> */
    public static function status(): array
    {
        $channels = SocialChannelsRepository::listAll();
        $pending = 0;
        foreach (SocialOutboxRepository::list(['delivery_status' => 'pending'], 200) as $_) {
            $pending++;
        }

        return [
            'ok' => true,
            'http' => 200,
            'drivers' => SocialPublisherRegistry::ids(),
            'channels' => count($channels),
            'outbox_pending' => $pending,
            'meta_configured' => SocialConfig::metaConfigured(),
            'bots_enabled' => ModuleManager::isEnabled('bots'),
            'sites_enabled' => ModuleManager::isEnabled('sites'),
            'media_enabled' => ModuleManager::isEnabled('media'),
        ];
    }

    /** @return array<string,mixed> */
    public static function policyGet(): array
    {
        $in = AgentOps::requestInput();
        $channelId = isset($in['channel_id']) ? (int)$in['channel_id'] : null;

        return ['ok' => true, 'policy' => SocialPolicyRepository::effective($channelId), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function policySave(): array
    {
        $in = AgentOps::requestInput();
        SocialPolicyRepository::save($in);

        return ['ok' => true, 'policy' => SocialPolicyRepository::effective(), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function materialsList(): array
    {
        $in = AgentOps::requestInput();
        $perPage = (int)($in['per_page'] ?? $in['limit'] ?? 50);
        $perPage = max(1, min(100, $perPage));
        $page = max(1, (int)($in['page'] ?? 1));
        $offset = array_key_exists('offset', $in)
            ? max(0, (int)$in['offset'])
            : ($page - 1) * $perPage;
        // Default compact=1 so MCP tool payloads stay under truncation limits.
        $compactRaw = $in['compact'] ?? 1;
        $compact = !in_array($compactRaw, [0, '0', false, 'false', 'no'], true);
        $sort = trim((string)($in['sort'] ?? 'updated'));
        $dir = strtolower(trim((string)($in['dir'] ?? 'desc'))) === 'asc' ? 'asc' : 'desc';
        $order = '';
        $map = SocialMaterialsRepository::listSortMap();
        if ($sort !== '' && isset($map[$sort])) {
            $order = $map[$sort] . ' ' . strtoupper($dir);
        }
        $list = SocialMaterialsRepository::list([
            'q' => (string)($in['q'] ?? ''),
            'status' => (string)($in['status'] ?? ''),
            'editorial_status' => (string)($in['editorial_status'] ?? ''),
            'material_kind' => (string)($in['material_kind'] ?? ''),
            'backlog' => !empty($in['backlog']),
            'used' => (string)($in['used'] ?? ''),
            'tag' => (string)($in['tag'] ?? ''),
            'tags' => $in['tags'] ?? null,
            'tag_ids' => $in['tag_ids'] ?? null,
            'series_id' => (int)($in['series_id'] ?? 0),
            'sort' => $sort,
            'order' => $order,
            'page' => $page,
            'per_page' => $perPage,
            'limit' => $perPage,
            'offset' => $offset,
        ], $perPage, $offset);
        $items = $list['items'];
        if ($compact) {
            $items = array_map(
                static fn (array $row): array => SocialMaterialsRepository::compactRow($row),
                $items
            );
        }

        return [
            'ok' => true,
            'http' => 200,
            'items' => $items,
            'total' => $list['total'],
            'page' => $list['page'],
            'per_page' => $list['per_page'],
            'has_more' => $list['has_more'],
            'compact' => $compact,
            'sort' => $sort,
            'dir' => $dir,
        ];
    }

    /** @return array<string,mixed> */
    public static function materialsBatchGet(): array
    {
        $in = AgentOps::requestInput();
        $ids = $in['ids'] ?? $in['id'] ?? [];
        if (is_string($ids)) {
            $ids = preg_split('/[\s,;]+/', $ids) ?: [];
        }
        if (!is_array($ids)) {
            $ids = [];
        }
        $fields = $in['fields'] ?? null;
        if (is_string($fields)) {
            $fields = preg_split('/[\s,;]+/', $fields) ?: [];
        }
        if (!is_array($fields)) {
            $fields = null;
        } else {
            $fields = array_values(array_filter(array_map('strval', $fields)));
            if ($fields === []) {
                $fields = null;
            }
        }
        $compact = !in_array($in['compact'] ?? 0, [0, '0', false, 'false'], true);
        $withRelations = !in_array($in['with_relations'] ?? 0, [0, '0', false, 'false', ''], true);
        $items = SocialMaterialsRepository::findMany(
            array_map('intval', $ids),
            $compact ? [] : $fields
        );
        if ($withRelations) {
            $relMap = SocialMaterialRelationsRepository::forMaterials(
                array_map(static fn (array $r): int => (int)$r['id'], $items)
            );
            foreach ($items as &$item) {
                $item['relations'] = $relMap[(int)$item['id']] ?? [];
            }
            unset($item);
        }

        return [
            'ok' => true,
            'http' => 200,
            'items' => $items,
            'count' => count($items),
            'compact' => $compact,
            'with_relations' => $withRelations,
        ];
    }

    /** @return array<string,mixed> */
    public static function materialsSummary(): array
    {
        $out = SocialMaterialsRepository::backlogSummary(AgentOps::requestInput());
        $out['http'] = 200;

        return $out;
    }

    /** @return array<string,mixed> */
    public static function materialsModerate(): array
    {
        $in = AgentOps::requestInput();
        $ids = $in['ids'] ?? $in['id'] ?? [];
        if (is_string($ids) || is_int($ids)) {
            $ids = [$ids];
        }
        if (!is_array($ids)) {
            $ids = [];
        }
        $ids = array_map('intval', $ids);
        $editorial = trim((string)($in['editorial_status'] ?? ''));
        $reason = trim((string)($in['editorial_reason'] ?? $in['reason'] ?? ''));
        if ($editorial === '' || !in_array($editorial, SocialMaterialsRepository::EDITORIAL_STATUSES, true)) {
            return ['ok' => false, 'error' => 'editorial_status required', 'http' => 400];
        }
        $done = SocialMaterialsRepository::setEditorialByIds($ids, $editorial, $reason);

        return [
            'ok' => true,
            'http' => 200,
            'done' => $done,
            'editorial_status' => $editorial,
            'ids' => $ids,
        ];
    }

    /** @return array<string,mixed> */
    public static function materialsBulkUpdate(): array
    {
        $in = AgentOps::requestInput();
        $items = $in['items'] ?? $in['materials'] ?? null;
        if (!is_array($items)) {
            return ['ok' => false, 'error' => 'items[] required (per-material field objects)', 'http' => 400];
        }
        if (count($items) > 50) {
            return ['ok' => false, 'error' => 'max 50 items per batch', 'http' => 400];
        }
        $results = SocialMaterialsRepository::bulkUpdate($items);
        $ok = 0;
        $fail = 0;
        foreach ($results as $r) {
            if (!empty($r['success'])) {
                $ok++;
            } else {
                $fail++;
            }
        }

        return [
            'ok' => true,
            'http' => 200,
            'results' => $results,
            'success_count' => $ok,
            'error_count' => $fail,
        ];
    }

    /** @return array<string,mixed> */
    public static function relationsList(): array
    {
        $in = AgentOps::requestInput();
        $items = SocialMaterialRelationsRepository::list($in, (int)($in['limit'] ?? 200), (int)($in['offset'] ?? 0));

        return ['ok' => true, 'http' => 200, 'items' => $items, 'count' => count($items)];
    }

    /** @return array<string,mixed> */
    public static function relationsCreate(): array
    {
        $in = AgentOps::requestInput();
        $res = SocialMaterialRelationsRepository::create($in);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'failed'), 'http' => 400] + $res;
        }

        return ['ok' => true, 'http' => 200] + $res;
    }

    /** @return array<string,mixed> */
    public static function relationsDelete(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        $ok = SocialMaterialRelationsRepository::delete($id);
        if (!$ok) {
            return ['ok' => false, 'error' => 'not found', 'http' => 404];
        }

        return ['ok' => true, 'http' => 200, 'id' => $id, 'deleted' => true];
    }

    /** @return array<string,mixed> */
    public static function relationsBulkCreate(): array
    {
        $in = AgentOps::requestInput();
        $items = $in['items'] ?? $in['relations'] ?? null;
        if (!is_array($items)) {
            return ['ok' => false, 'error' => 'items[] required', 'http' => 400];
        }
        if (count($items) > 100) {
            return ['ok' => false, 'error' => 'max 100 relations per batch', 'http' => 400];
        }
        $results = SocialMaterialRelationsRepository::bulkCreate($items);
        $ok = 0;
        $fail = 0;
        foreach ($results as $r) {
            if (!empty($r['ok'])) {
                $ok++;
            } else {
                $fail++;
            }
        }

        return [
            'ok' => true,
            'http' => 200,
            'results' => $results,
            'success_count' => $ok,
            'error_count' => $fail,
        ];
    }

    /** @return array<string,mixed> */
    public static function tagsList(): array
    {
        $in = AgentOps::requestInput();

        return [
            'ok' => true,
            'http' => 200,
            'items' => SocialMaterialTagsRepository::listAll($in),
            'types' => SocialMaterialTagsRepository::TYPES,
        ];
    }

    /** @return array<string,mixed> */
    public static function tagsCreate(): array
    {
        $in = AgentOps::requestInput();
        try {
            $id = SocialMaterialTagsRepository::create($in);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return ['ok' => true, 'http' => 200, 'id' => $id, 'tag' => SocialMaterialTagsRepository::find($id)];
    }

    /** @return array<string,mixed> */
    public static function tagsUpdate(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        try {
            SocialMaterialTagsRepository::update($id, $in);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return ['ok' => true, 'http' => 200, 'tag' => SocialMaterialTagsRepository::find($id)];
    }

    /** @return array<string,mixed> */
    public static function tagsDelete(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        if ($id < 1 || SocialMaterialTagsRepository::find($id) === null) {
            return ['ok' => false, 'error' => 'not found', 'http' => 404];
        }
        SocialMaterialTagsRepository::delete($id);

        return ['ok' => true, 'http' => 200, 'id' => $id, 'deleted' => true];
    }

    /** @return array<string,mixed> */
    public static function tagsMerge(): array
    {
        $in = AgentOps::requestInput();
        $sourceId = (int)($in['source_id'] ?? $in['from_id'] ?? 0);
        $targetId = (int)($in['target_id'] ?? $in['to_id'] ?? 0);
        try {
            $res = SocialMaterialTagsRepository::merge($sourceId, $targetId);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return ['ok' => true, 'http' => 200] + $res + [
            'tag' => SocialMaterialTagsRepository::find($targetId),
        ];
    }

    /** @return array<string,mixed> */
    public static function seriesList(): array
    {
        $in = AgentOps::requestInput();
        $enabledOnly = !empty($in['enabled']);

        return [
            'ok' => true,
            'http' => 200,
            'items' => SocialSeriesRepository::listAll($enabledOnly),
        ];
    }

    /** @return array<string,mixed> */
    public static function seriesCreate(): array
    {
        $in = AgentOps::requestInput();
        $id = SocialSeriesRepository::create($in);

        return [
            'ok' => true,
            'http' => 200,
            'id' => $id,
            'series' => SocialSeriesRepository::find($id),
            'materials' => SocialSeriesRepository::materials($id),
        ];
    }

    /** @return array<string,mixed> */
    public static function seriesGet(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        $row = SocialSeriesRepository::find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'not found', 'http' => 404];
        }

        return [
            'ok' => true,
            'http' => 200,
            'series' => $row,
            'materials' => SocialSeriesRepository::materials($id),
        ];
    }

    /** @return array<string,mixed> */
    public static function seriesUpdate(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        SocialSeriesRepository::update($id, $in);

        return [
            'ok' => true,
            'http' => 200,
            'series' => SocialSeriesRepository::find($id),
            'materials' => SocialSeriesRepository::materials($id),
        ];
    }

    /** @return array<string,mixed> */
    public static function seriesDelete(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        SocialSeriesRepository::delete($id);

        return ['ok' => true, 'http' => 200, 'id' => $id, 'deleted' => true];
    }

    /** @return array<string,mixed> */
    public static function materialsCreate(): array
    {
        $in = AgentOps::requestInput();
        if (!isset($in['status']) || trim((string)$in['status']) === '') {
            $in['status'] = 'idea';
        }
        // Agent shorthand: source / source_url → sources[]
        if (empty($in['sources']) && (!empty($in['source']) || !empty($in['source_url']))) {
            $url = trim((string)($in['source_url'] ?? $in['source'] ?? ''));
            if ($url !== '') {
                $in['sources'] = [['url' => $url, 'title' => (string)($in['source_title'] ?? '')]];
            }
        }
        if (!empty($in['author']) && empty($in['author_name'])) {
            $in['author_name'] = (string)$in['author'];
        }
        $id = SocialMaterialsRepository::create($in);

        return ['ok' => true, 'id' => $id, 'material' => SocialMaterialsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function materialsGet(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        $m = SocialMaterialsRepository::find($id);
        if ($m === null) {
            return ['ok' => false, 'error' => 'not found', 'http' => 404];
        }

        return [
            'ok' => true,
            'material' => $m,
            'posts' => SocialPostsRepository::forMaterial($id),
            'relations' => SocialMaterialRelationsRepository::forMaterial($id),
            'series' => SocialSeriesRepository::seriesForMaterial($id),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function materialsUpdate(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        try {
            SocialMaterialsRepository::update($id, $in);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return ['ok' => true, 'material' => SocialMaterialsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function postsList(): array
    {
        $in = AgentOps::requestInput();
        $list = SocialPostsRepository::list([
            'material_id' => (int)($in['material_id'] ?? 0),
            'channel_id' => (int)($in['channel_id'] ?? 0),
            'locale' => (string)($in['locale'] ?? ''),
            'content_status' => (string)($in['content_status'] ?? ''),
            'driver' => (string)($in['driver'] ?? ''),
            'calendar' => !empty($in['calendar']),
        ], (int)($in['limit'] ?? 100), (int)($in['offset'] ?? 0));

        return ['ok' => true, 'http' => 200] + $list;
    }

    /** @return array<string,mixed> */
    public static function postsCreate(): array
    {
        $in = AgentOps::requestInput();
        $id = SocialPostsRepository::create($in);

        return ['ok' => true, 'id' => $id, 'post' => SocialPostsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function postsGet(): array
    {
        $in = AgentOps::requestInput();
        $post = SocialPostsRepository::find((int)($in['id'] ?? 0));
        if ($post === null) {
            return ['ok' => false, 'error' => 'not found', 'http' => 404];
        }

        return [
            'ok' => true,
            'post' => $post,
            'outbox' => SocialOutboxRepository::list(['post_id' => (int)$post['id']], 20),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function postsUpdate(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        try {
            SocialWorkflow::updatePost($id, $in);
        } catch (SocialScheduleException $e) {
            return self::scheduleConflict($e);
        }

        return ['ok' => true, 'post' => SocialPostsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    private static function scheduleConflict(SocialScheduleException $e): array
    {
        return [
            'ok' => false,
            'error' => $e->getMessage(),
            'code' => $e->reason(),
            'outbox_id' => $e->outboxId(),
            'http' => 409,
        ];
    }

    /** @return array<string,mixed> */
    public static function postsAdapt(): array
    {
        $in = AgentOps::requestInput();
        $id = SocialWorkflow::adapt((int)($in['source_id'] ?? $in['id'] ?? 0), $in);

        return ['ok' => true, 'id' => $id, 'post' => SocialPostsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function postsApprove(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        SocialPostsRepository::approve($id);

        return ['ok' => true, 'post' => SocialPostsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function postsSchedule(): array
    {
        $in = AgentOps::requestInput();
        try {
            $outboxId = SocialWorkflow::schedulePost(
                (int)($in['id'] ?? 0),
                isset($in['publish_at']) ? (int)$in['publish_at'] : null
            );
        } catch (SocialScheduleException $e) {
            return self::scheduleConflict($e);
        }

        return ['ok' => true, 'outbox_id' => $outboxId, 'outbox' => SocialOutboxRepository::find($outboxId), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function postsUnschedule(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        try {
            $cancelled = SocialWorkflow::unschedulePost($id);
        } catch (SocialScheduleException $e) {
            return self::scheduleConflict($e);
        }

        return ['ok' => true, 'cancelled' => $cancelled, 'post' => SocialPostsRepository::find($id), 'http' => 200];
    }

    /**
     * Read-only preview of a post in its channel. Optional `fields` = unsaved candidate values
     * (same keys as the editor), `channel_id` = preview the same content for another channel.
     *
     * @return array<string,mixed>
     */
    public static function postsPreview(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        $data = is_array($in['fields'] ?? null) ? $in['fields'] : [];
        if ((int)($in['channel_id'] ?? 0) > 0) {
            $data['channel_id'] = (int)$in['channel_id'];
        }
        try {
            $preview = SocialPreview::forPost($id, $data);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => $e->getMessage() === 'post not found' ? 404 : 400];
        }

        return ['ok' => true, 'preview' => $preview, 'http' => 200];
    }

    /**
     * Share link for the preview: absolute signed URL, opens in a plain browser without login and shows
     * the CURRENT SAVED revision of this one post (edit, save, reload). Stateless; default TTL 24h, max 72h.
     *
     * @return array<string,mixed>
     */
    public static function postsPreviewLink(): array
    {
        $in = AgentOps::requestInput();
        try {
            $link = SocialPreviewTokens::create(
                (int)($in['id'] ?? 0),
                (int)($in['ttl_hours'] ?? 0),
                (int)($in['channel_id'] ?? 0)
            );
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => $e->getMessage() === 'post not found' ? 404 : 400];
        }

        return ['ok' => true, 'http' => 200] + $link;
    }

    /** @return array<string,mixed> */
    public static function postsPublish(): array
    {
        $in = AgentOps::requestInput();
        try {
            $outboxId = SocialWorkflow::publishNow((int)($in['id'] ?? 0));
        } catch (SocialScheduleException $e) {
            return self::scheduleConflict($e);
        }

        return ['ok' => true, 'outbox_id' => $outboxId, 'outbox' => SocialOutboxRepository::find($outboxId), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function channelsList(): array
    {
        $items = [];
        foreach (SocialChannelsRepository::listAll() as $ch) {
            $items[] = SocialChannelsRepository::publicDto($ch);
        }

        return ['ok' => true, 'items' => $items, 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function channelsCreate(): array
    {
        $in = AgentOps::requestInput();
        $id = SocialChannelsRepository::create($in);

        return [
            'ok' => true,
            'id' => $id,
            'channel' => SocialChannelsRepository::publicDto(SocialChannelsRepository::find($id)),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function outboxList(): array
    {
        $in = AgentOps::requestInput();

        return [
            'ok' => true,
            'http' => 200,
            'items' => SocialOutboxRepository::list([
                'post_id' => (int)($in['post_id'] ?? 0),
                'channel_id' => (int)($in['channel_id'] ?? 0),
                'delivery_status' => (string)($in['delivery_status'] ?? ''),
            ], (int)($in['limit'] ?? 50)),
        ];
    }

    /** @return array<string,mixed> */
    public static function outboxRetry(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        SocialOutboxRepository::retry($id);

        return ['ok' => true, 'outbox' => SocialOutboxRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function outboxMarkPosted(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        SocialOutboxRepository::markManualSent($id, (string)($in['external_url'] ?? ''));

        return ['ok' => true, 'outbox' => SocialOutboxRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function journalList(): array
    {
        $in = AgentOps::requestInput();

        return [
            'ok' => true,
            'http' => 200,
            'items' => SocialJournal::listRecent(
                (int)($in['limit'] ?? 50),
                (string)($in['entity_type'] ?? ''),
                (int)($in['entity_id'] ?? 0)
            ),
        ];
    }

    /** @return array<string,mixed> */
    public static function hashtagsList(): array
    {
        return ['ok' => true, 'items' => SocialHashtagsRepository::listAll(), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function hashtagsCreate(): array
    {
        $in = AgentOps::requestInput();
        $id = SocialHashtagsRepository::create($in);

        return ['ok' => true, 'id' => $id, 'hashtag' => SocialHashtagsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function hashtagsUpdate(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        try {
            SocialHashtagsRepository::update($id, $in);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 404];
        }

        return ['ok' => true, 'id' => $id, 'hashtag' => SocialHashtagsRepository::find($id), 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function assetsList(): array
    {
        $in = AgentOps::requestInput();

        return ['ok' => true, 'items' => SocialAssetStore::listAll((int)($in['limit'] ?? 100)), 'http' => 200];
    }
}
