<?php
declare(strict_types=1);

/**
 * Storefront blog markup: theme partial `blog_*` first, then modules/social/views/storefront/.
 */
final class SocialBlogViews
{
    /**
     * @param array<string,mixed> $data
     */
    public static function partial(string $name, array $data = []): string
    {
        $themeName = str_starts_with($name, 'blog_') ? $name : ('blog_' . $name);
        $fileName = str_starts_with($name, 'blog_') ? substr($name, 5) : $name;
        $file = '';
        if (class_exists('SiteTheme', false)) {
            $cand = SiteTheme::path('partials/' . $themeName . '.php');
            if (is_file($cand)) {
                $file = $cand;
            }
        }
        if ($file === '') {
            $cand = base_path('modules/social/views/storefront/' . $fileName . '.php');
            if (is_file($cand)) {
                $file = $cand;
            }
        }
        if ($file === '') {
            return '';
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;

        return (string)ob_get_clean();
    }
}
