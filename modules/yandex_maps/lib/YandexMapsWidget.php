<?php
declare(strict_types=1);

final class YandexMapsWidget
{
    public static function reviewsHtml(int $branchId = 0): string
    {
        $row = YandexMapsRepository::getBranch($branchId);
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
        return '<a class="ym-reviews-link" href="' . e($url) . '" target="_blank" rel="noopener">'
            . e(t('yandex_maps.widget.open_reviews'))
            . '</a>';
    }
}
