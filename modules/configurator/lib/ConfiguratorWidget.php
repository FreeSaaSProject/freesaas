<?php
declare(strict_types=1);

/**
 * Where the widget appears on a site.
 *
 *  - Theme authors: `<?= ConfiguratorWidget::html() ?>` in any theme view.
 *  - Content editors: the marker `{{configurator}}` in a CMS page body.
 *  - Ready page: `/configurator` on every host with the switch on.
 *
 * A page body is sanitized (no classes, no scripts), so the mount point is a plain link
 * `#configurator`; styles and the script arrive through `sites.page.inject`.
 */
final class ConfiguratorWidget
{
    public const MARKER = '{{configurator}}';

    /** @var array<string,string>|null script attributes of the widget requested on this page */
    private static ?array $requested = null;

    /** Mount point for a theme view; '' when the widget is off for this host. */
    public static function html(): string
    {
        if (!ConfiguratorHosts::currentEnabled()) {
            return '';
        }
        self::request(self::siteAttrs());

        return '<div class="cfgr-slot"><p>' . te('configurator.widget.loading') . '</p></div>';
    }

    /**
     * EventBus `sites.page.render`: swap the marker for a mount point that survives sanitizing.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onPageRender($payload)
    {
        if (!is_array($payload) || strpos((string)($payload['html'] ?? ''), self::MARKER) === false) {
            return $payload;
        }
        $slot = '';
        if (self::$requested !== null || ConfiguratorHosts::currentEnabled()) {
            if (self::$requested === null) {
                self::request(self::siteAttrs());
            }
            $slot = self::slotLink();
        }
        $html = (string)$payload['html'];
        $html = preg_replace('#<p>\s*' . preg_quote(self::MARKER, '#') . '\s*</p>#u', $slot !== '' ? '<p>' . $slot . '</p>' : '', $html) ?? $html;
        $payload['html'] = str_replace(self::MARKER, $slot, $html);

        return $payload;
    }

    /**
     * EventBus `sites.page.inject`: trusted styles and script for a page that asked for the widget.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onPageInject($payload)
    {
        if (!is_array($payload) || self::$requested === null) {
            return $payload;
        }
        $payload['head'] = (string)($payload['head'] ?? '') . self::cssTags();
        $payload['body_end'] = (string)($payload['body_end'] ?? '') . self::scriptTag(self::$requested);

        return $payload;
    }

    /** Body of a synthetic storefront page (`SitesFront::renderPage`). */
    public static function pageBody(string $intro = ''): string
    {
        return ($intro !== '' ? '<p>' . e($intro) . '</p>' : '') . '<p>' . self::MARKER . '</p>';
    }

    /** @param array<string,string> $attrs */
    public static function request(array $attrs): void
    {
        self::$requested = $attrs;
    }

    /** @return array<string,string> */
    public static function siteAttrs(): array
    {
        return [
            'mode' => 'site',
            'catalog' => '/configurator/catalog.json',
            'save' => '/configurator/request',
            'err' => t('configurator.widget.err_load'),
        ];
    }

    /** @return array<string,string> */
    public static function clientAttrs(string $token): array
    {
        return [
            'mode' => 'client',
            'catalog' => '/configurator/d/' . rawurlencode($token) . '?format=json',
            'save' => '/configurator/d/' . rawurlencode($token),
            'err' => t('configurator.widget.err_load'),
        ];
    }

    /** @return array<string,string> */
    public static function managerAttrs(int $dealId): array
    {
        return [
            'mode' => 'manager',
            'catalog' => '/configurator/deals/' . $dealId . '?format=json',
            'save' => '/configurator/deals/' . $dealId,
            'err' => t('configurator.widget.err_load'),
        ];
    }

    public static function cssTags(): string
    {
        $out = '';
        foreach (Assets::urls('configurator') as $url) {
            if (strpos($url, '.css?') !== false) {
                $out .= '<link rel="stylesheet" href="' . e($url) . '">';
            }
        }

        return $out;
    }

    /** @param array<string,string> $attrs */
    public static function scriptTag(array $attrs): string
    {
        $data = '';
        foreach ($attrs as $k => $v) {
            $data .= ' data-' . e($k) . '="' . e($v) . '"';
        }
        $out = '';
        foreach (Assets::urls('configurator') as $url) {
            if (strpos($url, '.js?') !== false) {
                $out .= '<script src="' . e($url) . '" id="cfgr-script"' . $data . ' defer></script>';
            }
        }

        return $out;
    }

    /**
     * Mount point for admin / auth layouts: those queue the module script themselves, so the
     * settings travel on the element.
     *
     * @param array<string,string> $attrs
     */
    public static function slot(array $attrs): string
    {
        $data = '';
        foreach ($attrs as $k => $v) {
            $data .= ' data-' . e($k) . '="' . e($v) . '"';
        }

        return '<div class="cfgr-slot"' . $data . '><p>' . te('configurator.widget.loading') . '</p></div>';
    }

    private static function slotLink(): string
    {
        return '<a href="#configurator" title="configurator">' . te('configurator.widget.loading') . '</a>';
    }
}
