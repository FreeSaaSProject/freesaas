<?php
declare(strict_types=1);

final class Router
{
    /** @var array<string,string> */
    private static $params = [];

    /** @var array|null */
    private static $matched = null;

    /** @var string|null */
    private static $matchedPattern = null;

    public static function param(string $name, $default = null)
    {
        return self::$params[$name] ?? $default;
    }

    /** @return array<string,string> */
    public static function params(): array
    {
        return self::$params;
    }

    /** @return array|null Current matched route definition (after dispatch match). */
    public static function matchedRoute(): ?array
    {
        return self::$matched;
    }

    public static function matchedPattern(): ?string
    {
        return self::$matchedPattern;
    }

    public static function matchedPermission(): ?string
    {
        $perm = self::$matched['permission'] ?? null;
        return is_string($perm) && $perm !== '' ? $perm : null;
    }

    /**
     * Run a route handler with temporary route params (assistant / in-process ops).
     *
     * @param array<string,string> $params
     * @param array<string,mixed>|null $matched
     */
    public static function invokeHandler(callable $handler, array $params = [], ?array $matched = null, ?string $pattern = null): void
    {
        $prevParams = self::$params;
        $prevMatched = self::$matched;
        $prevPattern = self::$matchedPattern;
        self::$params = $params;
        self::$matched = $matched;
        self::$matchedPattern = $pattern;
        try {
            EventBus::emit('router.matched', [
                'pattern' => $pattern,
                'path' => request_path(),
                'method' => strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
                'route' => $matched,
                'params' => $params,
                'in_process' => true,
            ]);
            $handler();
        } finally {
            EventBus::emit('router.invoke_after', [
                'pattern' => $pattern,
                'route' => $matched,
                'params' => $params,
            ]);
            self::$params = $prevParams;
            self::$matched = $prevMatched;
            self::$matchedPattern = $prevPattern;
        }
    }

    /**
     * Resolve a registered route pattern against a concrete path (or pattern + param map).
     *
     * @param array<string,mixed> $pathArgs values for {placeholders}
     * @return array{pattern:string,route:array,params:array<string,string>}|null
     */
    public static function resolvePattern(string $pattern, array $pathArgs = []): ?array
    {
        $routes = ModuleManager::routes();
        if (!isset($routes[$pattern])) {
            return null;
        }
        $params = [];
        if (preg_match_all('/\{\*?([a-zA-Z_][a-zA-Z0-9_]*)\}/', $pattern, $m)) {
            foreach ($m[1] as $name) {
                if (!array_key_exists($name, $pathArgs)) {
                    return null;
                }
                $params[$name] = (string)$pathArgs[$name];
            }
        }
        return [
            'pattern' => $pattern,
            'route' => $routes[$pattern],
            'params' => $params,
        ];
    }

    /**
     * Compile a route pattern to a regex. `{name}` = one path segment; `{*name}` = greedy
     * rest (slashes allowed). Static segments are preg_quoted (so `.php` is literal).
     */
    public static function patternToRegex(string $pattern): string
    {
        $parts = preg_split('/(\{\*?[a-zA-Z_][a-zA-Z0-9_]*\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return '#^' . preg_quote($pattern, '#') . '$#';
        }
        $out = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match('/^\{\*([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $part, $m)) {
                $out .= '(?P<' . $m[1] . '>.+)';
            } elseif (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $part, $m)) {
                $out .= '(?P<' . $m[1] . '>[^/]+)';
            } else {
                $out .= preg_quote($part, '#');
            }
        }
        return '#^' . $out . '$#';
    }

    public static function dispatch(): void
    {
        $path = request_path();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $routes = ModuleManager::routes();

        $matched = null;
        $matchedPattern = null;
        $params = [];

        if (isset($routes[$path])) {
            $matched = $routes[$path];
            $matchedPattern = (string)$path;
        } else {
            $bestLen = -1;
            foreach ($routes as $pattern => $route) {
                if (strpos($pattern, '{') === false) {
                    continue;
                }
                $regex = self::patternToRegex($pattern);
                if (preg_match($regex, $path, $m)) {
                    $len = strlen($pattern);
                    if ($len > $bestLen) {
                        $bestLen = $len;
                        $matched = $route;
                        $matchedPattern = (string)$pattern;
                        $params = [];
                        foreach ($m as $k => $v) {
                            if (!is_int($k)) {
                                $params[$k] = rawurldecode((string)$v);
                            }
                        }
                    }
                }
            }
        }

        self::$matched = is_array($matched) ? $matched : null;
        self::$matchedPattern = $matchedPattern;

        if ($matched === null) {
            $nf = EventBus::emit('router.not_found', [
                'path' => $path,
                'method' => $method,
                'handled' => false,
            ]);
            if (!empty($nf['handled'])) {
                return;
            }
            http_response_code(404);
            $layout = (class_exists('AppRuntime', false) && AppRuntime::isStorefront()) ? '' : 'layout';
            if ($layout === '' && class_exists('SiteTheme', false)) {
                SiteTheme::render('error', [
                    'title' => t('sites.error.not_found_title'),
                    'message' => t('sites.error.not_found_message'),
                    'hint' => $path,
                ], 'layout');
                return;
            }
            // Anonymous visitors (bots, probes like /llm.txt): bare auth shell, no staff chrome,
            // no route/module internals.
            if (!Auth::check()) {
                View::render('error', [
                    'title' => t('core.common.not_found'),
                    'message' => t('core.router.err.not_found_public'),
                ], 'layout_auth');
                return;
            }
            View::render('error', [
                'title' => t('core.common.not_found'),
                'message' => t('core.router.err.not_found_route', ['path' => $path]),
                'hint' => t('core.router.err.not_found_hint'),
            ], $layout === '' ? 'layout' : $layout);
            return;
        }

        self::$params = $params;
        $route = $matched;
        $methods = $route['methods'] ?? ['GET', 'POST'];
        if (!in_array($method, $methods, true)) {
            http_response_code(405);
            echo 'Method not allowed';
            return;
        }

        $moduleId = $route['module'] ?? null;
        if ($moduleId && !ModuleManager::isEnabled($moduleId)) {
            http_response_code(503);
            // Same as 404: anonymous visitors get the bare auth shell, no module id or hints.
            if (!Auth::check()) {
                View::render('error', [
                    'title' => t('core.common.not_found'),
                    'message' => t('core.router.err.not_found_public'),
                ], 'layout_auth');
                return;
            }
            View::render('error', [
                'title' => t('core.router.err.module_disabled_title'),
                'message' => t('core.router.err.module_disabled_msg', ['id' => (string)$moduleId]),
                'hint' => ModuleManager::get($moduleId)['_block_reason'] ?? t('core.router.err.module_disabled_hint'),
            ]);
            return;
        }

        $perm = $route['permission'] ?? null;
        $public = !empty($route['public']);
        $capability = $route['capability'] ?? null;
        $needsAuth = !$public
            || ($perm !== null && $perm !== '')
            || (is_string($capability) && $capability !== '');
        $unsafe = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        // Force session guard on mutations and capability gates (fresh rights / epoch).
        $forceGuard = $unsafe || (is_string($capability) && $capability !== '');
        $wantJson = class_exists('AgentHttp', false) && AgentHttp::wantsJson();
        if ($needsAuth && !Auth::check($forceGuard)) {
            $why = Auth::lastCheckFail();
            if ($wantJson) {
                AgentHttp::error(
                    $why !== '' ? ('auth:' . $why) : 'Unauthorized',
                    401,
                    ['error_code' => $why !== '' ? $why : 'unauthorized']
                );
            }
            // logout() inside check() may have destroyed the session — restart for flash.
            Auth::startSession();
            $explain = ['idle', 'auth_epoch', 'disabled', 'expired', 'user_missing', 'session_cleared'];
            if ($why !== '' && in_array($why, $explain, true)) {
                $_SESSION['auth_redirect_reason'] = $why;
            }
            redirect('/login');
        }
        // permission/capability always enforce Auth::can — never skip for anonymous
        // even if a route was mistakenly marked public => true.
        if ($perm && !Auth::can($perm)) {
            $permId = (string)$perm;
            $label = class_exists('UsersRepository', false)
                ? UsersRepository::permissionLabel($permId)
                : $permId;
            $message = t('core.router.err.missing_perm', ['label' => $label]);
            if ($wantJson) {
                $probe = Auth::accessProbe($permId);
                AgentHttp::error(
                    $message,
                    403,
                    [
                        'error_code' => 'forbidden',
                        'permission' => $permId,
                        'permission_label' => $label,
                        'probe' => $probe,
                    ]
                );
            }
            http_response_code(403);
            View::render('error', [
                'title' => t('core.common.forbidden'),
                'message' => $message,
                'hint' => t('core.router.err.tech_id', ['id' => $permId]),
            ]);
            return;
        }
        if (is_string($capability) && $capability !== '' && !Auth::capability($capability)) {
            $capId = (string)$capability;
            $label = class_exists('StatusesRepository', false)
                ? StatusesRepository::capabilityLabel($capId)
                : $capId;
            $message = t('core.router.err.missing_cap', ['label' => $label]);
            if ($wantJson) {
                AgentHttp::error(
                    $message,
                    403,
                    [
                        'error_code' => 'forbidden',
                        'capability' => $capId,
                        'capability_label' => $label,
                    ]
                );
            }
            http_response_code(403);
            View::render('error', [
                'title' => t('core.common.forbidden'),
                'message' => $message,
                'hint' => t('core.router.err.tech_id', ['id' => $capId]),
            ]);
            return;
        }

        // Demo stand: block mutations before CSRF so probes get 403 (not CSRF 422).
        // Allowlist: login/logout/locale + /cron/* + /agent/* (see DemoMode).
        if (class_exists('DemoMode', false)
            && DemoMode::denyUnsafeIfReadonly($path, $method, $wantJson)
        ) {
            return;
        }

        // CSRF + same-site for unsafe methods (cookie session). Token-auth paths exempt.
        $csrfOff = array_key_exists('csrf', $route) && $route['csrf'] === false;
        if ($unsafe && !$csrfOff && !Csrf::isExemptPath($path)) {
            if (!Csrf::isSameSiteRequest()) {
                Csrf::deny('cross_site');
            }
            if (!Csrf::verify()) {
                Csrf::deny('csrf');
            }
        }

        $handler = $route['handler'];
        StageTiming::mark('Route match & auth');
        EventBus::emit('router.matched', [
            'pattern' => $matchedPattern,
            'path' => $path,
            'method' => $method,
            'route' => $route,
            'params' => self::$params,
            'in_process' => false,
        ]);
        $handler();
    }
}
