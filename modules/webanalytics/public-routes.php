<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/webanalytics/collect' => ["methods" => ['POST', 'OPTIONS'], "why" => 'Cookieless web analytics collect (public site key + Origin allowlist)'],
    '/webanalytics/t.js' => ["methods" => ['GET'], "why" => 'Web analytics tracker script'],
];
