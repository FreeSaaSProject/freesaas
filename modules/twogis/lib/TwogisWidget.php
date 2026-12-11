<?php
declare(strict_types=1);

final class TwogisWidget
{
    public static function reviewsHtml(int $branchId = 0): string
    {
        $row = TwogisRepository::getBranch($branchId);
        if (!is_array($row) || empty($row['ENABLED'])) {
            return '';
        }
        $widget = trim((string)($row['WIDGET_HTML'] ?? ''));
        if ($widget !== '') {
            return $widget;
        }
        $url = trim((string)($row['MAP_URL'] ?? ''));
        if ($url === '') {
            return '';
        }
        return '<a class="tg-reviews-link" href="' . e($url) . '" target="_blank" rel="noopener">'
            . e(t('twogis.widget.open_reviews'))
            . '</a>';
    }
}
