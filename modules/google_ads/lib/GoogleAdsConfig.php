<?php
declare(strict_types=1);

final class GoogleAdsConfig
{
    private const SECTION = 'google_ads';

    public static function ingestSecret(): string
    {
        return trim((string)Config::get(self::SECTION, 'ingest_secret', ''));
    }

    public static function defaultCurrency(): string
    {
        $c = strtoupper(trim((string)Config::get(self::SECTION, 'default_currency', 'USD')));
        return strlen($c) === 3 ? $c : 'USD';
    }

    public static function publicUrl(): string
    {
        $url = rtrim(trim((string)Config::get(self::SECTION, 'public_url', '')), '/');
        if ($url !== '') {
            return $url;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return $scheme . '://' . $host;
    }

    public static function ingestUrl(): string
    {
        return self::publicUrl() . '/google-ads/ingest';
    }

    public static function generateSecret(): string
    {
        $s = bin2hex(random_bytes(24));
        Config::set(self::SECTION, 'ingest_secret', $s);
        return $s;
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        $cur = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($in['default_currency'] ?? 'USD')) ?? 'USD');
        Config::set(self::SECTION, 'default_currency', strlen($cur) === 3 ? $cur : 'USD');
        Config::set(self::SECTION, 'public_url', rtrim(trim((string)($in['public_url'] ?? '')), '/'));
        if (!empty($in['generate_secret'])) {
            self::generateSecret();
        } elseif (trim((string)($in['ingest_secret'] ?? '')) !== '') {
            Config::set(self::SECTION, 'ingest_secret', trim((string)$in['ingest_secret']));
        }
    }

    /** Safe for JSON/agents: never contains the secret. */
    public static function maskedSummary(): array
    {
        return [
            'ingest_url' => self::ingestUrl(),
            'ingest_secret_set' => self::ingestSecret() !== '',
            'default_currency' => self::defaultCurrency(),
            'public_url' => rtrim(trim((string)Config::get(self::SECTION, 'public_url', '')), '/'),
        ];
    }

    /**
     * Google Ads Script template (JavaScript, pasted into Google Ads → Tools → Scripts).
     * Pushes current and previous month totals for the account the script runs in.
     */
    public static function scriptSnippet(string $secret): string
    {
        $secretLit = $secret !== '' ? $secret : 'PASTE_INGEST_SECRET';
        $url = self::ingestUrl();
        return <<<JS
// FreeSaaS ← Google Ads: push monthly totals (spend, clicks, impressions).
// Schedule this script daily in Google Ads (Tools → Bulk actions → Scripts).
var ENDPOINT = '{$url}';
var SECRET = '{$secretLit}';

function main() {
  var account = AdsApp.currentAccount();
  var tz = account.getTimeZone();
  var now = new Date();
  var prev = new Date(now.getFullYear(), now.getMonth() - 1, 15);
  var ranges = [
    {range: 'THIS_MONTH', ym: Utilities.formatDate(now, tz, 'yyyy-MM')},
    {range: 'LAST_MONTH', ym: Utilities.formatDate(prev, tz, 'yyyy-MM')}
  ];
  ranges.forEach(function (r) {
    var s = account.getStatsFor(r.range);
    var body = {
      account_id: account.getCustomerId(),
      year_month: r.ym,
      spend: s.getCost(),
      clicks: s.getClicks(),
      impressions: s.getImpressions()
    };
    var resp = UrlFetchApp.fetch(ENDPOINT, {
      method: 'post',
      contentType: 'application/json',
      headers: {'X-Google-Ads-Secret': SECRET},
      payload: JSON.stringify(body),
      muteHttpExceptions: true
    });
    Logger.log(r.ym + ' → HTTP ' + resp.getResponseCode() + ' ' + resp.getContentText());
  });
}
JS;
    }
}
