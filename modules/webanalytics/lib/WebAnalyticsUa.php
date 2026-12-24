<?php
declare(strict_types=1);

final class WebAnalyticsUa
{
    /** @return array{device:string,browser:string,os:string,bot:bool,coarse:string} */
    public static function classify(string $ua): array
    {
        $u = strtolower($ua);
        $bot = $u === '' || (bool)preg_match('/bot|crawl|spider|slurp|facebookexternalhit|preview|wget|curl|python-requests|httpclient/i', $ua);
        $device = 'desktop';
        if (preg_match('/ipad|tablet|kindle|silk|(android(?!.*mobile))/i', $ua)) {
            $device = 'tablet';
        } elseif (preg_match('/mobi|iphone|ipod|android.*mobile|windows phone/i', $ua)) {
            $device = 'mobile';
        }
        $browser = 'other';
        if (str_contains($u, 'edg/')) {
            $browser = 'edge';
        } elseif (str_contains($u, 'opr/') || str_contains($u, 'opera')) {
            $browser = 'opera';
        } elseif (str_contains($u, 'firefox/')) {
            $browser = 'firefox';
        } elseif (str_contains($u, 'chrome/') || str_contains($u, 'crios/')) {
            $browser = 'chrome';
        } elseif (str_contains($u, 'safari/')) {
            $browser = 'safari';
        }
        $os = 'other';
        if (str_contains($u, 'android')) {
            $os = 'android';
        } elseif (str_contains($u, 'iphone') || str_contains($u, 'ipad') || str_contains($u, 'ios')) {
            $os = 'ios';
        } elseif (str_contains($u, 'mac os') || str_contains($u, 'macintosh')) {
            $os = 'macos';
        } elseif (str_contains($u, 'windows')) {
            $os = 'windows';
        } elseif (str_contains($u, 'linux')) {
            $os = 'linux';
        }
        return [
            'device' => $device,
            'browser' => $browser,
            'os' => $os,
            'bot' => $bot,
            'coarse' => $device . '|' . $browser . '|' . $os,
        ];
    }
}
