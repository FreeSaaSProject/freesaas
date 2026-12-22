<?php
declare(strict_types=1);

final class SitesPublisher implements SocialPublisher, SocialPreviewable
{
    public function driverId(): string
    {
        return 'sites';
    }

    public function supportedFormats(): array
    {
        return ['article', 'text', 'image', 'carousel', 'video'];
    }

    public function validate(array $post, array $channel, array $media): void
    {
        if (!ModuleManager::isEnabled('sites') || !class_exists('PageCategoriesRepository', false)) {
            throw new InvalidArgumentException('sites module required');
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        if ((int)($settings['site_host_id'] ?? 0) < 1 && empty($settings['allow_all_hosts'])) {
            // site_host_id 0 = all hosts is allowed when explicitly configured
            if (!array_key_exists('site_host_id', $settings)) {
                throw new InvalidArgumentException('sites channel settings.site_host_id required');
            }
        }
        $format = (string)($post['format'] ?? 'article');
        if (!in_array($format, $this->supportedFormats(), true)) {
            throw new InvalidArgumentException('format not supported by sites: ' . $format);
        }
    }

    public function publish(array $outbox, array $snapshot): SocialPublishResult
    {
        $post = is_array($snapshot['post'] ?? null) ? $snapshot['post'] : [];
        $channel = is_array($snapshot['channel'] ?? null) ? $snapshot['channel'] : [];
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $mode = strtolower(trim((string)($settings['mode'] ?? 'mount')));

        $slug = trim((string)($post['slug'] ?? ''));
        if ($slug === '') {
            $slug = $this->slugify((string)($post['title'] ?? ('post-' . (int)($post['id'] ?? 0))));
        }
        $linkRw = $this->buildLinkRw($settings, $slug);

        // Default: mount — SoT stays in social; storefront resolves via SocialFront (no CMS copy).
        if ($mode !== 'cms') {
            $url = $linkRw;
            if ($url !== '' && $url[0] !== '/') {
                $url = '/' . $url;
            }

            return new SocialPublishResult(
                ok: true,
                externalId: (string)(int)($post['id'] ?? 0),
                externalUrl: $url,
                externalIds: [
                    'mode' => 'mount',
                    'site_host_id' => (int)($settings['site_host_id'] ?? 0),
                    'post_id' => (int)($post['id'] ?? 0),
                ],
            );
        }

        if (!class_exists('PageCategoriesRepository', false)) {
            return new SocialPublishResult(ok: false, error: 'sites not loaded', permanent: true);
        }

        $hostId = (int)($settings['site_host_id'] ?? 0);
        $parentId = (int)($settings['parent_page_id'] ?? ($settings['parent_to'] ?? 0));
        $link = $linkRw;
        $name = trim((string)($post['seo_title'] ?? '')) !== ''
            ? (string)$post['seo_title']
            : (string)($post['title'] ?? '');
        $content = trim((string)($post['html_body'] ?? ''));
        if ($content === '') {
            $content = nl2br(htmlspecialchars((string)($post['body'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }
        $datas = $this->buildDatas($post);

        $pageId = (int)($post['cms_page_id'] ?? 0);
        $existing = $pageId > 0 ? PageCategoriesRepository::find($pageId) : null;

        $payload = [
            'site_host_id' => $hostId,
            'name' => $name !== '' ? $name : 'Post',
            'num' => $existing !== null ? (int)($existing['num'] ?? 0) : 0,
            'parent_to' => $parentId,
            'content' => $content,
            'link' => $link,
            'link_rw' => $linkRw,
            'enabled' => 1,
            'datas' => $datas,
            'bg_url' => $existing !== null ? (string)($existing['bg_url'] ?? '') : '',
            'meta_title' => (string)($post['seo_title'] ?? $name),
            'meta_descr' => (string)($post['seo_description'] ?? ''),
        ];

        try {
            if ($existing !== null) {
                // Keep translation linkage: same link_rw across hosts.
                $payload['link'] = (string)($existing['link'] ?? $link);
                $payload['link_rw'] = (string)($existing['link_rw'] ?? $linkRw);
                $payload['parent_to'] = (int)($existing['parent_to'] ?? $parentId);
                PageCategoriesRepository::update($pageId, $payload);
            } else {
                $pageId = PageCategoriesRepository::create($payload);
                Database::pdo()->prepare(
                    'UPDATE base_social_posts SET CMS_PAGE_ID = ?, DT_UPDATE = ? WHERE ID = ?'
                )->execute([$pageId, time(), (int)$post['id']]);
            }
        } catch (Throwable $e) {
            return new SocialPublishResult(ok: false, error: $e->getMessage(), permanent: false);
        }

        $url = $linkRw;
        if ($url !== '' && $url[0] !== '/') {
            $url = '/' . $url;
        }

        return new SocialPublishResult(
            ok: true,
            externalId: (string)$pageId,
            externalUrl: $url,
            externalIds: ['cms_page_id' => $pageId, 'site_host_id' => $hostId],
        );
    }

    /**
     * Blog preview = the real storefront render (SocialFront → SitesFront → active theme of the
     * channel's site host, host locale), on a post that may be a draft or an unsaved candidate.
     */
    public function preview(array $snapshot): array
    {
        $post = is_array($snapshot['post'] ?? null) ? $snapshot['post'] : [];
        $channel = is_array($snapshot['channel'] ?? null) ? $snapshot['channel'] : [];
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $warnings = [];
        try {
            $this->validate($post, $channel, is_array($post['media'] ?? null) ? $post['media'] : []);
        } catch (Throwable $e) {
            $warnings[] = $e->getMessage();
        }
        if (!class_exists('SitesFront', false)) {
            return [
                'mode' => 'inline',
                'title' => t('social.preview.blog.title'),
                'html' => '',
                'warnings' => array_merge($warnings, [t('social.preview.blog.no_sites')]),
                'facts' => [],
            ];
        }
        if (strtolower(trim((string)($settings['mode'] ?? 'mount'))) === 'cms') {
            $warnings[] = t('social.preview.blog.cms_mode');
        }
        $r = SocialFront::previewArticle($post, $channel);

        return [
            'mode' => 'frame',
            'title' => t('social.preview.blog.title'),
            'html' => $r['html'],
            'warnings' => $warnings,
            'facts' => [
                t('social.preview.blog.fact.host') => $r['host'] !== '' ? $r['host'] : '—',
                t('social.preview.blog.fact.theme') => $r['theme'],
                t('social.preview.blog.fact.locale') => $r['locale'] !== '' ? $r['locale'] : '—',
                t('social.preview.blog.fact.path') => $r['path'],
            ],
        ];
    }

    public function probe(array $outbox): ?SocialPublishResult
    {
        $ids = is_array($outbox['external_ids'] ?? null) ? $outbox['external_ids'] : [];
        if (($ids['mode'] ?? '') === 'mount' || (string)($outbox['external_url'] ?? '') !== '') {
            $url = (string)($outbox['external_url'] ?? '');
            if ($url !== '') {
                return new SocialPublishResult(
                    ok: true,
                    externalId: (string)($outbox['external_id'] ?? ''),
                    externalUrl: $url,
                    externalIds: $ids
                );
            }
        }

        // Mount reconcile: storefront already serves the post → treat as sent.
        $channel = SocialChannelsRepository::find((int)($outbox['channel_id'] ?? 0));
        if ($channel !== null && (string)($channel['driver'] ?? '') === 'sites') {
            $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
            $mode = strtolower(trim((string)($settings['mode'] ?? 'mount')));
            if ($mode !== 'cms') {
                $postId = (int)($outbox['post_id'] ?? 0);
                $post = $postId > 0 ? SocialPostsRepository::find($postId) : null;
                $slug = $post !== null ? trim((string)($post['slug'] ?? ''), '/') : '';
                if ($slug !== ''
                    && SocialPostsRepository::findStorefrontByChannelSlug((int)$channel['id'], $slug) !== null
                ) {
                    $url = $this->buildLinkRw($settings, $slug);
                    if ($url !== '' && $url[0] !== '/') {
                        $url = '/' . $url;
                    }

                    return new SocialPublishResult(
                        ok: true,
                        externalId: (string)$postId,
                        externalUrl: $url,
                        externalIds: [
                            'mode' => 'mount',
                            'site_host_id' => (int)($settings['site_host_id'] ?? 0),
                            'post_id' => $postId,
                            'reconciled' => true,
                        ],
                    );
                }
            }
        }

        $pageId = (int)($outbox['external_id'] ?? 0);
        if ($pageId < 1 || !class_exists('PageCategoriesRepository', false)) {
            return null;
        }
        $page = PageCategoriesRepository::find($pageId);
        if ($page === null) {
            return null;
        }

        return new SocialPublishResult(
            ok: true,
            externalId: (string)$pageId,
            externalUrl: (string)($page['link_rw'] ?? $page['link'] ?? ''),
            externalIds: ['cms_page_id' => $pageId],
        );
    }

    /** @param array<string,mixed> $settings */
    private function buildLinkRw(array $settings, string $slug): string
    {
        $prefix = trim((string)($settings['url_prefix'] ?? '/blog'), '/');
        $slug = trim($slug, '/');
        if ($prefix === '') {
            return '/' . $slug;
        }

        return '/' . $prefix . '/' . $slug;
    }

    /** @param array<string,mixed> $post */
    private function buildDatas(array $post): string
    {
        $parts = [];
        $seoTitle = trim((string)($post['seo_title'] ?? ''));
        $seoDesc = trim((string)($post['seo_description'] ?? ''));
        if ($seoTitle !== '') {
            $parts[] = 'title=' . $seoTitle;
        }
        if ($seoDesc !== '') {
            $parts[] = 'description=' . $seoDesc;
        }
        $utm = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $k) {
            $v = trim((string)($post[$k] ?? ''));
            if ($v !== '') {
                $utm[] = $k . '=' . rawurlencode($v);
            }
        }
        if ($utm !== []) {
            $parts[] = 'utm=' . implode('&', $utm);
        }

        return implode("\n", $parts);
    }

    private function slugify(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? '';
        $s = trim($s, '-');

        return $s !== '' ? $s : 'post';
    }
}
