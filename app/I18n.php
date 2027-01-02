<?php
declare(strict_types=1);

/**
 * Lightweight UI localization: dotted keys, PHP array catalogs.
 * Supported locales are discovered from app/lang/*.php (+ optional app.locales ini).
 * UGC and DB status names are not translated here.
 */
final class I18n
{
    public const COOKIE = 'freesaas.locale';

    /** @var list<string>|null null = not discovered yet */
    private static $supported = null;

    /** @var string */
    private static $locale = 'ru';

    /** @var array<string, string>|null */
    private static $catalog = null;

    /** @var bool */
    private static $loaded = false;

    /** @var array<string, array<string, string>> Full locale catalogs (collectCatalogKeys). */
    private static $localeFileCache = [];

    /** @return list<string> */
    public static function supported(): array
    {
        if (self::$supported === null) {
            self::refreshSupported();
        }
        return self::$supported ?? ['ru', 'en'];
    }

    /**
     * Rebuild supported locale list from filesystem and optional config.
     * Config `app.locales` (comma-separated) may pin/order the list; otherwise
     * every `app/lang/{code}.php` is included. Always keeps `ru` as fallback base.
     *
     * @return list<string>
     */
    public static function refreshSupported(): array
    {
        $found = [];
        $langDir = base_path('app/lang');
        if (is_dir($langDir)) {
            foreach (glob($langDir . '/*.php') ?: [] as $file) {
                $code = strtolower(basename($file, '.php'));
                if (preg_match('/^[a-z]{2}([_-][a-z]{2})?$/', $code)) {
                    // normalize en_US file names → en
                    if (strpos($code, '_') !== false) {
                        $code = explode('_', $code, 2)[0];
                    }
                    if (strpos($code, '-') !== false) {
                        $code = explode('-', $code, 2)[0];
                    }
                    $found[$code] = true;
                }
            }
        }

        $ordered = [];
        if (class_exists('Config', false)) {
            $cfg = trim((string)Config::get('app', 'locales', ''));
            if ($cfg !== '') {
                foreach (preg_split('/[\s,]+/', $cfg) ?: [] as $part) {
                    $part = strtolower(trim($part));
                    if ($part === '') {
                        continue;
                    }
                    if (strpos($part, '-') !== false) {
                        $part = explode('-', $part, 2)[0];
                    }
                    if (strpos($part, '_') !== false) {
                        $part = explode('_', $part, 2)[0];
                    }
                    if (isset($found[$part]) || is_file(base_path('app/lang/' . $part . '.php'))) {
                        $ordered[$part] = true;
                    }
                }
            }
        }
        if ($ordered === []) {
            foreach (array_keys($found) as $code) {
                $ordered[$code] = true;
            }
        }

        // Guarantee ru + en when their files exist; always keep ru for fallback semantics
        if (is_file(base_path('app/lang/ru.php'))) {
            $ordered = ['ru' => true] + $ordered;
        }
        if (is_file(base_path('app/lang/en.php')) && !isset($ordered['en'])) {
            $ordered['en'] = true;
        }
        if ($ordered === []) {
            $ordered = ['ru' => true, 'en' => true];
        }

        self::$supported = array_keys($ordered);
        return self::$supported;
    }

    public static function normalize(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }
        $locale = strtolower(trim($locale));
        if ($locale === '') {
            return null;
        }
        // Accept en-US → en
        if (strpos($locale, '-') !== false) {
            $locale = explode('-', $locale, 2)[0];
        }
        if (strpos($locale, '_') !== false) {
            $locale = explode('_', $locale, 2)[0];
        }
        return in_array($locale, self::supported(), true) ? $locale : null;
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    /**
     * Compact label for the language picker (Ру / En / …).
     * Unknown codes fall back to title-case ISO (De, Fr).
     */
    public static function localeLabel(string $code): string
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            return '';
        }
        // Keep short; expand only when a new locale needs a non-Latin short form.
        static $short = [
            'ru' => 'Ру',
            'en' => 'En',
            'uk' => 'Ук',
            'kk' => 'Қа',
            'uz' => 'Uz',
            'zh' => '中文',
            'ja' => '日本語',
            'ko' => '한국어',
            'ar' => 'ع',
            'he' => 'עב',
            'ka' => 'ქა',
            'hy' => 'Հա',
        ];
        if (isset($short[$code])) {
            return $short[$code];
        }
        return strlen($code) <= 3 ? ucfirst($code) : strtoupper($code);
    }

    public static function setLocale(string $locale): void
    {
        $n = self::normalize($locale);
        if ($n === null) {
            return;
        }
        if ($n !== self::$locale) {
            self::$locale = $n;
            self::$catalog = null;
            self::$loaded = false;
        }
    }

    /**
     * Resolve locale from session → cookie → config. Call after Auth::startSession().
     */
    public static function bootFromRequest(): void
    {
        self::refreshSupported();
        $fromSession = self::normalize(isset($_SESSION['locale']) ? (string)$_SESSION['locale'] : null);
        if ($fromSession !== null) {
            self::setLocale($fromSession);
            return;
        }
        $fromCookie = self::normalize(isset($_COOKIE[self::COOKIE]) ? (string)$_COOKIE[self::COOKIE] : null);
        if ($fromCookie !== null) {
            self::setLocale($fromCookie);
            return;
        }
        $fromConfig = self::normalize((string)Config::get('app', 'locale', 'ru'));
        self::setLocale($fromConfig ?? 'ru');
    }

    /**
     * Flat key→string map for one locale (app + all modules), without mutating current locale.
     *
     * @return array<string, string>
     */
    public static function collectCatalogKeys(string $locale): array
    {
        return self::loadLocaleFiles($locale);
    }

    /**
     * Compare locale catalogs / used t() keys / module.json labels.
     *
     * @return array{
     *   ok: bool,
     *   locales: list<string>,
     *   totals: array<string,int>,
     *   only_in: array<string, list<string>>,
     *   missing_used: array<string, array<string,string>>,
     *   module_json_missing: list<array{module:string,locale:string,key:string}>
     * }
     */
    public static function validateCatalogs(?string $localeFilter = null): array
    {
        $locales = self::supported();
        if ($localeFilter !== null && $localeFilter !== '') {
            $n = self::normalize($localeFilter);
            if ($n === null) {
                return [
                    'ok' => false,
                    'locales' => [],
                    'totals' => [],
                    'only_in' => [],
                    'missing_used' => [],
                    'module_json_missing' => [],
                    'error' => 'unsupported locale: ' . $localeFilter,
                ];
            }
            $locales = [$n];
            // Always need a base for parity when single locale ≠ ru
            if ($n !== 'ru' && !in_array('ru', $locales, true)) {
                array_unshift($locales, 'ru');
            }
        }

        $catalogs = [];
        $totals = [];
        foreach ($locales as $loc) {
            $catalogs[$loc] = self::collectCatalogKeys($loc);
            $totals[$loc] = count($catalogs[$loc]);
        }

        $base = $catalogs['ru'] ?? reset($catalogs);
        $baseLoc = isset($catalogs['ru']) ? 'ru' : (string)array_key_first($catalogs);
        [$owners, $fallback] = self::localeCoverage($baseLoc, $locales);
        $onlyIn = [];
        foreach ($catalogs as $loc => $keys) {
            if ($loc === $baseLoc) {
                continue;
            }
            $skip = $fallback[$loc] ?? [];
            $onlyBase = [];
            foreach (array_keys($base) as $k) {
                // Modules without lang/{loc}.php fall back to the base catalog at runtime (ensureLoaded).
                if (!isset($keys[$k]) && !isset($skip[$owners[$k] ?? ''])) {
                    $onlyBase[] = $k;
                }
            }
            $onlyLoc = array_values(array_diff(array_keys($keys), array_keys($base)));
            if ($onlyBase !== []) {
                $onlyIn[$baseLoc . '_not_' . $loc] = $onlyBase;
            }
            if ($onlyLoc !== []) {
                $onlyIn[$loc . '_not_' . $baseLoc] = $onlyLoc;
            }
        }

        $used = self::scanUsedTranslationKeys();
        $missingUsed = [];
        foreach ($catalogs as $loc => $keys) {
            $skip = $fallback[$loc] ?? [];
            $miss = [];
            foreach ($used as $k => $file) {
                if (isset($keys[$k])) {
                    continue;
                }
                $owner = $owners[$k] ?? self::moduleIdFromPath($file);
                if ($owner !== '' && isset($skip[$owner])) {
                    continue;
                }
                $miss[$k] = $file;
            }
            if ($miss !== []) {
                $missingUsed[$loc] = $miss;
            }
        }

        $modMissing = [];
        foreach (ModuleManager::all() as $id => $meta) {
            $check = [];
            if (!empty($meta['name']) && is_string($meta['name'])) {
                $check[] = $meta['name'];
            }
            foreach ($meta['permissions'] ?? [] as $p) {
                if (is_array($p) && !empty($p['label']) && is_string($p['label'])) {
                    $check[] = $p['label'];
                }
            }
            foreach ($meta['menu'] ?? [] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                if (!empty($m['title']) && is_string($m['title'])) {
                    $check[] = $m['title'];
                }
                if (!empty($m['group']) && is_string($m['group'])) {
                    $check[] = $m['group'];
                }
            }
            foreach ($check as $k) {
                foreach ($catalogs as $loc => $keys) {
                    if (isset($fallback[$loc][(string)$id])) {
                        continue;
                    }
                    if (!isset($keys[$k])) {
                        $modMissing[] = ['module' => (string)$id, 'locale' => $loc, 'key' => $k];
                    }
                }
            }
        }

        $fallbackOut = [];
        foreach ($fallback as $loc => $ids) {
            $fallbackOut[$loc] = array_keys($ids);
            sort($fallbackOut[$loc]);
        }

        $ok = $onlyIn === [] && $missingUsed === [] && $modMissing === [];
        return [
            'ok' => $ok,
            'locales' => array_keys($catalogs),
            'totals' => $totals,
            'fallback_modules' => $fallbackOut,
            'only_in' => $onlyIn,
            'missing_used' => $missingUsed,
            'module_json_missing' => $modMissing,
        ];
    }

    /**
     * Ownership of base-locale keys and per-locale module fallback.
     * A module with lang/{base}.php but no lang/{loc}.php is not translated for {loc}:
     * runtime falls back to the base catalog for its keys, so it is reported, not failed.
     *
     * @param list<string> $locales
     * @return array{0: array<string, string>, 1: array<string, array<string, true>>}
     *         [key => module id ('' = platform app/lang), loc => [module id => true]]
     */
    private static function localeCoverage(string $baseLoc, array $locales): array
    {
        $owners = [];
        $fallback = [];
        foreach (ModuleManager::all() as $id => $meta) {
            $id = (string)$id;
            $dir = isset($meta['_dir']) ? (string)$meta['_dir'] : base_path('modules/' . $id);
            $baseFile = $dir . '/lang/' . $baseLoc . '.php';
            if (!is_file($baseFile)) {
                continue;
            }
            $data = include $baseFile;
            if (is_array($data)) {
                foreach (array_keys($data) as $k) {
                    if (is_string($k)) {
                        $owners[$k] = $id;
                    }
                }
            }
            foreach ($locales as $loc) {
                if ($loc !== $baseLoc && !is_file($dir . '/lang/' . $loc . '.php')) {
                    $fallback[$loc][$id] = true;
                }
            }
        }
        return [$owners, $fallback];
    }

    private static function moduleIdFromPath(string $file): string
    {
        return preg_match('#/modules/([^/]+)/#', $file, $m) === 1 ? $m[1] : '';
    }

    /**
     * @return array<string, string> key => filepath
     */
    public static function scanUsedTranslationKeys(): array
    {
        $used = [];
        $root = realpath(base_path(''));
        if ($root === false) {
            return $used;
        }
        // Runtime data (update stages, backups, uploads) holds stale code copies — never scan it.
        $skipTop = ['var', 'cfg', 'tests'];
        $dirs = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $f) use ($root, $skipTop): bool {
                if (!$f->isDir()) {
                    return true;
                }
                $name = $f->getFilename();
                if ($name[0] === '.' || $name === 'vendor' || $name === 'node_modules') {
                    return false;
                }
                return !($f->getPath() === $root && in_array($name, $skipTop, true));
            }
        );
        $it = new RecursiveIteratorIterator($dirs);
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $p = $f->getPathname();
            if (strpos($p, '/lang/') !== false || strpos($p, '/vendor/') !== false) {
                continue;
            }
            if (!preg_match('/\.(php|js)$/', $p)) {
                continue;
            }
            $rel = str_replace($root, '', $p);
            if (preg_match('#/\.#', $rel)) {
                continue;
            }
            // Scaffold generator file embeds dynamic translation key templates (not catalog keys)
            if (substr($p, -strlen('ModuleScaffold.php')) === 'ModuleScaffold.php') {
                continue;
            }
            $c = file_get_contents($p);
            if ($c === false) {
                continue;
            }
            if (preg_match_all("/\\b(?:t|te|tj)\\(\\s*['\"]([^'\"]+)['\"]/", $c, $m)) {
                foreach ($m[1] as $k) {
                    // Skip dynamic prefixes: t('core.news.type.' . $id) — scanner sees trailing dot
                    if ($k === '' || substr($k, -1) === '.') {
                        continue;
                    }
                    // Skip non-dotted placeholders / variables mistaken as literals
                    if (strpos($k, '.') === false) {
                        continue;
                    }
                    $used[$k] = $p;
                }
            }
            if (preg_match_all("/\\b(?:tn|I18n::choice)\\(\\s*['\"]([^'\"]+)['\"]/", $c, $pm)) {
                foreach ($pm[1] as $k) {
                    if ($k === '' || substr($k, -1) === '.' || strpos($k, '.') === false) {
                        continue;
                    }
                    foreach (['one', 'few', 'many', 'other'] as $cat) {
                        $used[$k . '.' . $cat] = $p;
                    }
                }
            }
        }
        return $used;
    }

    public static function persistCookie(string $locale): void
    {
        $n = self::normalize($locale);
        if ($n === null) {
            return;
        }
        $_COOKIE[self::COOKIE] = $n;
        if (headers_sent()) {
            return;
        }
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie(self::COOKIE, $n, [
            'expires' => time() + 365 * 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    public static function applyUserChoice(string $locale, bool $saveToUser = true): void
    {
        $n = self::normalize($locale);
        if ($n === null) {
            return;
        }
        self::setLocale($n);
        $_SESSION['locale'] = $n;
        self::persistCookie($n);
        if ($saveToUser && Auth::check() && Database::columnExists('base_users', 'locale')) {
            $st = Database::pdo()->prepare('UPDATE base_users SET locale = ? WHERE id = ?');
            $st->execute([$n, Auth::userId()]);
        }
    }

    /**
     * Subset of keys for JS (core.js / module scripts). Pass explicit keys or prefix.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public static function jsDict(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = self::t($key);
        }
        return $out;
    }

    public static function t(string $key, array $replace = []): string
    {
        self::ensureLoaded();
        $text = self::$catalog[$key] ?? null;
        if ($text === null && self::$locale !== 'ru') {
            // Fallback catalog already merged as ru under missing keys; if still missing, use key.
            $text = $key;
        } elseif ($text === null) {
            $text = $key;
        }
        if ($replace === []) {
            return $text;
        }
        foreach ($replace as $name => $value) {
            $text = str_replace('{' . $name . '}', (string)$value, $text);
        }
        return $text;
    }

    /**
     * Words people say or type, kept in the module dictionaries as `a|b|c` under `<module>.words.<name>`.
     * Read from every locale: people write in their own language, not in the language of the screen.
     *
     * @return list<string>
     */
    public static function words(string $key, ?string $locale = null): array
    {
        static $files = [];
        $module = explode('.', $key, 2)[0];
        $out = [];
        foreach ($locale !== null ? [$locale] : self::supported() as $loc) {
            $file = base_path('modules/' . $module . '/lang/' . $loc . '.php');
            $files[$file] ??= is_file($file) ? (array)include $file : [];
            foreach (explode('|', (string)($files[$file][$key] ?? '')) as $w) {
                $w = trim($w);
                if ($w !== '') {
                    $out[$w] = $w;
                }
            }
        }

        return array_values($out);
    }

    /**
     * The same words as a regex group (use with /iu). `word` is a whole word, `stem*` takes any ending,
     * a space is any space, «е» also means «ё». No words: a group that never matches.
     */
    public static function wordsRe(string $key, ?string $locale = null): string
    {
        $out = [];
        foreach (self::words($key, $locale) as $w) {
            $stem = substr($w, -1) === '*';
            $re = strtr(preg_quote($stem ? substr($w, 0, -1) : $w, '/'), [' ' => '\s+', 'е' => '[её]', 'ё' => '[её]']);
            // Chinese is written without spaces: the end of a word cannot be checked there.
            $out[] = $re . ($stem ? '\p{L}*' : (preg_match('/\p{Han}$/u', $w) === 1 ? '' : '(?!\p{L})'));
        }

        return $out === [] ? '(?!)' : '(?:' . implode('|', $out) . ')';
    }

    /**
     * The text is the message of this key, whatever was put into its {placeholders}.
     * `$anyLocale`: saved texts keep the language they were written in, so look in every dictionary.
     */
    public static function isText(string $text, string $key, bool $anyLocale = false): bool
    {
        foreach ($anyLocale ? self::texts($key) : [self::t($key)] as $sample) {
            $re = preg_replace('/\\\\\{\w+\\\\\}/', '.*', preg_quote(trim($sample), '/'));
            if (preg_match('/^' . $re . '$/su', trim($text)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The message of a module key in every locale (module dictionaries only).
     *
     * @return list<string>
     */
    public static function texts(string $key): array
    {
        $module = explode('.', $key, 2)[0];
        $out = [];
        foreach (self::supported() as $loc) {
            $file = base_path('modules/' . $module . '/lang/' . $loc . '.php');
            $text = is_file($file) ? (string)(((array)include $file)[$key] ?? '') : '';
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Format unix timestamp for UI.
     * @param 'date'|'datetime'|'daymonth' $style
     */
    public static function formatDate(int $ts, string $style = 'date'): string
    {
        if ($ts <= 0) {
            return '';
        }
        $loc = self::$locale;
        // zh shares the ISO-style dates with en (Chinese UI conventionally uses Y-m-d).
        $iso = $loc === 'en' || $loc === 'zh';
        if ($style === 'datetime') {
            return $iso ? date('Y-m-d H:i', $ts) : date('d.m.Y H:i', $ts);
        }
        if ($style === 'daymonth') {
            // EN includes year so compact chips (Due + created) stay one format, not "Oct 26 2026-10-23".
            if ($loc === 'en') {
                return date('M j, Y', $ts);
            }
            return $loc === 'zh' ? date('Y-m-d', $ts) : date('d.m', $ts);
        }
        return $iso ? date('Y-m-d', $ts) : date('d.m.Y', $ts);
    }

    private static function ensureLoaded(): void
    {
        if (self::$loaded && self::$catalog !== null) {
            return;
        }
        $locale = self::$locale;
        $merged = [];
        // Fallback: always load ru first when locale ≠ ru
        if ($locale !== 'ru') {
            $merged = self::loadLocaleFiles('ru');
        }
        $primary = self::loadLocaleFiles($locale);
        foreach ($primary as $k => $v) {
            $merged[$k] = $v;
        }
        self::$catalog = $merged;
        self::$loaded = true;
    }

    /** @return array<string, string> */
    private static function loadLocaleFiles(string $locale): array
    {
        if (isset(self::$localeFileCache[$locale])) {
            return self::$localeFileCache[$locale];
        }
        $out = [];
        $files = [base_path('app/lang/' . $locale . '.php')];
        // Modules: prefer ModuleManager if booted, else scan directory
        if (class_exists('ModuleManager', false)) {
            // Load every discovered module catalog (incl. disabled) so module names/labels resolve on /modules.
            foreach (ModuleManager::all() as $id => $meta) {
                $dir = isset($meta['_dir']) ? (string)$meta['_dir'] : base_path('modules/' . $id);
                $files[] = $dir . '/lang/' . $locale . '.php';
            }
        } else {
            $dir = base_path('modules');
            if (is_dir($dir)) {
                foreach (scandir($dir) ?: [] as $id) {
                    if ($id === '.' || $id === '..') {
                        continue;
                    }
                    $files[] = $dir . '/' . $id . '/lang/' . $locale . '.php';
                }
            }
        }
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $data = include $file;
            if (!is_array($data)) {
                continue;
            }
            foreach ($data as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $out[$k] = $v;
                }
            }
        }
        return self::$localeFileCache[$locale] = $out;
    }

    /**
     * ISO 4217 code from [app] currency (default RUB). Unknown / empty → RUB.
     */
    public static function currencyCode(): string
    {
        $raw = 'RUB';
        if (class_exists('Config', false)) {
            $raw = strtoupper(trim((string)Config::get('app', 'currency', 'RUB')));
        }
        if ($raw === '' || !preg_match('/^[A-Z]{3}$/', $raw)) {
            return 'RUB';
        }
        return $raw;
    }

    /** Display symbol for app.currency (RUB→₽, USD→$; else the code itself). */
    public static function currencySymbol(?string $code = null): string
    {
        $code = $code !== null ? strtoupper(trim($code)) : self::currencyCode();
        static $map = [
            'RUB' => '₽',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'KZT' => '₸',
            'BYN' => 'Br',
            'UAH' => '₴',
        ];
        return $map[$code] ?? $code;
    }

    /** Allowlist for Settings UI (extend as needed). @return list<string> */
    public static function currencyChoices(): array
    {
        return ['RUB', 'USD', 'EUR', 'GBP', 'KZT', 'BYN', 'UAH'];
    }

    /**
     * CLDR plural category for the active (or given) locale: one|few|many|other.
     * Unknown locales use English: one when the count is exactly 1, otherwise other.
     */
    public static function pluralCategory($count, ?string $locale = null): string
    {
        $loc = $locale !== null ? (self::normalize($locale) ?? $locale) : self::$locale;
        $n = abs((float)$count);
        $i = (int)$n;
        $frac = abs($n - $i) > 0.0000001;
        if ($loc === 'ru' || $loc === 'uk') {
            if ($frac) {
                return 'other';
            }
            $mod10 = $i % 10;
            $mod100 = $i % 100;
            if ($mod10 === 1 && $mod100 !== 11) {
                return 'one';
            }
            if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
                return 'few';
            }
            return 'many';
        }
        if ($loc === 'zh' || $loc === 'ja' || $loc === 'ko') {
            return 'other';
        }
        if (!$frac && $i === 1) {
            return 'one';
        }
        return 'other';
    }

    /**
     * Pick a plural catalog string. Looks up `{key}.{category}`, then `{key}.other`, then `{key}`.
     * Always fills `{count}` unless the caller already passed it.
     *
     * @param array<string, scalar> $replace
     */
    public static function choice(string $key, $count, array $replace = []): string
    {
        self::ensureLoaded();
        $cat = self::pluralCategory($count);
        if (!array_key_exists('count', $replace)) {
            $n = (float)$count;
            $replace['count'] = abs($n - (int)$n) > 0.0000001
                ? self::number($n, 1)
                : (string)(int)$n;
        }
        foreach ([$key . '.' . $cat, $key . '.other', $key] as $candidate) {
            if (isset(self::$catalog[$candidate])) {
                return self::t($candidate, $replace);
            }
        }
        return self::t($key, $replace);
    }

    /**
     * Locale-aware number for UI. Russian: `1 234,5`. English/Chinese: `1,234.5`.
     * Machine formats (CSV, XML, JSON, form values) keep `number_format(..., '.', '')`.
     */
    public static function number($value, int $decimals = 0): string
    {
        $n = (float)$value;
        $neg = $n < 0;
        $n = abs($n);
        $loc = self::$locale;
        if ($loc === 'ru' || $loc === 'uk') {
            $dec = ',';
            $thou = ' ';
        } else {
            $dec = '.';
            $thou = ',';
        }
        $formatted = number_format($n, max(0, $decimals), $dec, $thou);
        return $neg ? '-' . $formatted : $formatted;
    }

    /** Locale-aware money for UI. Display only — no FX. */
    public static function money($amount, int $decimals = 2, bool $withSymbol = true): string
    {
        $formatted = self::number($amount, $decimals);
        if (!$withSymbol) {
            return $formatted;
        }
        return $formatted . ' ' . self::currencySymbol();
    }
}
