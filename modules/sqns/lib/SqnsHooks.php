<?php
declare(strict_types=1);

/** Register inbound webhook URL with the MIS. Stub skips the live call. */
final class SqnsHooks
{
    /** @return array{ok:bool,skipped?:bool,message?:string,error?:string,url?:string} */
    public static function register(): array
    {
        $token = trim(SqnsConfig::string('webhook_token', 'CHANGE_ME'));
        if (SqnsConfig::isStub()) {
            $url = ($token !== '' && $token !== 'CHANGE_ME') ? self::publicUrl($token) : '';
            SqnsSyncStateRepository::mark('hook_register', true, '', ['skipped' => 1, 'url' => $url]);
            return ['ok' => true, 'skipped' => true, 'message' => t('sqns.settings.hooks_stub'), 'url' => $url];
        }
        if ($token === '' || $token === 'CHANGE_ME') {
            return ['ok' => false, 'error' => 'webhook_token not configured'];
        }
        $url = self::publicUrl($token);
        if (!SqnsConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        $res = SqnsApiClient::call('POST', 'api/v2/hook_settings', ['urls' => [$url]]);
        if (empty($res['ok'])) {
            $err = (string)($res['error'] ?? 'hook_settings failed');
            SqnsSyncStateRepository::mark('hook_register', false, $err, ['url' => $url]);
            return ['ok' => false, 'error' => $err, 'url' => $url];
        }
        SqnsSyncStateRepository::mark('hook_register', true, '', ['url' => $url]);
        return ['ok' => true, 'message' => t('sqns.settings.hooks_ok'), 'url' => $url];
    }

    public static function publicUrl(string $token): string
    {
        $host = '';
        if (class_exists('Config', false)) {
            $host = trim((string)Config::get('app', 'admin_host', ''));
        }
        if ($host === '') {
            $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
        $scheme = $https ? 'https' : 'https';
        return $scheme . '://' . $host . '/sqns/webhook?token=' . rawurlencode($token);
    }
}
