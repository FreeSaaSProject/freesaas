<?php
declare(strict_types=1);

/**
 * In-process embed API for other modules (hard-require bi when the screen needs a report).
 *
 *   BiPanel::html('masseur_shifts', ['year' => 2026, 'month' => 3]);
 *   BiPanel::render('clinic_load', $params); // echoes + Assets::need('bi')
 */
final class BiPanel
{
    /**
     * Run a family and return the engine result (sections, title, params, …).
     *
     * @param array<string,mixed> $params
     * @param array{permission?:string,skip_acl?:bool} $opts
     * @return array<string,mixed>
     */
    public static function run(string $familyId, array $params = [], array $opts = []): array
    {
        self::assertAcl($opts);
        $familyId = trim($familyId);
        if ($familyId === '') {
            throw new InvalidArgumentException('family_required');
        }
        return ReportRegistry::run($familyId, $params);
    }

    /**
     * Run + render section HTML (charts need Assets::need('bi') on the host page, or use render()).
     *
     * @param array<string,mixed> $params
     * @param array{permission?:string,skip_acl?:bool,wrap?:bool} $opts
     */
    public static function html(string $familyId, array $params = [], array $opts = []): string
    {
        $result = self::run($familyId, $params, $opts);
        $report = is_array($result) ? $result : [];
        $body = ReportRenderer::sectionsHtml($report);
        if (!empty($opts['wrap'])) {
            return '<div class="bi-panel" data-bi-family="' . e($familyId) . '">' . $body . '</div>';
        }
        return $body;
    }

    /**
     * Echo HTML and queue BI CSS/JS (ECharts boot via bi.js).
     *
     * @param array<string,mixed> $params
     * @param array{permission?:string,skip_acl?:bool,wrap?:bool} $opts
     */
    public static function render(string $familyId, array $params = [], array $opts = []): void
    {
        if (class_exists('Assets', false)) {
            Assets::need('bi');
        }
        echo self::html($familyId, $params, $opts);
    }

    /**
     * @param array{permission?:string,skip_acl?:bool} $opts
     */
    private static function assertAcl(array $opts): void
    {
        if (!empty($opts['skip_acl'])) {
            return;
        }
        if (!class_exists('Auth', false)) {
            return;
        }
        $perm = trim((string)($opts['permission'] ?? 'bi.manage'));
        if ($perm === '') {
            return;
        }
        if (!Auth::can($perm)) {
            throw new RuntimeException('bi_panel_forbidden');
        }
    }
}
