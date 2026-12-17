<?php
declare(strict_types=1);

require_once base_path('modules/core/lib/SystemRepository.php');
require_once base_path('modules/core/lib/SystemLogo.php');

/** All IANA zones, sorted by current UTC offset then id. @return list<string> */
$coreTimezoneIds = static function (): array {
    $ids = DateTimeZone::listIdentifiers(DateTimeZone::ALL);
    if (!is_array($ids) || $ids === []) {
        return ['UTC'];
    }
    $now = time();
    $offsets = [];
    foreach ($ids as $id) {
        try {
            $offsets[$id] = (new DateTimeImmutable('@' . $now))
                ->setTimezone(new DateTimeZone($id))
                ->getOffset();
        } catch (Throwable $e) {
            $offsets[$id] = 0;
        }
    }
    usort($ids, static function (string $a, string $b) use ($offsets): int {
        $oa = $offsets[$a] ?? 0;
        $ob = $offsets[$b] ?? 0;
        if ($oa !== $ob) {
            return $oa <=> $ob;
        }
        return strcmp($a, $b);
    });
    return $ids;
};

/**
 * @return list<array{id:string,label:string,group:string}>
 */
$coreTimezoneOptions = static function (string $current) use ($coreTimezoneIds): array {
    $ids = $coreTimezoneIds();
    if ($current !== '' && !in_array($current, $ids, true)) {
        array_unshift($ids, $current);
    }
    $now = time();
    $out = [];
    foreach ($ids as $id) {
        $label = $id;
        $group = 'Other';
        $slash = strpos($id, '/');
        if ($slash !== false) {
            $group = substr($id, 0, $slash);
        } elseif ($id === 'UTC' || strncmp($id, 'Etc/', 4) === 0) {
            $group = 'UTC';
        }
        try {
            $offset = (new DateTimeImmutable('@' . $now))
                ->setTimezone(new DateTimeZone($id))
                ->format('P');
            $label = $id . ' (UTC' . $offset . ')';
        } catch (Throwable $e) {
            // keep bare id
        }
        $out[] = ['id' => $id, 'label' => $label, 'group' => $group];
    }
    return $out;
};

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';
$row = SystemRepository::basics();
$agentTokenPlain = '';
$agentTokenJustGenerated = false;
$timezone = (string)Config::get('app', 'timezone', 'UTC');
if ($timezone === '') {
    $timezone = 'UTC';
}
$baseUrl = rtrim(trim((string)Config::get('app', 'base_url', '')), '/');
$currency = I18n::currencyCode();
$currencyChoices = I18n::currencyChoices();

/** Normalize/validate optional public origin (https://host). Empty allowed. */
$coreNormalizeBaseUrl = static function (string $raw): string {
    $url = rtrim(trim($raw), '/');
    if ($url === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
        throw new RuntimeException(t('core.settings.base_url.invalid'));
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        throw new RuntimeException(t('core.settings.base_url.invalid'));
    }
    return $url;
};

if ($wantsJson && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $body = json_decode($raw, true);
        if (is_array($body)) {
            foreach ($body as $k => $v) {
                $key = (string)$k;
                if ($key === '' || array_key_exists($key, $_POST)) {
                    continue;
                }
                if (is_bool($v)) {
                    $_POST[$key] = $v ? '1' : '';
                } elseif (is_scalar($v) || $v === null) {
                    $_POST[$key] = (string)($v ?? '');
                }
            }
        }
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'agent_token_generate') {
            if ($wantsJson) {
                AgentHttp::error('agent_token_generate is UI-only', 403);
            }
            if (!Auth::capability('SUPERADMIN_ACCESS')) {
                throw new RuntimeException(t('core.settings.agent_token.forbidden'));
            }
            $token = bin2hex(random_bytes(32));
            Config::set('app', 'agent_token', $token);
            $agentTokenPlain = $token;
            $agentTokenJustGenerated = true;
            $message = t('core.settings.agent_token.generated');
        } elseif (!Auth::capability('SUPERADMIN_ACCESS')) {
            // Instance-wide settings (timezone, currency, base_url, agent kill-switch) are director-only.
            throw new RuntimeException(t('core.settings.err.superadmin'));
        } else {
            // HTML always posts timezone; JSON may omit to keep current.
            if (!$wantsJson || array_key_exists('timezone', $_POST)) {
                $tz = trim((string)($_POST['timezone'] ?? ''));
                if ($tz === '' || !in_array($tz, timezone_identifiers_list(), true)) {
                    throw new RuntimeException(t('core.settings.timezone.invalid'));
                }
                Config::set('app', 'timezone', $tz);
                @date_default_timezone_set($tz);
                Database::reset();
                $timezone = $tz;
            }

            if (!$wantsJson || array_key_exists('currency', $_POST)) {
                $cur = strtoupper(trim((string)($_POST['currency'] ?? '')));
                if ($cur === '' || !in_array($cur, I18n::currencyChoices(), true)) {
                    throw new RuntimeException(t('core.settings.currency.invalid'));
                }
                Config::set('app', 'currency', $cur);
                $currency = $cur;
            }

            if (!$wantsJson || array_key_exists('base_url', $_POST)) {
                $baseUrl = $coreNormalizeBaseUrl((string)($_POST['base_url'] ?? ''));
                Config::set('app', 'base_url', $baseUrl);
            }

            if (!$wantsJson || array_key_exists('robot_id', $_POST)) {
                $robotId = max(0, (int)($_POST['robot_id'] ?? 0));
                if ($robotId > 0) {
                    $urow = UsersRepository::find($robotId);
                    // May be disabled: bot is an author id, not a login account.
                    if ($urow === null) {
                        throw new RuntimeException(t('core.settings.robot.invalid'));
                    }
                }
                Auth::setRobotId($robotId);
            }

            // HTML always posts company; JSON may omit to keep current.
            if (!$wantsJson || array_key_exists('company', $_POST)) {
                SystemRepository::updateBasics([
                    'company' => (string)($_POST['company'] ?? ''),
                ]);
            }

            if (!empty($_POST['logo_remove'])) {
                SystemLogo::remove();
            }

            $upload = $_FILES['logo'] ?? null;
            if (is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                SystemLogo::saveFromUpload($upload);
            }

            // HTML checkbox: absent when unchecked. JSON may omit to keep current.
            if (!$wantsJson || array_key_exists('agent_allow_delete', $_POST)) {
                $allowDel = !empty($_POST['agent_allow_delete']) ? '1' : '0';
                Config::set('app', 'agent_allow_delete', $allowDel);
            }

            if (Auth::capability('SUPERADMIN_ACCESS')
                && (!$wantsJson || array_key_exists('session_cookie_domain', $_POST)
                    || array_key_exists('session_name', $_POST)
                    || array_key_exists('session_remember_days', $_POST)
                    || array_key_exists('session_idle_minutes', $_POST))
            ) {
                if (!$wantsJson || array_key_exists('session_cookie_domain', $_POST)) {
                    $domain = Auth::validateSessionCookieDomain(
                        (string)($_POST['session_cookie_domain'] ?? '')
                    );
                    Config::set('app', 'session_cookie_domain', $domain);
                }
                if (!$wantsJson || array_key_exists('session_name', $_POST)) {
                    $sname = Auth::validateSessionName((string)($_POST['session_name'] ?? ''));
                    Config::set('app', 'session_name', $sname);
                }
                if (!$wantsJson || array_key_exists('session_remember_days', $_POST)) {
                    $days = (int)($_POST['session_remember_days'] ?? 7);
                    if ($days < 1 || $days > 365) {
                        throw new RuntimeException(t('core.settings.session.err.remember_days'));
                    }
                    Config::set('app', 'session_remember_days', (string)$days);
                }
                if (!$wantsJson || array_key_exists('session_idle_minutes', $_POST)) {
                    $idle = (int)($_POST['session_idle_minutes'] ?? 120);
                    if ($idle < 0 || $idle > 7 * 24 * 60) {
                        throw new RuntimeException(t('core.settings.session.err.idle_minutes'));
                    }
                    Config::set('app', 'session_idle_minutes', (string)$idle);
                }
            }

            // Only reachable for SUPERADMIN_ACCESS; extension sections (e.g. assistant name) may rely on that.
            EventBus::emit('core.settings.save', [
                'post' => $_POST,
                'files' => $_FILES,
                'row' => SystemRepository::basics(),
            ]);

            $message = t('core.common.saved');
            $row = SystemRepository::basics();
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'action' => 'save',
                    'message' => $message,
                    'company' => (string)($row['company'] ?? ''),
                    'timezone' => $timezone,
                    'base_url' => $baseUrl,
                    'currency' => $currency,
                    'currency_symbol' => I18n::currencySymbol($currency),
                    'robot_id' => Auth::robotConfiguredId(),
                    'robot_id_effective' => Auth::robotId(),
                    'agent_allow_delete' => AgentHttp::allowsDelete(),
                    'session_cookie_domain' => Auth::normalizeSessionCookieDomain(
                        (string)Config::get('app', 'session_cookie_domain', '')
                    ),
                    'session_name' => (string)Config::get('app', 'session_name', ''),
                    'session_remember_days' => (int)Config::get('app', 'session_remember_days', '7'),
                    'session_idle_minutes' => (int)Config::get('app', 'session_idle_minutes', '120'),
                ]);
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        $agentTokenJustGenerated = false;
        $row = SystemRepository::basics();
        $timezone = (string)Config::get('app', 'timezone', 'UTC');
        $baseUrl = rtrim(trim((string)Config::get('app', 'base_url', '')), '/');
        $currency = I18n::currencyCode();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
        }
    }
}

if ($wantsJson && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    AgentHttp::emit([
        'ok' => true,
        'action' => 'status',
        'company' => (string)($row['company'] ?? ''),
        'timezone' => $timezone,
        'base_url' => $baseUrl,
        'currency' => $currency,
        'currency_symbol' => I18n::currencySymbol($currency),
        'currencies' => $currencyChoices,
        'timezones' => $coreTimezoneIds(),
        'has_logo' => SystemLogo::has(),
        'robot_id' => Auth::robotConfiguredId(),
        'robot_id_effective' => Auth::robotId(),
        'agent_token_configured' => AgentAuth::isConfigured(),
        'agent_allow_delete' => AgentHttp::allowsDelete(),
        'session_cookie_domain' => Auth::normalizeSessionCookieDomain(
            (string)Config::get('app', 'session_cookie_domain', '')
        ),
        'session_name' => (string)Config::get('app', 'session_name', ''),
        'session_remember_days' => (int)Config::get('app', 'session_remember_days', '7'),
        'session_idle_minutes' => (int)Config::get('app', 'session_idle_minutes', '120'),
        'session_cookie_name_effective' => Auth::sessionCookieName(),
    ]);
}

$sections = EventBus::emit('core.settings.sections', [
    'html' => '',
    'agent_html' => '',
    'row' => $row,
]);
$extraHtml = is_array($sections) ? (string)($sections['html'] ?? '') : '';
$agentHtml = is_array($sections) ? (string)($sections['agent_html'] ?? '') : '';

$agentConfigured = AgentAuth::isConfigured();
$canManageAgentToken = Auth::capability('SUPERADMIN_ACCESS');
$canManageSession = $canManageAgentToken;
// Never expose the plaintext token to non-superadmins (Copy / flash after generate).
if (!$canManageAgentToken) {
    $agentTokenPlain = '';
    $agentTokenJustGenerated = false;
} elseif ($agentTokenPlain === '' && $agentConfigured) {
    $agentTokenPlain = AgentAuth::configuredToken();
}
$agentTokenMasked = '';
if ($agentConfigured && $canManageAgentToken && $agentTokenPlain !== '') {
    $len = strlen($agentTokenPlain);
    $agentTokenMasked = $len <= 12
        ? str_repeat('•', $len)
        : (substr($agentTokenPlain, 0, 4) . '…' . substr($agentTokenPlain, -4));
}

$sessionCookieDomain = Auth::normalizeSessionCookieDomain(
    (string)Config::get('app', 'session_cookie_domain', '')
);
$sessionName = (string)Config::get('app', 'session_name', '');
$sessionRememberDays = (int)Config::get('app', 'session_remember_days', '7');
if ($sessionRememberDays < 1) {
    $sessionRememberDays = 7;
}
$sessionIdleMinutes = (int)Config::get('app', 'session_idle_minutes', '120');
if ($sessionIdleMinutes < 0) {
    $sessionIdleMinutes = 120;
}
$adminHost = class_exists('AppRuntime', false) ? AppRuntime::adminHost() : '';
$publicHost = class_exists('AppRuntime', false) ? AppRuntime::publicHost() : '';
$sessionCookieDomainSuggested = Auth::suggestSessionCookieDomain($adminHost, $publicHost);

$robotId = Auth::robotConfiguredId();
$robotStaff = UsersRepository::staffNamesIncluding($robotId > 0 ? [$robotId] : []);

View::render('settings', [
    'title' => t('core.menu.settings'),
    'row' => $row,
    'message' => $message,
    'error' => $error,
    'logoUrl' => SystemLogo::url(SystemLogo::VARIANT_AUTH),
    'hasLogo' => SystemLogo::has(),
    'extraHtml' => $extraHtml,
    'agentHtml' => $agentHtml,
    'timezone' => $timezone,
    'timezoneOptions' => $coreTimezoneOptions($timezone),
    'baseUrl' => $baseUrl,
    'currency' => $currency,
    'currencyChoices' => $currencyChoices,
    'robotId' => $robotId,
    'robotStaff' => $robotStaff,
    'robotEffectiveId' => Auth::robotId(),
    'agentTokenConfigured' => $agentConfigured,
    'agentTokenMasked' => $agentTokenMasked,
    'agentTokenPlain' => $agentTokenPlain,
    'agentTokenJustGenerated' => $agentTokenJustGenerated,
    'canManageAgentToken' => $canManageAgentToken,
    'canManageSession' => $canManageSession,
    'canManageInstance' => $canManageAgentToken,
    'sessionCookieDomain' => $sessionCookieDomain,
    'sessionCookieDomainSuggested' => $sessionCookieDomainSuggested,
    'sessionName' => $sessionName,
    'sessionCookieNameEffective' => Auth::sessionCookieName(),
    'sessionRememberDays' => $sessionRememberDays,
    'sessionIdleMinutes' => $sessionIdleMinutes,
    'agentAllowDelete' => AgentHttp::allowsDelete(),
]);
