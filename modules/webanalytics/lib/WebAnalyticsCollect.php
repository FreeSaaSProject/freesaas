<?php
declare(strict_types=1);

final class WebAnalyticsCollect
{
    /**
     * @param array<string,mixed> $payload
     * @return array{ok:bool,accepted:int,error?:string,status:int}
     */
    public static function accept(array $payload, string $originHost): array
    {
        $key = (string)($payload['k'] ?? $payload['site_key'] ?? '');
        $bind = WebAnalyticsRepository::findBySiteKey($key);
        if ($bind === null || (int)$bind['enabled'] !== 1 || (int)$bind['tracking_enabled'] !== 1) {
            return ['ok' => false, 'accepted' => 0, 'error' => 'unknown_site', 'status' => 404];
        }
        if ($originHost === '' || !self::originAllowed($bind, $originHost)) {
            return ['ok' => false, 'accepted' => 0, 'error' => 'origin_denied', 'status' => 403];
        }
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $tech = WebAnalyticsUa::classify($ua);
        if (!empty($tech['bot'])) {
            return ['ok' => true, 'accepted' => 0, 'status' => 204];
        }
        $ip = class_exists('Auth', false) ? Auth::requestIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!WebAnalyticsThrottle::allow($ip !== '' ? $ip : '0.0.0.0')) {
            return ['ok' => false, 'accepted' => 0, 'error' => 'rate_limited', 'status' => 429];
        }
        $hostId = (int)$bind['host_id'];
        $day = WebAnalyticsRepository::dayForHost($bind);
        $country = WebAnalyticsGeoip::country($ip);
        $events = $payload['e'] ?? $payload['events'] ?? [];
        if (!is_array($events)) {
            $events = [];
        }
        $max = WebAnalyticsConfig::maxBatch();
        if (count($events) > $max) {
            $events = array_slice($events, 0, $max);
        }
        $accepted = 0;
        $pageHits = 0;
        $eventHits = 0;
        $pages = [];
        $sources = [];
        $utms = [];
        $techs = [];
        $goals = [];
        $sawPage = false;
        $pathSet = WebAnalyticsRepository::distinctSet('base_webanalytics_pages', $hostId, $day, 'path');
        $refSet = WebAnalyticsRepository::distinctSet('base_webanalytics_sources', $hostId, $day, 'referrer_host');
        $utmSet = WebAnalyticsRepository::utmTupleSet($hostId, $day);
        foreach ($events as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $type = strtolower(trim((string)($ev['t'] ?? $ev['type'] ?? 'page')));
            $path = self::normalizePath((string)($ev['p'] ?? $ev['path'] ?? '/'));
            $ref = (string)($ev['r'] ?? $ev['referrer'] ?? '');
            $utm = self::utmFrom($ev, (string)($ev['q'] ?? $ev['query'] ?? ''));
            if ($type === 'event') {
                $goal = WebAnalyticsRepository::normalizeGoal((string)($ev['n'] ?? $ev['name'] ?? ''));
                if ($goal === '' || !WebAnalyticsRepository::goalEnabled($hostId, $goal)) {
                    continue;
                }
                $goals[$goal] = ($goals[$goal] ?? 0) + 1;
                $eventHits++;
                $accepted++;
                continue;
            }
            $path = self::capPath($path, $pages, $pathSet);
            $pages[$path] = ($pages[$path] ?? 0) + 1;
            $src = self::sourceFrom($ref, (string)$bind['host']);
            $srcKey = $src['channel'] . "\t" . $src['referrer_host'];
            $sources[$srcKey] = ($sources[$srcKey] ?? 0) + 1;
            if ($utm !== null) {
                $uk = implode("\t", $utm);
                $utms[$uk] = ($utms[$uk] ?? 0) + 1;
            }
            $tk = $tech['device'] . "\t" . $tech['browser'] . "\t" . $tech['os'];
            $techs[$tk] = ($techs[$tk] ?? 0) + 1;
            $pageHits++;
            $accepted++;
            $sawPage = true;
        }
        if ($pageHits > 0) {
            WebAnalyticsRepository::bump('base_webanalytics_daily', ['host_id' => $hostId, 'day' => $day], [
                'pageviews' => $pageHits,
                'events' => $eventHits,
            ]);
            WebAnalyticsRepository::bump('base_webanalytics_countries', [
                'host_id' => $hostId, 'day' => $day, 'country' => $country,
            ], ['hits' => $pageHits]);
            foreach ($pages as $path => $n) {
                WebAnalyticsRepository::bump('base_webanalytics_pages', [
                    'host_id' => $hostId, 'day' => $day, 'path' => $path,
                ], ['hits' => $n]);
            }
            foreach ($sources as $srcKey => $n) {
                [$channel, $refHost] = explode("\t", $srcKey, 2);
                $refHost = self::capReferrer($refHost, $refSet);
                WebAnalyticsRepository::bump('base_webanalytics_sources', [
                    'host_id' => $hostId, 'day' => $day, 'channel' => $channel, 'referrer_host' => $refHost,
                ], ['hits' => $n]);
            }
            foreach ($utms as $uk => $n) {
                $parts = explode("\t", $uk);
                $tuple = self::capUtm($parts, $utmSet);
                WebAnalyticsRepository::bump('base_webanalytics_utm', [
                    'host_id' => $hostId,
                    'day' => $day,
                    'source' => $tuple[0],
                    'medium' => $tuple[1],
                    'campaign' => $tuple[2],
                    'content' => $tuple[3],
                    'term' => $tuple[4],
                ], ['hits' => $n]);
            }
            foreach ($techs as $tk => $n) {
                [$device, $browser, $os] = explode("\t", $tk);
                WebAnalyticsRepository::bump('base_webanalytics_tech', [
                    'host_id' => $hostId, 'day' => $day, 'device' => $device, 'browser' => $browser, 'os' => $os,
                ], ['hits' => $n]);
            }
        } elseif ($eventHits > 0) {
            WebAnalyticsRepository::bump('base_webanalytics_daily', ['host_id' => $hostId, 'day' => $day], [
                'events' => $eventHits,
            ]);
        }
        foreach ($goals as $goal => $n) {
            WebAnalyticsRepository::bump('base_webanalytics_events', [
                'host_id' => $hostId, 'day' => $day, 'goal' => $goal,
            ], ['hits' => $n]);
        }
        if ($sawPage && (int)$bind['uniques_enabled'] === 1) {
            $salt = WebAnalyticsRepository::saltFor($hostId, $day);
            $hash = hash_hmac('sha256', $ip . '|' . $tech['coarse'] . '|' . $hostId, $salt);
            WebAnalyticsRepository::addUnique($hostId, $day, $hash);
        }
        return ['ok' => true, 'accepted' => $accepted, 'status' => 200];
    }

    /**
     * Site host / extra origins, plus this instance Host when the tracked row is a storefront
     * (CMS may be served from the admin hostname, e.g. /site.php).
     *
     * @param array<string,mixed> $bind
     */
    public static function originAllowed(array $bind, string $originHost): bool
    {
        if (SiteHostsRepository::originMatches($bind, $originHost)) {
            return true;
        }
        $kind = SiteHostsRepository::normalizeKind((string)($bind['kind'] ?? 'storefront'));
        if ($kind !== SiteHostsRepository::KIND_STOREFRONT) {
            return false;
        }
        $reqHost = SiteHostsRepository::normalizeHost((string)($_SERVER['HTTP_HOST'] ?? ''));
        return $reqHost !== '' && SiteHostsRepository::normalizeHost($originHost) === $reqHost;
    }

    public static function originHostFromRequest(): string
    {
        $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin !== '') {
            $h = parse_url($origin, PHP_URL_HOST);
            return is_string($h) ? SiteHostsRepository::normalizeHost($h) : '';
        }
        $ref = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
        if ($ref !== '') {
            $h = parse_url($ref, PHP_URL_HOST);
            return is_string($h) ? SiteHostsRepository::normalizeHost($h) : '';
        }
        return '';
    }

    public static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '/';
        }
        if (preg_match('#^https?://#i', $path)) {
            $p = parse_url($path, PHP_URL_PATH);
            $path = is_string($p) && $p !== '' ? $p : '/';
        }
        $q = strpos($path, '?');
        if ($q !== false) {
            $path = substr($path, 0, $q);
        }
        $h = strpos($path, '#');
        if ($h !== false) {
            $path = substr($path, 0, $h);
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/') ?: '/';
        }
        $path = mb_substr($path, 0, WebAnalyticsConfig::maxPathLen());
        return $path === '' ? '/' : $path;
    }

    /**
     * @param array<string,int> $pending
     * @param array<string,true> $known
     */
    private static function capPath(string $path, array $pending, array &$known): string
    {
        if (isset($pending[$path]) || isset($known[$path])) {
            return $path;
        }
        if (count($known) >= WebAnalyticsConfig::maxPathsPerDay()) {
            return '(other)';
        }
        $known[$path] = true;
        return $path;
    }

    /** @param array<string,true> $known */
    private static function capReferrer(string $refHost, array &$known): string
    {
        if (isset($known[$refHost])) {
            return $refHost;
        }
        if (count($known) >= WebAnalyticsConfig::maxReferrersPerDay()) {
            return '(other)';
        }
        $known[$refHost] = true;
        return $refHost;
    }

    /**
     * @param list<string> $parts
     * @param array<string,true> $known
     * @return list<string>
     */
    private static function capUtm(array $parts, array &$known): array
    {
        $tuple = [
            $parts[0] ?? '',
            $parts[1] ?? '',
            $parts[2] ?? '',
            $parts[3] ?? '',
            $parts[4] ?? '',
        ];
        $key = implode("\t", $tuple);
        if (isset($known[$key])) {
            return $tuple;
        }
        if (count($known) >= WebAnalyticsConfig::maxUtmPerDay()) {
            return ['(other)', '', '', '', ''];
        }
        $known[$key] = true;
        return $tuple;
    }

    /** @return array{channel:string,referrer_host:string} */
    private static function sourceFrom(string $referrer, string $siteHost): array
    {
        $referrer = trim($referrer);
        if ($referrer === '') {
            return ['channel' => 'direct', 'referrer_host' => ''];
        }
        $host = parse_url($referrer, PHP_URL_HOST);
        $host = is_string($host) ? SiteHostsRepository::normalizeHost($host) : '';
        $siteHost = SiteHostsRepository::normalizeHost($siteHost);
        if ($host === '' ) {
            return ['channel' => 'direct', 'referrer_host' => ''];
        }
        if ($host === $siteHost || $host === 'www.' . $siteHost || 'www.' . $host === $siteHost) {
            return ['channel' => 'internal', 'referrer_host' => $host];
        }
        $channel = 'referral';
        if (preg_match('/(google|bing|yahoo|yandex|duckduckgo|baidu)\\./', $host)) {
            $channel = 'search';
        } elseif (preg_match('/(facebook|instagram|t\\.co|twitter|x\\.com|vk\\.com|t\\.me|linkedin|tiktok)/', $host)) {
            $channel = 'social';
        }
        return ['channel' => $channel, 'referrer_host' => mb_substr($host, 0, WebAnalyticsConfig::maxReferrerLen())];
    }

    /**
     * @param array<string,mixed> $ev
     * @return list<string>|null
     */
    private static function utmFrom(array $ev, string $query): ?array
    {
        $src = self::clipUtm((string)($ev['us'] ?? $ev['utm_source'] ?? ''));
        $med = self::clipUtm((string)($ev['um'] ?? $ev['utm_medium'] ?? ''));
        $camp = self::clipUtm((string)($ev['uc'] ?? $ev['utm_campaign'] ?? ''));
        $content = self::clipUtm((string)($ev['uo'] ?? $ev['utm_content'] ?? ''));
        $term = self::clipUtm((string)($ev['ut'] ?? $ev['utm_term'] ?? ''));
        if ($src === '' && $query !== '') {
            parse_str(ltrim($query, '?'), $q);
            if (is_array($q)) {
                $src = self::clipUtm((string)($q['utm_source'] ?? ''));
                $med = self::clipUtm((string)($q['utm_medium'] ?? ''));
                $camp = self::clipUtm((string)($q['utm_campaign'] ?? ''));
                $content = self::clipUtm((string)($q['utm_content'] ?? ''));
                $term = self::clipUtm((string)($q['utm_term'] ?? ''));
            }
        }
        if ($src === '' && $med === '' && $camp === '' && $content === '' && $term === '') {
            return null;
        }
        return [$src, $med, $camp, $content, $term];
    }

    private static function clipUtm(string $v): string
    {
        $v = trim($v);
        $v = preg_replace('/[\\x00-\\x1f]/', '', $v) ?? '';
        return mb_substr($v, 0, WebAnalyticsConfig::maxUtmLen());
    }
}
