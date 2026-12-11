<?php
declare(strict_types=1);

/**
 * Storefront (sites) widget helpers for clinic widget and doctor rating/profile badge.
 */
final class ProdoctorovWidget
{
    public static function clinicHtml(): string
    {
        $html = trim(ProdoctorovConfig::clinicWidgetHtml());
        if ($html !== '') {
            return $html;
        }
        $url = ProdoctorovConfig::clinicProfileUrl();
        if ($url === '') {
            return '';
        }
        return '<a class="prodoctorov-clinic-link" href="' . e($url) . '" target="_blank" rel="noopener noreferrer">'
            . e(t('prodoctorov.widget.reviews_link'))
            . '</a>';
    }

    public static function doctorBadge(int $userId): string
    {
        $doc = ProdoctorovRepository::getDoctorByUserId($userId);
        if ($doc === null) {
            return '';
        }
        $url = trim((string)($doc['PROFILE_URL'] ?? ''));
        $rating = $doc['RATING'] ?? null;
        if ($url === '' && $rating === null) {
            return '';
        }

        $parts = [];
        if ($rating !== null && is_numeric($rating)) {
            $parts[] = '<span class="prodoctorov-rating">'
                . e(t('prodoctorov.widget.rating_label')) . ': '
                . e(number_format((float)$rating, 2, '.', ''))
                . '</span>';
        }
        if ($url !== '') {
            $parts[] = '<a class="prodoctorov-doctor-link" href="' . e($url) . '" target="_blank" rel="noopener noreferrer">'
                . e(t('prodoctorov.widget.reviews_link'))
                . '</a>';
        }
        return '<div class="prodoctorov-doctor-badge">' . implode(' ', $parts) . '</div>';
    }
}
