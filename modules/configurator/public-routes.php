<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/configurator' => ["methods" => ['GET'], "why" => 'configurator ready page (storefront host with the switch on; staff preview otherwise 404)'],
    '/configurator/catalog.json' => ["methods" => ['GET'], "why" => 'configurator customer catalog (storefront host with the switch on, or staff)'],
    '/configurator/icon/{id}/{file}' => ["methods" => ['GET'], "why" => 'configurator same-origin module icon (local file or cached download)'],
    '/configurator/request' => ["methods" => ['POST'], "why" => 'configurator site request → intake lead (CSRF, throttle, honeypot, consent)'],
    '/configurator/d/{token}' => ["methods" => ['GET', 'POST'], "why" => 'configurator personal deal link (HMAC-signed token; CSRF + throttle on POST)'],
];
