<?php
declare(strict_types=1);

/**
 * Storefront mount for sites channels: serve posts at url_prefix/slug without
 * duplicating content into base_page_categories (mode=mount, default).
 */
final class SocialFront
{
    /** @var array<string,mixed>|null SEO/OG/JSON-LD bag for sites.page.inject */
    private static $injectSeo = null;

    /** When true, sites.page.inject embeds blog.css (mount pages or home latest block). */
    private static bool $needBlogCss = false;

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onSitesFrontResolve(array $payload): array
    {
        if (!empty($payload['handled']) || !AppRuntime::isStorefront()) {
            return $payload;
        }
        if (!ModuleManager::isEnabled('social') || !class_exists('SitesFront', false)) {
            return $payload;
        }
        $path = (string)($payload['path'] ?? '');
        if ($path === '' || $path === '/') {
            return $payload;
        }
        if (!self::tryRender($path)) {
            return $payload;
        }
        $payload['handled'] = true;

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onSitemap(array $payload): array
    {
        $base = rtrim((string)($payload['base'] ?? ''), '/');
        $urls = is_array($payload['urls'] ?? null) ? $payload['urls'] : [];
        foreach (self::sitemapPaths() as $path) {
            $urls[] = $base !== '' ? $base . $path : $path;
        }
        $payload['urls'] = $urls;

        return $payload;
    }

    /**
     * Head/body chrome for blog mounts (CSS, OG, JSON-LD, progress JS).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onPageInject(array $payload): array
    {
        $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        $needCss = self::$needBlogCss || self::pathIsUnderMount($path) || self::$injectSeo !== null;
        if ($needCss) {
            $cssPath = base_path('modules/social/assets/css/blog.css');
            if (is_file($cssPath)) {
                $payload['head'] = (string)($payload['head'] ?? '')
                    . '<style>' . (string)file_get_contents($cssPath) . '</style>' . "\n";
            }
        }
        $seo = self::$injectSeo;
        if (is_array($seo)) {
            $payload['head'] = (string)($payload['head'] ?? '') . self::seoHeadHtml($seo);
            if (!empty($seo['progress'])) {
                $jsPath = base_path('modules/social/assets/js/blog.js');
                if (is_file($jsPath)) {
                    $payload['body_end'] = (string)($payload['body_end'] ?? '')
                        . '<script>' . (string)file_get_contents($jsPath) . '</script>' . "\n";
                }
            }
        }
        self::$injectSeo = null;
        self::$needBlogCss = false;

        return $payload;
    }

    public static function tryRender(string $path): bool
    {
        $match = self::matchPath($path);
        if ($match === null) {
            return false;
        }
        if (($match['kind'] ?? 'post') === 'tag') {
            return self::renderTag($match['channel'], $match['prefix'], (string)$match['tag']);
        }
        if ($match['slug'] === '') {
            self::renderIndex($match['channel'], $match['prefix']);

            return true;
        }
        $post = SocialPostsRepository::findStorefrontByChannelSlug((int)$match['channel']['id'], $match['slug']);
        if ($post === null) {
            return false;
        }
        self::renderPost($post, $match['channel'], $match['prefix']);

        return true;
    }

    /**
     * Latest posts block for theme home (empty string when nothing to show).
     *
     * @param array<string,mixed> $opts limit, tags[], title, pinned_ids[], show
     */
    public static function renderLatestPartial(array $opts = []): string
    {
        if (isset($opts['show']) && !$opts['show']) {
            return '';
        }
        $data = self::latestForHost($opts);
        if ($data['items'] === []) {
            return '';
        }
        self::$needBlogCss = true;

        return SocialBlogViews::partial('latest', $data);
    }

    /**
     * @param array<string,mixed> $opts
     * @return array{title:string,all_href:string,all_label:string,items:list<array<string,mixed>>,prefix:string}
     */
    public static function latestForHost(array $opts = []): array
    {
        $limit = max(1, min(12, (int)($opts['limit'] ?? 3)));
        $hostId = class_exists('SitesHostContext', false) ? SitesHostContext::id() : 0;
        $channels = self::mountChannels($hostId);
        if ($channels === []) {
            return [
                'title' => (string)($opts['title'] ?? t('social.blog.latest_title')),
                'all_href' => '/blog/',
                'all_label' => t('social.blog.all_articles'),
                'items' => [],
                'prefix' => '/blog',
            ];
        }
        $channel = $channels[0];
        $prefix = self::prefixOf($channel);
        $tagSlugs = is_array($opts['tags'] ?? null) ? $opts['tags'] : [];
        $pinned = is_array($opts['pinned_ids'] ?? null) ? $opts['pinned_ids'] : [];
        $items = [];
        $seen = [];
        foreach ($pinned as $pid) {
            $post = SocialPostsRepository::findStorefrontById((int)$pid, (int)$channel['id']);
            if ($post === null) {
                continue;
            }
            $dto = self::cardDto($post, $prefix, count($items) < 3);
            $items[] = $dto;
            $seen[(int)$post['id']] = true;
            if (count($items) >= $limit) {
                break;
            }
        }
        if (count($items) < $limit) {
            $tagId = 0;
            if ($tagSlugs !== []) {
                $slug = trim((string)$tagSlugs[0]);
                if ($slug !== '') {
                    $tag = SocialHashtagsRepository::findBySlug($slug);
                    $tagId = $tag !== null ? (int)$tag['id'] : 0;
                }
            }
            $pool = $tagId > 0
                ? SocialPostsRepository::listStorefrontForChannelTagged((int)$channel['id'], $tagId, $limit + 6, 0)
                : SocialPostsRepository::listStorefrontForChannel((int)$channel['id'], $limit + 6, 0);
            foreach ($pool as $post) {
                $id = (int)$post['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $items[] = self::cardDto($post, $prefix, count($items) < 3);
                $seen[$id] = true;
                if (count($items) >= $limit) {
                    break;
                }
            }
        }

        return [
            'title' => (string)($opts['title'] ?? t('social.blog.latest_title')),
            'all_href' => ($prefix === '' ? '' : $prefix) . '/',
            'all_label' => t('social.blog.all_articles'),
            'items' => $items,
            'prefix' => $prefix,
        ];
    }

    /** @return list<string> */
    public static function sitemapPaths(): array
    {
        $out = [];
        $hostId = class_exists('SitesHostContext', false) ? SitesHostContext::id() : 0;
        foreach (self::mountChannels($hostId) as $ch) {
            $prefix = self::prefixOf($ch);
            $settings = is_array($ch['settings'] ?? null) ? $ch['settings'] : [];
            if (self::wantsMountIndex($settings) && $prefix !== '') {
                $out[] = $prefix . '/';
            }
            foreach (SocialPostsRepository::listStorefrontForChannel((int)$ch['id']) as $post) {
                $slug = trim((string)($post['slug'] ?? ''), '/');
                if ($slug === '') {
                    continue;
                }
                $out[] = ($prefix === '' ? '' : $prefix) . '/' . $slug . '/';
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array{channel:array<string,mixed>,prefix:string,slug:string,kind?:string,tag?:string}|null
     */
    private static function matchPath(string $path): ?array
    {
        $norm = self::normPath($path);
        $hostId = class_exists('SitesHostContext', false) ? SitesHostContext::id() : 0;
        foreach (self::mountChannels($hostId) as $ch) {
            $prefix = self::prefixOf($ch);
            $prefixNorm = self::normPath($prefix === '' ? '/' : $prefix);
            if ($prefixNorm === '/') {
                continue;
            }
            if ($norm !== $prefixNorm && strpos($norm, $prefixNorm . '/') !== 0) {
                continue;
            }
            $settings = is_array($ch['settings'] ?? null) ? $ch['settings'] : [];
            if ($norm === $prefixNorm) {
                if (!self::wantsMountIndex($settings)) {
                    continue;
                }

                return ['channel' => $ch, 'prefix' => $prefix, 'slug' => '', 'kind' => 'index'];
            }
            $rest = trim(substr($norm, strlen($prefixNorm)), '/');
            if ($rest === '') {
                continue;
            }
            $parts = explode('/', $rest);
            if (count($parts) === 2 && $parts[0] === 'tag' && $parts[1] !== '') {
                return [
                    'channel' => $ch,
                    'prefix' => $prefix,
                    'slug' => '',
                    'kind' => 'tag',
                    'tag' => $parts[1],
                ];
            }
            if (count($parts) !== 1) {
                continue;
            }

            return ['channel' => $ch, 'prefix' => $prefix, 'slug' => $parts[0], 'kind' => 'post'];
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    private static function mountChannels(int $hostId): array
    {
        $out = [];
        foreach (SocialChannelsRepository::listAll(true) as $ch) {
            if ((string)($ch['driver'] ?? '') !== 'sites') {
                continue;
            }
            $settings = is_array($ch['settings'] ?? null) ? $ch['settings'] : [];
            $mode = strtolower(trim((string)($settings['mode'] ?? 'mount')));
            if ($mode === 'cms') {
                continue;
            }
            $chHost = (int)($settings['site_host_id'] ?? 0);
            if ($chHost > 0 && $hostId > 0 && $chHost !== $hostId) {
                continue;
            }
            $out[] = $ch;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public static function menuFlatPrefixes(?int $hostId = null): array
    {
        if ($hostId === null) {
            $hostId = class_exists('SitesHostContext', false) ? SitesHostContext::id() : 0;
        }
        $out = [];
        foreach (self::mountChannels($hostId) as $ch) {
            $prefix = self::prefixOf($ch);
            if ($prefix === '') {
                continue;
            }
            $out[] = self::normPath($prefix);
        }

        return array_values(array_unique($out));
    }

    public static function pathIsUnderMount(string $path, ?int $hostId = null): bool
    {
        $norm = self::normPath($path);
        if ($hostId === null) {
            $hostId = class_exists('SitesHostContext', false) ? SitesHostContext::id() : 0;
        }
        foreach (self::mountChannels($hostId) as $ch) {
            $prefix = self::normPath(self::prefixOf($ch));
            if ($prefix === '/' || $prefix === '') {
                continue;
            }
            if ($norm === $prefix || strpos($norm, $prefix . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $channel */
    private static function prefixOf(array $channel): string
    {
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $prefix = trim((string)($settings['url_prefix'] ?? '/blog'));
        if ($prefix === '' || $prefix === '/') {
            return '';
        }
        if ($prefix[0] !== '/') {
            $prefix = '/' . $prefix;
        }

        return rtrim($prefix, '/');
    }

    /** @param array<string,mixed> $settings */
    private static function wantsMountIndex(array $settings): bool
    {
        if (array_key_exists('mount_index', $settings)) {
            return !empty($settings['mount_index']);
        }
        $mode = strtolower(trim((string)($settings['mode'] ?? 'mount')));

        return $mode !== 'cms';
    }

    private static function normPath(string $path): string
    {
        $path = '/' . trim(rawurldecode($path), '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * @param array<string,mixed> $channel
     * @param list<array<string,mixed>>|null $posts
     */
    private static function renderIndex(
        array $channel,
        string $prefix,
        ?array $posts = null,
        string $heading = '',
        int $total = -1,
        int $pageNum = 1,
        int $perPage = 12,
        string $pagerBase = '',
        ?array $activeTag = null,
        bool $isTagPage = false
    ): void {
        $channelId = (int)$channel['id'];
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $perPage = max(1, min(48, (int)($settings['index_per_page'] ?? $perPage)));
        $tagNavLimit = max(1, min(48, (int)($settings['tag_nav_limit'] ?? 8)));
        $featuredDto = null;
        $excludeIds = [];

        if ($posts === null && !$isTagPage) {
            $pageNum = max(1, (int)($_GET['page'] ?? 1));
            $featuredId = (int)($settings['featured_post_id'] ?? 0);
            $featuredPost = null;
            if ($pageNum === 1) {
                if ($featuredId > 0) {
                    $featuredPost = SocialPostsRepository::findStorefrontById($featuredId, $channelId);
                }
                if ($featuredPost === null) {
                    $latest = SocialPostsRepository::listStorefrontForChannel($channelId, 1, 0);
                    $featuredPost = $latest[0] ?? null;
                }
                if ($featuredPost !== null) {
                    $featuredDto = self::cardDto($featuredPost, $prefix, false);
                    $excludeIds[] = (int)$featuredPost['id'];
                }
            }
            $total = SocialPostsRepository::countStorefrontForChannel($channelId, $excludeIds);
            $posts = SocialPostsRepository::listStorefrontForChannel(
                $channelId,
                $perPage,
                ($pageNum - 1) * $perPage,
                $excludeIds
            );
        } else {
            $pageNum = max(1, $pageNum);
            if ($total < 0) {
                $total = is_array($posts) ? count($posts) : 0;
            }
            if ($posts === null) {
                $posts = [];
            }
        }

        $name = $heading !== '' ? $heading : self::indexTitle($channel, $prefix);
        $lede = !$isTagPage ? trim((string)($settings['index_lede'] ?? '')) : '';
        $cards = [];
        $i = 0;
        foreach ($posts as $post) {
            $cards[] = self::cardDto($post, $prefix, $i >= 3);
            $i++;
        }
        $pagerBase = $pagerBase !== '' ? $pagerBase : (($prefix === '' ? '' : $prefix) . '/');
        $pages = $perPage > 0 ? (int)ceil(max(0, $total) / $perPage) : 1;
        $locale = self::locale();
        $tags = [];
        foreach (SocialHashtagsRepository::topForChannel($channelId, $tagNavLimit) as $h) {
            $slug = trim((string)($h['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }
            $tags[] = [
                'slug' => $slug,
                'name' => SocialHashtagsRepository::displayName($h, $locale),
                'href' => ($prefix === '' ? '' : $prefix) . '/tag/' . rawurlencode($slug) . '/',
                'active' => $activeTag !== null && (int)($activeTag['id'] ?? 0) === (int)$h['id'],
            ];
        }
        $indexHref = ($prefix === '' ? '' : $prefix) . '/';
        $crumbs = [
            ['label' => t('sites.nav.home'), 'href' => '/'],
            ['label' => self::indexTitle($channel, $prefix), 'href' => $isTagPage ? $indexHref : null, 'current' => !$isTagPage],
        ];
        if ($isTagPage && $activeTag !== null) {
            $crumbs[] = [
                'label' => '#' . SocialHashtagsRepository::displayName($activeTag, $locale),
                'current' => true,
            ];
        }

        $html = SocialBlogViews::partial('index', [
            'title' => $name,
            'lede' => $lede,
            'featured' => $featuredDto,
            'cards' => $cards,
            'tags' => $tags,
            'all_topics_href' => $indexHref,
            'all_topics_label' => t('social.blog.all_topics'),
            'all_articles_href' => $indexHref,
            'all_articles_label' => t('social.blog.all_articles'),
            'is_tag' => $isTagPage,
            'empty_label' => t('social.blog.empty'),
            'pager' => $pages > 1 ? [
                'prev_href' => $pageNum > 1 ? self::pageHref($pagerBase, $pageNum - 1) : '',
                'next_href' => $pageNum < $pages ? self::pageHref($pagerBase, $pageNum + 1) : '',
                'prev_label' => t('social.blog.pager.prev'),
                'next_label' => t('social.blog.pager.next'),
                'status' => (string)$pageNum . ' / ' . (string)$pages,
            ] : null,
            'breadcrumbs' => $crumbs,
        ]);

        $listItems = [];
        if ($featuredDto !== null) {
            $listItems[] = $featuredDto;
        }
        foreach ($cards as $c) {
            $listItems[] = $c;
        }
        self::$needBlogCss = true;
        self::$injectSeo = [
            'kind' => $isTagPage ? 'tag' : 'index',
            'title' => $name,
            'description' => $lede !== '' ? $lede : self::clipPlain(implode(' · ', array_column($listItems, 'title')), 160),
            'url' => self::absoluteUrl($pagerBase === '' ? $indexHref : $pagerBase),
            'image' => (string)($featuredDto['cover_url'] ?? ($cards[0]['cover_url'] ?? '')),
            'list' => $listItems,
            'breadcrumbs' => $crumbs,
            'progress' => false,
        ];

        $page = [
            'id' => 0,
            'name' => $name,
            'content' => $html,
            'link' => $indexHref,
            'link_rw' => $indexHref,
            'parent_to' => 0,
            'enabled' => 1,
            'site_host_id' => (int)($settings['site_host_id'] ?? 0),
            'bg_url' => '',
            'num' => 0,
            'datas' => '',
            'meta_title' => $name,
            'meta_descr' => $lede,
        ];
        SitesFront::renderPage($page);
    }

    private static function pageHref(string $basePath, int $page): string
    {
        $basePath = $basePath === '' ? '/' : $basePath;
        if ($basePath[-1] !== '/') {
            $basePath .= '/';
        }

        return $page <= 1 ? $basePath : ($basePath . '?page=' . $page);
    }

    /**
     * @param array<string,mixed> $channel
     */
    private static function renderTag(array $channel, string $prefix, string $tagSlug): bool
    {
        $tag = SocialHashtagsRepository::findBySlug($tagSlug);
        if ($tag === null) {
            return false;
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $perPage = max(1, min(48, (int)($settings['index_per_page'] ?? 12)));
        $pageNum = max(1, (int)($_GET['page'] ?? 1));
        $total = SocialPostsRepository::countStorefrontForChannelTagged((int)$channel['id'], (int)$tag['id']);
        $posts = SocialPostsRepository::listStorefrontForChannelTagged(
            (int)$channel['id'],
            (int)$tag['id'],
            $perPage,
            ($pageNum - 1) * $perPage
        );
        $locale = self::locale();
        $label = SocialHashtagsRepository::displayName($tag, $locale);
        $heading = '#' . $label;
        $pagerBase = ($prefix === '' ? '' : $prefix) . '/tag/' . rawurlencode($tagSlug) . '/';
        self::renderIndex($channel, $prefix, $posts, $heading, $total, $pageNum, $perPage, $pagerBase, $tag, true);

        return true;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $channel
     */
    private static function renderPost(array $post, array $channel, string $prefix): void
    {
        $slug = trim((string)($post['slug'] ?? ''), '/');
        $href = ($prefix === '' ? '' : $prefix) . '/' . $slug . '/';
        $htmlBody = trim((string)($post['html_body'] ?? ''));
        if ($htmlBody === '') {
            $htmlBody = nl2br(e((string)($post['body'] ?? '')), false);
        }
        $title = trim((string)($post['title'] ?? '')) !== ''
            ? (string)$post['title']
            : $slug;
        $seoTitle = trim((string)($post['seo_title'] ?? '')) !== ''
            ? (string)$post['seo_title']
            : $title;
        $descr = (string)($post['seo_description'] ?? '');
        if ($descr === '') {
            $descr = self::indexExcerpt($post);
        }
        $locale = self::locale();
        $processed = self::processArticleBody($htmlBody, $title);
        $htmlBody = $processed['html'];
        $subtitle = $processed['subtitle'];
        $lead = $processed['lead'];
        if ($lead === '') {
            $lead = trim((string)($post['seo_description'] ?? ''));
        }
        $toc = self::extractToc($htmlBody);
        $htmlBody = $toc['html'];
        $cover = self::coverImage($post, $locale, $seoTitle !== '' ? $seoTitle : $title);
        $figures = self::inlineFigures($post, $locale, (string)($cover['attachment_id'] ?? ''), $htmlBody);
        $tags = self::tagDtos($post, $prefix, $locale, 0);
        $author = self::resolveAuthorName($post);
        $date = self::formatDate((int)($post['publish_at'] ?? 0), (string)($post['timezone'] ?? ''));
        if ($date === '' && (int)($post['dt_create'] ?? 0) > 0) {
            $date = self::formatDate((int)$post['dt_create'], (string)($post['timezone'] ?? ''));
        }
        $reading = self::readingMinutes($post);
        $relatedPosts = SocialPostsRepository::listRelatedStorefront(
            (int)$channel['id'],
            (int)$post['id'],
            is_array($post['hashtag_ids'] ?? null) ? $post['hashtag_ids'] : [],
            4
        );
        $related = [];
        foreach ($relatedPosts as $i => $rp) {
            $related[] = self::cardDto($rp, $prefix, true);
        }
        $blogTitle = self::indexTitle($channel, $prefix);
        $indexHref = ($prefix === '' ? '' : $prefix) . '/';
        $crumbs = [
            ['label' => t('sites.nav.home'), 'href' => '/'],
            ['label' => $blogTitle, 'href' => $indexHref],
            ['label' => $title, 'current' => true],
        ];

        $content = SocialBlogViews::partial('article', [
            'title' => $title,
            'subtitle' => $subtitle,
            'lead' => $lead,
            'author' => $author,
            'date' => $date,
            'reading_label' => $reading > 0 ? t('social.blog.reading_time', ['n' => $reading]) : '',
            'cover' => $cover,
            'figures' => $figures,
            'tags' => $tags,
            'toc' => $toc['items'],
            'toc_label' => t('social.blog.toc'),
            'toc_toggle_label' => t('social.blog.toc_toggle'),
            'body_html' => $htmlBody,
            'related' => $related,
            'related_label' => t('social.blog.related'),
            'breadcrumbs' => $crumbs,
        ]);

        self::$needBlogCss = true;
        $ogImage = (string)($cover['full_url'] ?? $cover['src'] ?? '');
        self::$injectSeo = [
            'kind' => 'article',
            'title' => $seoTitle,
            'description' => $descr,
            'url' => self::absoluteUrl($href),
            'image' => $ogImage !== '' ? self::absoluteUrl($ogImage) : '',
            'author' => $author,
            'date' => $date,
            'date_iso' => self::isoDate((int)($post['publish_at'] ?? $post['dt_create'] ?? 0), (string)($post['timezone'] ?? '')),
            'breadcrumbs' => $crumbs,
            'progress' => true,
        ];

        $page = [
            'id' => 0,
            'name' => $title,
            'content' => $content,
            'link' => $href,
            'link_rw' => $href,
            'parent_to' => 0,
            'enabled' => 1,
            'site_host_id' => (int)(($channel['settings']['site_host_id'] ?? 0)),
            'bg_url' => '',
            'num' => 0,
            'datas' => '',
            'meta_title' => $seoTitle,
            'meta_descr' => $descr,
        ];
        SitesFront::renderPage($page);
    }

    /**
     * Article preview through the real storefront pipeline for a post that may be a draft or an
     * unsaved candidate (nothing is read from the public listing, nothing is written). Runs as the
     * channel's site host (theme + locale) and returns the page HTML instead of sending it.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $channel
     * @return array{html:string,host:string,theme:string,locale:string,path:string}
     */
    public static function previewArticle(array $post, array $channel): array
    {
        if (!class_exists('SitesFront', false) || !class_exists('SitesHostContext', false) || !class_exists('SiteTheme', false)) {
            throw new RuntimeException('sites module required');
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $prefix = self::prefixOf($channel);
        if (trim((string)($post['slug'] ?? ''), '/') === '') {
            $post['slug'] = 'preview';
        }
        $info = ['host' => '', 'theme' => '', 'locale' => ''];
        try {
            $html = SitesHostContext::runAs((int)($settings['site_host_id'] ?? 0), static function () use ($post, $channel, $prefix, &$info): string {
                ob_start();
                try {
                    self::renderPost($post, $channel, $prefix);
                } catch (Throwable $e) {
                    ob_end_clean();
                    throw $e;
                }
                $info = [
                    'host' => SitesHostContext::host(),
                    'theme' => SiteTheme::id(),
                    'locale' => self::locale(),
                ];

                return (string)ob_get_clean();
            });
        } finally {
            // renderPost hands SEO/CSS flags to onPageInject; never leak them into the admin response.
            self::$injectSeo = null;
            self::$needBlogCss = false;
        }

        return $info + [
            'html' => $html,
            'path' => ($prefix === '' ? '' : $prefix) . '/' . trim((string)$post['slug'], '/') . '/',
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    private static function cardDto(array $post, string $prefix, bool $lazy): array
    {
        $slug = trim((string)($post['slug'] ?? ''), '/');
        $href = ($prefix === '' ? '' : $prefix) . '/' . $slug . '/';
        $title = trim((string)($post['title'] ?? '')) !== '' ? (string)$post['title'] : $slug;
        $author = self::resolveAuthorName($post);
        $date = self::formatDate((int)($post['publish_at'] ?? 0), (string)($post['timezone'] ?? ''));
        if ($date === '' && (int)($post['dt_create'] ?? 0) > 0) {
            $date = self::formatDate((int)$post['dt_create'], (string)($post['timezone'] ?? ''));
        }
        $locale = self::locale();

        return [
            'id' => (int)($post['id'] ?? 0),
            'href' => $href,
            'title' => $title,
            'excerpt' => self::indexExcerpt($post),
            'author' => $author,
            'date' => $date,
            'cover_url' => self::coverThumbUrl($post),
            'cover_alt' => $title,
            'lazy' => $lazy,
            'tags' => self::tagDtos($post, $prefix, $locale, 3),
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @return list<array{name:string,href:string,slug:string}>
     */
    private static function tagDtos(array $post, string $prefix, string $locale, int $limit): array
    {
        $ids = is_array($post['hashtag_ids'] ?? null)
            ? $post['hashtag_ids']
            : SocialPostsRepository::hashtagIds((int)($post['id'] ?? 0));
        $base = ($prefix === '' ? '' : $prefix) . '/tag/';
        $out = [];
        foreach ($ids as $hid) {
            $h = SocialHashtagsRepository::find((int)$hid);
            if ($h === null) {
                continue;
            }
            $slug = trim((string)($h['slug'] ?? ''));
            $name = SocialHashtagsRepository::displayName($h, $locale);
            if ($slug === '' || $name === '') {
                continue;
            }
            $out[] = [
                'slug' => $slug,
                'name' => $name,
                'href' => $base . rawurlencode($slug) . '/',
            ];
            if ($limit > 0 && count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $channel */
    private static function indexTitle(array $channel, string $prefix): string
    {
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $custom = trim((string)($settings['index_title'] ?? ''));
        if ($custom !== '') {
            return $custom;
        }
        $hostId = (int)($settings['site_host_id'] ?? 0);
        $linkRw = $prefix === '' ? '/' : $prefix . '/';
        if ($hostId > 0
            && class_exists('PageCategoriesRepository', false)
            && method_exists('PageCategoriesRepository', 'findByLinkRwOnHost')
        ) {
            $page = PageCategoriesRepository::findByLinkRwOnHost($linkRw, $hostId);
            $cmsName = trim((string)($page['name'] ?? ''));
            if ($cmsName !== '') {
                return $cmsName;
            }
        }
        $channelName = trim((string)($channel['name'] ?? ''));

        return $channelName !== '' ? $channelName : 'Blog';
    }

    /** Catalog/card cover: prefer thumb for performance. */
    private static function coverThumbUrl(array $post): string
    {
        $att = self::pickCoverAttachment($post);
        if ($att !== null && class_exists('MediaPublic', false)) {
            $enriched = MediaPublic::enrich($att);
            $thumb = (string)($enriched['thumb_url'] ?? '');
            if ($thumb !== '') {
                return $thumb;
            }
            $full = (string)($enriched['public_url'] ?? '');
            if ($full !== '') {
                return $full;
            }
        }

        return self::coverFromHtml($post);
    }

    /**
     * Article hero: full-resolution + srcset (thumb as small candidate).
     *
     * @return array{src:string,srcset:string,sizes:string,alt:string,caption:string,full_url:string,width:int,height:int,attachment_id:string}
     */
    private static function coverImage(array $post, string $locale, string $fallbackAlt): array
    {
        $empty = [
            'src' => '',
            'srcset' => '',
            'sizes' => '(max-width: 900px) 100vw, 900px',
            'alt' => $fallbackAlt,
            'caption' => '',
            'full_url' => '',
            'width' => 0,
            'height' => 0,
            'attachment_id' => '',
        ];
        $att = self::pickCoverAttachment($post);
        if ($att !== null && class_exists('MediaPublic', false)) {
            $attrs = MediaPublic::imageAttrs($att, $locale, '(max-width: 900px) 100vw, 900px');
            if ($attrs['alt'] === '') {
                $attrs['alt'] = $fallbackAlt;
            }
            $attrs['attachment_id'] = (string)(int)($att['id'] ?? 0);

            return $attrs;
        }
        $fromHtml = self::coverFromHtml($post);
        if ($fromHtml === '') {
            return $empty;
        }
        $empty['src'] = $fromHtml;
        $empty['full_url'] = $fromHtml;

        return $empty;
    }

    /** @param array<string,mixed> $post */
    private static function pickCoverAttachment(array $post): ?array
    {
        if (!class_exists('MediaAttachmentsRepository', false)) {
            return null;
        }
        $postId = (int)($post['id'] ?? 0);
        $materialId = (int)($post['material_id'] ?? 0);
        $fallback = null;
        $scan = static function (array $atts) use (&$fallback): ?array {
            foreach ($atts as $att) {
                $kind = (string)($att['kind'] ?? '');
                if ($kind === 'cover') {
                    return $att;
                }
                if ($fallback === null && ($kind === 'image' || $kind === 'gallery' || $kind === '')) {
                    $fallback = $att;
                }
            }

            return null;
        };
        if ($postId > 0) {
            $hit = $scan(MediaAttachmentsRepository::listForOwner('base_social_posts', $postId));
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($materialId > 0) {
            $hit = $scan(MediaAttachmentsRepository::listForOwner('base_social_materials', $materialId));
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($postId > 0 || is_array($post['media'] ?? null)) {
            $media = is_array($post['media'] ?? null) ? $post['media'] : SocialPostsRepository::mediaFor($postId);
            foreach ($media as $row) {
                $aid = (int)($row['media_attachment_id'] ?? 0);
                if ($aid < 1) {
                    continue;
                }
                $att = MediaAttachmentsRepository::find($aid);
                if ($att === null) {
                    continue;
                }
                if ((string)($att['kind'] ?? '') === 'cover') {
                    return $att;
                }
                if ($fallback === null) {
                    $fallback = $att;
                }
            }
        }

        return $fallback;
    }

    /**
     * Non-cover illustrations from post (+ material for locale reuse).
     * Skips attachments already present in article HTML (inline figures).
     *
     * @return list<array<string,mixed>>
     */
    private static function inlineFigures(
        array $post,
        string $locale,
        string $excludeAttachmentId,
        string $htmlBody = ''
    ): array {
        if (!class_exists('MediaAttachmentsRepository', false) || !class_exists('MediaPublic', false)) {
            return [];
        }
        $seen = [];
        $exclude = (int)$excludeAttachmentId;
        if ($exclude > 0) {
            $seen[$exclude] = true;
        }
        foreach (self::mediaAttachmentIdsInHtml($htmlBody) as $htmlId) {
            $seen[$htmlId] = true;
        }
        $htmlUrls = self::imageUrlsInHtml($htmlBody);
        $out = [];
        $collect = static function (array $atts) use (&$out, &$seen, $locale, $htmlUrls): void {
            foreach ($atts as $att) {
                $id = (int)($att['id'] ?? 0);
                $kind = (string)($att['kind'] ?? '');
                if ($id < 1 || isset($seen[$id]) || $kind === 'cover') {
                    continue;
                }
                if ($kind !== 'image' && $kind !== 'gallery' && $kind !== '') {
                    continue;
                }
                $seen[$id] = true;
                $attrs = MediaPublic::imageAttrs($att, $locale, '(max-width: 720px) 100vw, 720px');
                if ($attrs['src'] === '') {
                    continue;
                }
                $srcPath = self::normalizeMediaUrl((string)($attrs['src'] ?? ''));
                $fullPath = self::normalizeMediaUrl((string)($attrs['full_url'] ?? ''));
                if (($srcPath !== '' && isset($htmlUrls[$srcPath]))
                    || ($fullPath !== '' && isset($htmlUrls[$fullPath]))
                ) {
                    continue;
                }
                $attrs['wide'] = $kind === 'gallery';
                $out[] = $attrs;
            }
        };
        $postId = (int)($post['id'] ?? 0);
        $materialId = (int)($post['material_id'] ?? 0);
        if ($postId > 0) {
            $collect(MediaAttachmentsRepository::listForOwner('base_social_posts', $postId));
        }
        if ($materialId > 0) {
            $collect(MediaAttachmentsRepository::listForOwner('base_social_materials', $materialId));
        }

        return $out;
    }

    /** @return list<int> */
    private static function mediaAttachmentIdsInHtml(string $html): array
    {
        if ($html === '' || !preg_match_all('#/media/o/(\d+)/[a-f0-9]{32}#i', $html, $m)) {
            return [];
        }
        $ids = [];
        foreach ($m[1] as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * Normalized image paths found in article HTML (src / srcset / media hrefs).
     *
     * @return array<string,true>
     */
    private static function imageUrlsInHtml(string $html): array
    {
        $urls = [];
        if ($html === '') {
            return $urls;
        }
        if (preg_match_all('/<img\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $tag, $m)) {
                    $path = self::normalizeMediaUrl((string)$m[2]);
                    if ($path !== '') {
                        $urls[$path] = true;
                    }
                }
                if (preg_match('/\bsrcset\s*=\s*(["\'])([^"\']+)\1/i', $tag, $m)) {
                    foreach (preg_split('/\s*,\s*/', (string)$m[2]) ?: [] as $part) {
                        $u = trim((string)explode(' ', trim($part), 2)[0]);
                        $path = self::normalizeMediaUrl($u);
                        if ($path !== '') {
                            $urls[$path] = true;
                        }
                    }
                }
            }
        }
        if (preg_match_all(
            '/(?:href|data-full)\s*=\s*(["\'])([^"\']*\/media\/o\/\d+\/[a-f0-9]{32}[^"\']*)\1/i',
            $html,
            $m
        )) {
            foreach ($m[2] as $u) {
                $path = self::normalizeMediaUrl((string)$u);
                if ($path !== '') {
                    $urls[$path] = true;
                }
            }
        }

        return $urls;
    }

    private static function normalizeMediaUrl(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return strtolower($url);
        }
        $path = (string)($parts['path'] ?? '');
        if ($path === '') {
            return strtolower($url);
        }

        return strtolower($path);
    }

    /** @param array<string,mixed> $post */
    private static function coverFromHtml(array $post): string
    {
        $html = (string)($post['html_body'] ?? '');
        if ($html !== '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
            return trim((string)$m[1]);
        }

        return '';
    }

    /**
     * Demote leading H1 → subtitle when unique; extract article-lead / first lead paragraph.
     *
     * @return array{html:string,subtitle:string,lead:string}
     */
    private static function processArticleBody(string $html, string $title): array
    {
        $subtitle = '';
        $lead = '';
        $titleNorm = self::normHeading($title);
        if ($html !== '' && preg_match('/^\s*<h1(\s[^>]*)?>(.*?)<\/h1>\s*/is', $html, $m)) {
            $h1Text = trim(html_entity_decode(strip_tags((string)$m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($h1Text !== '') {
                if (self::normHeading($h1Text) === $titleNorm) {
                    $html = (string)substr($html, strlen($m[0]));
                } else {
                    $subtitle = $h1Text;
                    $html = (string)substr($html, strlen($m[0]));
                }
            }
        }
        if ($html !== '' && preg_match('/^\s*<p\b([^>]*)>(.*?)<\/p>\s*/is', $html, $m)) {
            $attrs = (string)($m[1] ?? '');
            if (preg_match('/\bclass\s*=\s*(["\'])[^"\']*\barticle-lead\b[^"\']*\1/i', $attrs)
                || preg_match('/\bclass\s*=\s*article-lead\b/i', $attrs)
            ) {
                $lead = trim(html_entity_decode(strip_tags((string)$m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $html = (string)substr($html, strlen($m[0]));
            }
        }
        // Page template already has the H1 — demote/remove any remaining H1 in the body.
        if ($html !== '' && preg_match_all('/<h1(\s[^>]*)?>(.*?)<\/h1>/is', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $full = $m[0];
                $inner = (string)$m[2];
                $text = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text === '' || self::normHeading($text) === $titleNorm) {
                    $html = str_replace($full, '', $html);
                    continue;
                }
                if ($subtitle === '') {
                    $subtitle = $text;
                    $html = str_replace($full, '', $html);
                } else {
                    $html = str_replace($full, '<p class="blog-article__subtitle">' . $inner . '</p>', $html);
                }
            }
        }

        return ['html' => $html, 'subtitle' => $subtitle, 'lead' => $lead];
    }

    private static function normHeading(string $s): string
    {
        $s = mb_strtolower(trim(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return $s;
    }

    /** @param array<string,mixed> $post */
    private static function indexExcerpt(array $post): string
    {
        $seo = trim((string)($post['seo_description'] ?? ''));
        if ($seo !== '') {
            return self::clipPlain($seo, 180);
        }
        $body = trim((string)($post['body'] ?? ''));
        if ($body !== '') {
            return self::clipPlain($body, 180);
        }
        $html = trim((string)($post['html_body'] ?? ''));
        if ($html === '') {
            return '';
        }

        return self::clipPlain(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 180);
    }

    /** @param array<string,mixed> $post */
    private static function readingMinutes(array $post): int
    {
        $text = trim((string)($post['body'] ?? ''));
        if ($text === '') {
            $text = html_entity_decode(strip_tags((string)($post['html_body'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return 0;
        }
        $words = preg_split('/\s+/u', $text) ?: [];
        $n = count(array_filter($words, static fn ($w) => $w !== ''));

        return max(1, (int)ceil($n / 200));
    }

    /**
     * @return array{html:string,items:list<array{id:string,label:string}>}
     */
    private static function extractToc(string $html): array
    {
        $items = [];
        if ($html === '' || !preg_match_all('/<h2(\s[^>]*)?>(.*?)<\/h2>/is', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return ['html' => $html, 'items' => []];
        }
        if (count($matches) < 2) {
            return ['html' => $html, 'items' => []];
        }
        $out = '';
        $cursor = 0;
        $n = 0;
        foreach ($matches as $m) {
            $full = $m[0][0];
            $pos = (int)$m[0][1];
            $attrs = (string)($m[1][0] ?? '');
            $inner = (string)$m[2][0];
            $label = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($label === '') {
                continue;
            }
            $n++;
            $id = 'blog-h2-' . $n;
            if (preg_match('/\sid\s*=\s*["\']([^"\']+)["\']/i', $attrs, $im)) {
                $id = trim((string)$im[1]);
            } else {
                $attrs = rtrim($attrs) . ' id="' . e($id) . '"';
            }
            $out .= substr($html, $cursor, $pos - $cursor);
            $out .= '<h2' . $attrs . '>' . $inner . '</h2>';
            $cursor = $pos + strlen($full);
            $items[] = ['id' => $id, 'label' => $label];
        }
        $out .= substr($html, $cursor);

        return ['html' => $out, 'items' => $items];
    }

    private static function clipPlain(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '' || $max < 1) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text) <= $max) {
                return $text;
            }

            return rtrim(mb_substr($text, 0, $max - 1)) . '…';
        }
        if (strlen($text) <= $max) {
            return $text;
        }

        return rtrim(substr($text, 0, $max - 1)) . '…';
    }

    /** @param array<string,mixed> $post */
    private static function resolveAuthorName(array $post): string
    {
        $fromPost = trim((string)($post['author_name'] ?? ''));
        if ($fromPost !== '') {
            return $fromPost;
        }
        $materialId = (int)($post['material_id'] ?? 0);
        if ($materialId > 0) {
            $m = SocialMaterialsRepository::find($materialId);
            if ($m !== null) {
                $fromMaterial = trim((string)($m['author_name'] ?? ''));
                if ($fromMaterial !== '') {
                    return $fromMaterial;
                }
                if ((string)($m['author_type'] ?? '') === 'user' && (int)($m['author_id'] ?? 0) > 0
                    && class_exists('UsersRepository', false)) {
                    $u = UsersRepository::find((int)$m['author_id']);
                    $name = trim((string)($u['name'] ?? ''));
                    if ($name !== '') {
                        return $name;
                    }
                }
            }
        }
        if ((string)($post['approved_by_type'] ?? '') === 'user' && (int)($post['approved_by_id'] ?? 0) > 0
            && class_exists('UsersRepository', false)) {
            $u = UsersRepository::find((int)$post['approved_by_id']);
            $name = trim((string)($u['name'] ?? ''));
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    private static function formatDate(int $ts, string $timezone): string
    {
        if ($ts < 1) {
            return '';
        }
        $tzName = trim($timezone) !== '' ? trim($timezone) : 'UTC';
        try {
            $dt = new DateTimeImmutable('@' . $ts);
            $dt = $dt->setTimezone(new DateTimeZone($tzName));
        } catch (Throwable $e) {
            $dt = new DateTimeImmutable('@' . $ts);
        }

        return $dt->format('d.m.Y');
    }

    private static function isoDate(int $ts, string $timezone): string
    {
        if ($ts < 1) {
            return '';
        }
        $tzName = trim($timezone) !== '' ? trim($timezone) : 'UTC';
        try {
            $dt = new DateTimeImmutable('@' . $ts);
            $dt = $dt->setTimezone(new DateTimeZone($tzName));
        } catch (Throwable $e) {
            $dt = new DateTimeImmutable('@' . $ts);
        }

        return $dt->format(DateTimeInterface::ATOM);
    }

    private static function locale(): string
    {
        if (class_exists('SitesHostContext', false)) {
            $loc = SitesHostContext::locale();
            if ($loc !== '') {
                return strtolower($loc);
            }
        }
        if (class_exists('I18n', false)) {
            return strtolower((string)I18n::locale());
        }

        return '';
    }

    private static function absoluteUrl(string $pathOrUrl): string
    {
        $pathOrUrl = trim($pathOrUrl);
        if ($pathOrUrl === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $pathOrUrl)) {
            return $pathOrUrl;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') {
            return $pathOrUrl;
        }
        if ($pathOrUrl[0] !== '/') {
            $pathOrUrl = '/' . $pathOrUrl;
        }

        return ($https ? 'https' : 'http') . '://' . $host . $pathOrUrl;
    }

    /** @param array<string,mixed> $seo */
    private static function seoHeadHtml(array $seo): string
    {
        $title = (string)($seo['title'] ?? '');
        $descr = (string)($seo['description'] ?? '');
        $url = (string)($seo['url'] ?? '');
        $image = (string)($seo['image'] ?? '');
        if ($image !== '' && !preg_match('#^https?://#i', $image)) {
            $image = self::absoluteUrl($image);
        }
        $bits = [];
        if ($descr !== '') {
            $bits[] = '<meta property="og:description" content="' . e($descr) . '">';
            $bits[] = '<meta name="twitter:description" content="' . e($descr) . '">';
        }
        if ($title !== '') {
            $bits[] = '<meta property="og:title" content="' . e($title) . '">';
            $bits[] = '<meta name="twitter:title" content="' . e($title) . '">';
        }
        if ($url !== '') {
            $bits[] = '<meta property="og:url" content="' . e($url) . '">';
        }
        if ($image !== '') {
            $bits[] = '<meta property="og:image" content="' . e($image) . '">';
            $bits[] = '<meta name="twitter:image" content="' . e($image) . '">';
        }
        $kind = (string)($seo['kind'] ?? 'article');
        $bits[] = '<meta property="og:type" content="' . e($kind === 'article' ? 'article' : 'website') . '">';
        $bits[] = '<meta name="twitter:card" content="' . e($image !== '' ? 'summary_large_image' : 'summary') . '">';

        $ld = [];
        $crumbs = is_array($seo['breadcrumbs'] ?? null) ? $seo['breadcrumbs'] : [];
        if ($crumbs !== []) {
            $els = [];
            $pos = 1;
            foreach ($crumbs as $c) {
                $item = [
                    '@type' => 'ListItem',
                    'position' => $pos,
                    'name' => (string)($c['label'] ?? ''),
                ];
                if (!empty($c['href'])) {
                    $item['item'] = self::absoluteUrl((string)$c['href']);
                }
                $els[] = $item;
                $pos++;
            }
            $ld[] = [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => $els,
            ];
        }
        if ($kind === 'article') {
            $article = [
                '@context' => 'https://schema.org',
                '@type' => 'BlogPosting',
                'headline' => $title,
                'description' => $descr,
                'mainEntityOfPage' => $url,
            ];
            if ($image !== '') {
                $article['image'] = [$image];
            }
            if (!empty($seo['author'])) {
                $article['author'] = ['@type' => 'Person', 'name' => (string)$seo['author']];
            }
            if (!empty($seo['date_iso'])) {
                $article['datePublished'] = (string)$seo['date_iso'];
            }
            $ld[] = $article;
        } elseif (!empty($seo['list']) && is_array($seo['list'])) {
            $elements = [];
            $pos = 1;
            foreach ($seo['list'] as $it) {
                $elements[] = [
                    '@type' => 'ListItem',
                    'position' => $pos,
                    'url' => self::absoluteUrl((string)($it['href'] ?? '')),
                    'name' => (string)($it['title'] ?? ''),
                ];
                $pos++;
            }
            $ld[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'itemListElement' => $elements,
            ];
        }
        foreach ($ld as $block) {
            $bits[] = '<script type="application/ld+json">'
                . json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . '</script>';
        }

        return implode("\n", $bits) . "\n";
    }
}
