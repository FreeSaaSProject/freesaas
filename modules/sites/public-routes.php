<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/shop' => ["methods" => ['GET', 'POST'], "why" => 'storefront catalog'],
    '/shop/{id}' => ["methods" => ['GET', 'POST'], "why" => 'storefront product'],
    '/shop/c/{id}' => ["methods" => ['GET', 'POST'], "why" => 'storefront category'],
    '/cart' => ["methods" => ['GET', 'POST'], "why" => 'storefront cart'],
    '/cart/availability' => ["methods" => ['GET'], "why" => 'cart slot availability'],
    '/cart/checkout' => ["methods" => ['POST'], "why" => 'cart checkout'],
    '/promo/{code}' => ["methods" => ['GET'], "why" => 'promo redirect'],
    '/robots.txt' => ["methods" => ['GET'], "why" => 'SEO robots'],
    '/sitemap.xml' => ["methods" => ['GET'], "why" => 'SEO sitemap'],
    '/.well-known/ai-catalog.json' => ["methods" => ['GET', 'OPTIONS'], "why" => 'AI catalog (agent discovery)'],
    '/llms.txt' => ["methods" => ['GET'], "why" => 'site card for LLM readers (llmstxt.org)'],
    '/agent/sites/hosts' => ["methods" => ['GET'], "why" => 'agent_token storefront hosts + themes'],
    '/agent/sites/hosts/theme' => ["methods" => ['POST'], "why" => 'agent_token switch host theme'],
];
