<?php
declare(strict_types=1);

/**
 * Storefront mount for sites channels: serve posts at url_prefix/slug without
 * duplicating content into base_page_categories (mode=mount, default).
 */
final class SocialFront
{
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
     * @return list<string>
     */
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

    /**
     * @return list<array<string,mixed>>
     */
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
     * Normalized url_prefix paths whose nav item must stay a plain link (no CMS children).
     *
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
        // Mount channels own /prefix/ by default so the listing is social, not CMS children.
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
    private static function renderIndex(array $channel, string $prefix, ?array $posts = null, string $heading = ''): void
    {
        $posts = $posts ?? SocialPostsRepository::listStorefrontForChannel((int)$channel['id']);
        $name = $heading !== '' ? $heading : self::indexTitle($channel, $prefix);
        $parts = ['<div class="page-section prose social-blog-index"><ul class="social-blog-list">'];
        foreach ($posts as $post) {
            $slug = trim((string)($post['slug'] ?? ''), '/');
            if ($slug === '') {
                continue;
            }
            $href = ($prefix === '' ? '' : $prefix) . '/' . $slug . '/';
            $title = trim((string)($post['title'] ?? '')) !== '' ? (string)$post['title'] : $slug;
            $author = self::resolveAuthorName($post);
            $date = self::formatDate((int)($post['publish_at'] ?? 0), (string)($post['timezone'] ?? ''));
            if ($date === '' && (int)($post['dt_create'] ?? 0) > 0) {
                $date = self::formatDate((int)$post['dt_create'], (string)($post['timezone'] ?? ''));
            }
            $cover = self::coverUrl($post);
            $metaBits = [];
            if ($date !== '') {
                $metaBits[] = '<span class="social-blog-date">' . e($date) . '</span>';
            }
            if ($author !== '') {
                $metaBits[] = '<span class="social-blog-author">' . e($author) . '</span>';
            }
            $card = '<li class="social-blog-card">';
            if ($cover !== '') {
                $card .= '<a class="social-blog-card__media" href="' . e($href) . '">'
                    . '<img src="' . e($cover) . '" alt="" loading="lazy" decoding="async">'
                    . '</a>';
            }
            $card .= '<div class="social-blog-card__body">'
                . '<a class="social-blog-card__title" href="' . e($href) . '">' . e($title) . '</a>';
            if ($metaBits !== []) {
                $card .= '<p class="social-blog-card__meta muted">' . implode(' · ', $metaBits) . '</p>';
            }
            $excerpt = self::indexExcerpt($post);
            if ($excerpt !== '') {
                $card .= '<p class="social-blog-card__excerpt">' . e($excerpt) . '</p>';
            }
            $card .= '</div></li>';
            $parts[] = $card;
        }
        $parts[] = '</ul></div>';
        $page = [
            'id' => 0,
            'name' => $name,
            'content' => implode("\n", $parts),
            'link' => $prefix === '' ? '/' : $prefix . '/',
            'link_rw' => $prefix === '' ? '/' : $prefix . '/',
            'parent_to' => 0,
            'enabled' => 1,
            'site_host_id' => (int)(($channel['settings']['site_host_id'] ?? 0)),
            'bg_url' => '',
            'num' => 0,
            'datas' => '',
        ];
        SitesFront::renderPage($page);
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
        $posts = SocialPostsRepository::listStorefrontForChannelTagged((int)$channel['id'], (int)$tag['id']);
        $heading = '#' . (string)$tag['name'];
        self::renderIndex($channel, $prefix, $posts, $heading);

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
        $html = trim((string)($post['html_body'] ?? ''));
        if ($html === '') {
            $html = nl2br(e((string)($post['body'] ?? '')), false);
        }
        $title = trim((string)($post['title'] ?? '')) !== ''
            ? (string)$post['title']
            : $slug;
        $seoTitle = trim((string)($post['seo_title'] ?? '')) !== ''
            ? (string)$post['seo_title']
            : $title;
        $descr = (string)($post['seo_description'] ?? '');
        $html = self::stripLeadingTitleHeading($html, $title);
        $byline = self::buildBylineHtml($post, $prefix);
        $content = '<div class="page-section prose social-blog-post">'
            . $byline
            . $html
            . '</div>';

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

    /** @param array<string,mixed> $post */
    private static function buildBylineHtml(array $post, string $prefix): string
    {
        $bits = [];
        $author = self::resolveAuthorName($post);
        if ($author !== '') {
            $bits[] = '<span class="social-blog-author">' . e($author) . '</span>';
        }
        $date = self::formatDate((int)($post['publish_at'] ?? 0), (string)($post['timezone'] ?? ''));
        if ($date !== '') {
            // <span> not <time>: page_html()/html_sanitize allowlist strips unknown tags.
            $bits[] = '<span class="social-blog-date">' . e($date) . '</span>';
        }
        $tags = self::hashtagLinks($post, $prefix);
        if ($tags !== '') {
            $bits[] = '<span class="social-blog-tags">' . $tags . '</span>';
        }
        if ($bits === []) {
            return '';
        }

        return '<p class="social-blog-byline muted">' . implode(' · ', $bits) . '</p>';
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

    /** @param array<string,mixed> $post */
    private static function coverUrl(array $post): string
    {
        $postId = (int)($post['id'] ?? 0);
        if ($postId < 1
            || !class_exists('MediaAttachmentsRepository', false)
            || !class_exists('MediaPublic', false)
        ) {
            return '';
        }
        $fallback = '';
        foreach (MediaAttachmentsRepository::listForOwner('base_social_posts', $postId) as $att) {
            $enriched = MediaPublic::enrich($att);
            $url = (string)($enriched['thumb_url'] ?? '');
            if ($url === '') {
                $url = (string)($enriched['public_url'] ?? '');
            }
            if ($url === '') {
                continue;
            }
            $kind = (string)($att['kind'] ?? '');
            if ($kind === 'cover') {
                return $url;
            }
            if ($fallback === '' && ($kind === 'image' || $kind === 'gallery' || $kind === '')) {
                $fallback = $url;
            }
        }
        if ($fallback !== '') {
            return $fallback;
        }
        $html = (string)($post['html_body'] ?? '');
        if ($html !== '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
            return trim((string)$m[1]);
        }

        return '';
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
        // Locale-specific byline on the post wins over the staff card name.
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

    /** @param array<string,mixed> $post */
    private static function hashtagLinks(array $post, string $prefix): string
    {
        $ids = is_array($post['hashtag_ids'] ?? null) ? $post['hashtag_ids'] : SocialPostsRepository::hashtagIds((int)($post['id'] ?? 0));
        if ($ids === []) {
            return '';
        }
        $base = ($prefix === '' ? '' : $prefix) . '/tag/';
        $links = [];
        foreach ($ids as $hid) {
            $h = SocialHashtagsRepository::find((int)$hid);
            if ($h === null) {
                continue;
            }
            $slug = trim((string)($h['slug'] ?? ''));
            $name = trim((string)($h['name'] ?? ''));
            if ($slug === '' || $name === '') {
                continue;
            }
            $links[] = '<a href="' . e($base . rawurlencode($slug) . '/') . '">#' . e($name) . '</a>';
        }

        return implode(' ', $links);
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

    private static function stripLeadingTitleHeading(string $html, string $title): string
    {
        $title = trim($title);
        if ($title === '' || $html === '') {
            return $html;
        }
        $quoted = preg_quote($title, '/');
        $html = preg_replace('/^\s*<h1[^>]*>\s*' . $quoted . '\s*<\/h1>\s*/iu', '', $html, 1) ?? $html;

        return $html;
    }
}
