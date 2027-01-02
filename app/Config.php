<?php
declare(strict_types=1);

final class Config
{
    /** Platform sections always live in cfg/config.ini. */
    private const PLATFORM_SECTIONS = ['connect', 'app', 'salts', 'modules'];

    /** @var array<string,mixed> */
    private static $data = [];

    /** @var string Main cfg/config.ini path */
    private static $path = '';

    /** @var array<string,string> section name (lowercase) => absolute ini path that owns it */
    private static $sectionPaths = [];

    /** @var array<string,true> "section.key" (lowercase) of values stored sealed (enc:v1:) in the ini files */
    private static $sealed = [];

    /** @var array<string,string> "section.key" (lowercase) => ini file that defines the value (module files override the main one) */
    private static $origin = [];

    public static function load(string $iniPath): void
    {
        if (!is_file($iniPath)) {
            throw new RuntimeException('Missing config: ' . $iniPath . ' (copy cfg/config.example.ini)');
        }
        require_once __DIR__ . '/AppLog.php';
        require_once __DIR__ . '/Secrets.php';
        Secrets::useDir(dirname($iniPath));
        self::$sealed = [];
        self::$origin = [];
        $parsed = self::parseIniFile($iniPath);
        self::$data = $parsed;
        self::$path = $iniPath;
        self::$sectionPaths = [];
        foreach (array_keys($parsed) as $section) {
            self::$sectionPaths[strtolower((string)$section)] = $iniPath;
        }

        $dir = dirname($iniPath) . '/modules';
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.ini') ?: [] as $modPath) {
                $mod = self::parseIniFile($modPath);
                foreach ($mod as $section => $rows) {
                    if (!is_array($rows)) {
                        continue;
                    }
                    $sec = (string)$section;
                    if (!isset(self::$data[$sec]) || !is_array(self::$data[$sec])) {
                        self::$data[$sec] = [];
                    }
                    foreach ($rows as $k => $v) {
                        self::$data[$sec][$k] = $v;
                    }
                    // Module files override main for section ownership on write.
                    self::$sectionPaths[strtolower($sec)] = $modPath;
                }
            }
        }
    }

    public static function path(): string
    {
        return self::$path;
    }

    /** Directory for module ini files (cfg/modules). */
    public static function modulesDir(): string
    {
        return dirname(self::$path) . '/modules';
    }

    public static function get(string $section, string $key, $default = null)
    {
        return self::$data[$section][$key] ?? $default;
    }

    /** @return array<string,mixed> */
    public static function section(string $section): array
    {
        $s = self::$data[$section] ?? [];
        return is_array($s) ? $s : [];
    }

    /**
     * When app.modules_absent_off=1: missing [modules] key = disabled (fail-closed).
     * When unset/0: legacy missing key = enabled — keeps installs alive until core migrate
     * pins keys and sets the flag (no “half modules vanished” window after code deploy).
     */
    public static function modulesAbsentDefaultsOff(): bool
    {
        return self::truthyFlag(self::get('app', 'modules_absent_off', '0'));
    }

    public static function moduleEnabled(string $moduleId): bool
    {
        if ($moduleId === 'core') {
            return true;
        }
        $mods = self::section('modules');
        if (!array_key_exists($moduleId, $mods)) {
            // Demo stands stay fail-closed even before the upgrade flag.
            if (class_exists('DemoMode', false) && DemoMode::readonly()) {
                return false;
            }
            if (!self::modulesAbsentDefaultsOff()) {
                return true;
            }
            return false;
        }
        return self::truthyFlag($mods[$moduleId]);
    }

    /**
     * Safe module-key pinning after / during the absent-key policy flip.
     *
     * - Before app.modules_absent_off: legacy upgrade — absent on-disk modules → explicit =1,
     *   then set the fail-closed flag. Preserves installs that relied on sparse configs.
     * - After the flag is already on: never auto-enable. Absent on-disk modules get explicit =0
     *   (new packs from git/overlay stay off until activate / accept_risk).
     *
     * Already-listed keys are untouched. Throws if config cannot be written.
     *
     * @return array{pinned:array<string,int>,skipped:list<string>,flag_set:bool,mode:string}
     */
    public static function pinEffectiveModules(): array
    {
        $legacyUpgrade = !self::modulesAbsentDefaultsOff();
        $pinOn = $legacyUpgrade;
        $mods = self::section('modules');
        $pinned = [];
        $skipped = [];
        $root = base_path('modules');
        if (!is_dir($root)) {
            self::ensureModulesAbsentOffFlag();
            return [
                'pinned' => [],
                'skipped' => [],
                'flag_set' => true,
                'mode' => $legacyUpgrade ? 'legacy_upgrade' : 'fail_closed',
            ];
        }
        foreach (scandir($root) ?: [] as $id) {
            if ($id === '.' || $id === '..' || $id === 'core') {
                continue;
            }
            if (!is_file($root . '/' . $id . '/module.json')) {
                continue;
            }
            if (array_key_exists($id, $mods)) {
                $skipped[] = $id;
                continue;
            }
            self::setModuleEnabled($id, $pinOn);
            $pinned[$id] = $pinOn ? 1 : 0;
            $mods[$id] = $pinOn ? '1' : '0';
        }
        self::ensureModulesAbsentOffFlag();
        return [
            'pinned' => $pinned,
            'skipped' => $skipped,
            'flag_set' => true,
            'mode' => $legacyUpgrade ? 'legacy_upgrade' : 'fail_closed',
        ];
    }

    /** Persist app.modules_absent_off=1 (idempotent). */
    public static function ensureModulesAbsentOffFlag(): void
    {
        if (self::modulesAbsentDefaultsOff()) {
            return;
        }
        self::set('app', 'modules_absent_off', '1');
    }

    /**
     * Re-enable modules that are currently off but listed as =1 in cfg/config.example.ini.
     *
     * @return array{enabled:list<string>,skipped:list<string>,missing:list<string>}
     */
    public static function recoverEnabledFromExample(): array
    {
        $example = dirname(self::$path !== '' ? self::$path : base_path('cfg/config.ini')) . '/config.example.ini';
        if (!is_file($example)) {
            $example = base_path('cfg/config.example.ini');
        }
        if (!is_file($example)) {
            throw new RuntimeException('cfg/config.example.ini not found');
        }
        $parsed = parse_ini_file($example, true, INI_SCANNER_RAW);
        $want = is_array($parsed['modules'] ?? null) ? $parsed['modules'] : [];
        $enabled = [];
        $skipped = [];
        $missing = [];
        foreach ($want as $id => $val) {
            $id = trim((string)$id);
            if ($id === '' || $id === 'core') {
                continue;
            }
            if (!self::truthyFlag($val)) {
                $skipped[] = $id;
                continue;
            }
            if (!is_file(base_path('modules/' . $id . '/module.json'))) {
                $missing[] = $id;
                continue;
            }
            if (self::moduleEnabled($id)) {
                $skipped[] = $id;
                continue;
            }
            self::setModuleEnabled($id, true);
            $enabled[] = $id;
        }
        return ['enabled' => $enabled, 'skipped' => $skipped, 'missing' => $missing];
    }

    /**
     * Persist module on/off flag into cfg/config.ini [modules].
     * core cannot be toggled.
     */
    public static function setModuleEnabled(string $moduleId, bool $enabled): void
    {
        if ($moduleId === 'core') {
            throw new RuntimeException(t('app.module.err.core_locked'));
        }
        if (self::$path === '' || !is_file(self::$path)) {
            throw new RuntimeException(t('app.config.err.not_loaded'));
        }
        if (!isset(self::$data['modules']) || !is_array(self::$data['modules'])) {
            self::$data['modules'] = [];
        }
        $before = (string)(self::$data['modules'][$moduleId] ?? '');
        self::$data['modules'][$moduleId] = $enabled ? '1' : '0';
        self::persistModulesSection();
        if ($before !== ($enabled ? '1' : '0')) {
            EventBus::emit('core.module.toggled', ['module' => $moduleId, 'enabled' => $enabled ? 1 : 0]);
        }
    }

    /**
     * Set a config value in memory and rewrite that key on disk.
     * Platform sections → cfg/config.ini; others → cfg/modules/{section}.ini
     * (or the module file that already owns the section).
     */
    public static function set(string $section, string $key, $value): void
    {
        $section = trim($section);
        $key = trim($key);
        if ($section === '' || $key === '' || !preg_match('/^[A-Za-z0-9_.-]+$/', $section)
            || !preg_match('/^[A-Za-z0-9_.-]+$/', $key)
        ) {
            throw new InvalidArgumentException('Invalid config section/key');
        }
        if (self::$path === '' || !is_file(self::$path)) {
            throw new RuntimeException(t('app.config.err.not_loaded'));
        }
        if (!isset(self::$data[$section]) || !is_array(self::$data[$section])) {
            self::$data[$section] = [];
        }
        $str = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
        $before = isset(self::$data[$section][$key]) ? (string)self::$data[$section][$key] : null;
        self::$data[$section][$key] = $str;
        $file = self::resolvePersistPath($section);
        $sealKey = strtolower($section) . '.' . strtolower($key);
        $stored = $str;
        if ($str === '') {
            unset(self::$sealed[$sealKey]);
        } elseif (isset(self::$sealed[$sealKey]) || (Secrets::enabled() && Secrets::looksSecretIniKey($section, $key))) {
            // Already sealed keys stay sealed; with app.secrets_encrypt=1 new credentials are sealed on write.
            $stored = Secrets::seal($str, self::secretContext($section, $key));
            self::$sealed[$sealKey] = true;
        }
        // A sealed value must replace the value where it physically lives: a plaintext copy left in the main
        // ini behind a module-file overlay would defeat the sealing.
        $target = $file;
        if ($stored !== $str && isset(self::$origin[$sealKey]) && is_file(self::$origin[$sealKey])) {
            $target = self::$origin[$sealKey];
        }
        self::persistSectionKey($target, $section, $key, $stored);
        self::$origin[$sealKey] = $target;
        if ($target === $file) {
            self::$sectionPaths[strtolower($section)] = $file;
        }
        if ($before !== $str) {
            // Listeners get the raw values: they must filter by section/key and never store secrets.
            EventBus::emit('core.config.changed', ['section' => $section, 'key' => $key, 'from' => $before, 'to' => $str]);
        }
    }

    private static function isPlatformSection(string $section): bool
    {
        return in_array(strtolower($section), self::PLATFORM_SECTIONS, true);
    }

    private static function resolvePersistPath(string $section): string
    {
        if (self::isPlatformSection($section)) {
            return self::$path;
        }
        $lower = strtolower($section);
        if (isset(self::$sectionPaths[$lower])) {
            $existing = self::$sectionPaths[$lower];
            // Prefer module file; if still only in main, migrate writes to cfg/modules/{section}.ini
            if ($existing !== self::$path) {
                return $existing;
            }
        }
        $dir = self::modulesDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(t('app.config.err.write'));
        }
        return $dir . '/' . $section . '.ini';
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private static function parseIniFile(string $iniPath): array
    {
        $parsed = parse_ini_file($iniPath, true, INI_SCANNER_RAW);
        if ($parsed === false) {
            throw new RuntimeException('Invalid config: ' . $iniPath);
        }
        foreach ($parsed as $section => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $k => $v) {
                if (is_string($v)) {
                    $v = trim($v);
                    if (strlen($v) >= 2 && (($v[0] === '"' && substr($v, -1) === '"') || ($v[0] === "'" && substr($v, -1) === "'"))) {
                        $v = substr($v, 1, -1);
                    }
                    $v = self::decodeValue($v);
                    self::$origin[strtolower((string)$section) . '.' . strtolower((string)$k)] = $iniPath;
                    if (Secrets::isSealed($v)) {
                        $ctx = self::secretContext((string)$section, (string)$k);
                        self::$sealed[substr($ctx, 4)] = true;
                        $v = Secrets::open($v, $ctx);
                    }
                    $parsed[$section][$k] = $v;
                }
            }
        }
        return $parsed;
    }

    private const B64_PREFIX = 'b64:';

    /**
     * INI cannot hold `;`, `"`, newlines or edge quotes/spaces in a raw value; such values
     * (SEO titles, phones, free text) are stored as b64:<base64> and decoded on load.
     */
    private static function encodeValue(string $value): string
    {
        $unsafe = $value !== trim($value)
            || preg_match('/[;"\r\n\\\\]/', $value)
            || ($value !== '' && ($value[0] === "'" || $value[0] === '#'))
            || strncmp($value, self::B64_PREFIX, strlen(self::B64_PREFIX)) === 0;
        return $unsafe ? self::B64_PREFIX . base64_encode($value) : $value;
    }

    private static function decodeValue(string $value): string
    {
        if (strncmp($value, self::B64_PREFIX, strlen(self::B64_PREFIX)) !== 0) {
            return $value;
        }
        $bin = base64_decode(substr($value, strlen(self::B64_PREFIX)), true);
        return is_string($bin) ? $bin : $value;
    }

    /**
     * Mode for newly created config files (app.secret_file_mode, octal e.g. 0600).
     * Unset = legacy (process umask). Modes that grant any "other" bit are ignored.
     * Existing files keep their mode; use Health platform.secret_files to find loose ones.
     */
    public static function secretFileMode(): ?int
    {
        $raw = trim((string)self::get('app', 'secret_file_mode', ''));
        if ($raw === '' || !preg_match('/^0?[0-7]{3}$/', $raw)) {
            return null;
        }
        $mode = octdec($raw);
        if (($mode & 0007) !== 0) {
            return null;
        }
        return $mode;
    }

    /** Associated data that binds a sealed ini value to its section and key. */
    private static function secretContext(string $section, string $key): string
    {
        return 'ini:' . strtolower($section) . '.' . strtolower($key);
    }

    /** True when the value is stored sealed (enc:v1:) in the ini file. */
    public static function isSealed(string $section, string $key): bool
    {
        return isset(self::$sealed[strtolower($section) . '.' . strtolower($key)]);
    }

    /**
     * Re-write one key sealed (or back to plaintext) without changing its value.
     * Used by `secrets seal|unseal`; a value that cannot be read (empty) is left alone.
     */
    public static function sealKey(string $section, string $key, bool $seal): bool
    {
        $value = (string)(self::$data[$section][$key] ?? '');
        if ($value === '') {
            return false;
        }
        $sealKey = strtolower($section) . '.' . strtolower($key);
        if ($seal === isset(self::$sealed[$sealKey])) {
            return false;
        }
        $stored = $seal ? Secrets::seal($value, self::secretContext($section, $key)) : $value;
        $target = self::$origin[$sealKey] ?? '';
        if ($target === '' || !is_file($target)) {
            $target = self::resolvePersistPath($section);
        }
        self::persistSectionKey($target, $section, $key, $stored);
        self::$origin[$sealKey] = $target;
        if ($seal) {
            self::$sealed[$sealKey] = true;
        } else {
            unset(self::$sealed[$sealKey]);
        }
        return true;
    }

    /** @return list<array{section:string,key:string,sealed:bool}> non-empty credential-looking keys */
    public static function secretKeys(): array
    {
        $out = [];
        foreach (self::$data as $section => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $k => $v) {
                if (!is_string($v) || $v === '' || $v === 'CHANGE_ME' || !Secrets::looksSecretIniKey((string)$section, (string)$k)) {
                    continue;
                }
                $out[] = ['section' => (string)$section, 'key' => (string)$k, 'sealed' => self::isSealed((string)$section, (string)$k)];
            }
        }
        return $out;
    }

    /** Write via temp file + rename so a crash never leaves a half-written ini. */
    private static function writeAtomic(string $filePath, string $content): void
    {
        $tmp = $filePath . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException(t('app.config.err.write'));
        }
        if (is_file($filePath)) {
            $perms = @fileperms($filePath);
            if (is_int($perms)) {
                @chmod($tmp, $perms & 0777);
            }
        } else {
            // New ini files hold secrets (tokens, passwords): opt-in tighter mode via app.secret_file_mode.
            $mode = self::secretFileMode();
            if ($mode !== null) {
                @chmod($tmp, $mode);
            }
        }
        if (!@rename($tmp, $filePath)) {
            @unlink($tmp);
            throw new RuntimeException(t('app.config.err.write'));
        }
    }

    private static function truthyFlag($value): bool
    {
        $v = strtolower(trim((string)$value));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /** Upsert one key inside [section]; create section at EOF if missing. */
    private static function persistSectionKey(string $filePath, string $section, string $key, string $value): void
    {
        $raw = is_file($filePath) ? file_get_contents($filePath) : '';
        if ($raw === false) {
            throw new RuntimeException(t('app.config.err.read'));
        }
        $lines = $raw === '' ? [] : (preg_split("/\r\n|\n|\r/", $raw) ?: []);
        $out = [];
        $inSection = false;
        $sectionFound = false;
        $keyWritten = false;
        $assignment = $key . '=' . self::encodeValue($value);
        $secLower = strtolower($section);

        $appendToSection = static function (array &$out, string $assignment): void {
            $trailing = 0;
            while ($out && end($out) === '') {
                array_pop($out);
                $trailing++;
            }
            $out[] = $assignment;
            for ($i = 0; $i < $trailing; $i++) {
                $out[] = '';
            }
        };

        foreach ($lines as $line) {
            if (preg_match('/^\s*\[([^\]]+)\]\s*$/', $line, $m)) {
                if ($inSection && !$keyWritten) {
                    $appendToSection($out, $assignment);
                    $keyWritten = true;
                }
                $inSection = strtolower(trim($m[1])) === $secLower;
                if ($inSection) {
                    $sectionFound = true;
                }
                $out[] = $line;
                continue;
            }
            if ($inSection && preg_match('/^\s*([A-Za-z0-9_.-]+)\s*=/', $line, $km)
                && strcasecmp($km[1], $key) === 0
            ) {
                $out[] = $assignment;
                $keyWritten = true;
                continue;
            }
            $out[] = $line;
        }
        if ($inSection && !$keyWritten) {
            $appendToSection($out, $assignment);
            $keyWritten = true;
        }
        if (!$sectionFound) {
            while ($out && end($out) === '') {
                array_pop($out);
            }
            if ($out) {
                $out[] = '';
            }
            $out[] = '[' . $section . ']';
            $out[] = $assignment;
        }
        while ($out && end($out) === '') {
            array_pop($out);
        }
        self::writeAtomic($filePath, implode("\n", $out) . "\n");
    }

    private static function persistModulesSection(): void
    {
        $raw = file_get_contents(self::$path);
        if ($raw === false) {
            throw new RuntimeException(t('app.config.err.read'));
        }
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $out = [];
        $inModules = false;
        $written = false;
        foreach ($lines as $line) {
            if (preg_match('/^\s*\[([^\]]+)\]\s*$/', $line, $m)) {
                if ($inModules) {
                    $inModules = false;
                }
                if (strtolower(trim($m[1])) === 'modules') {
                    foreach (self::modulesBlockLines() as $bl) {
                        $out[] = $bl;
                    }
                    $inModules = true;
                    $written = true;
                    continue;
                }
                $out[] = $line;
                continue;
            }
            if ($inModules) {
                continue;
            }
            $out[] = $line;
        }
        if (!$written) {
            if ($out && end($out) !== '') {
                $out[] = '';
            }
            foreach (self::modulesBlockLines() as $bl) {
                $out[] = $bl;
            }
        }
        while ($out && end($out) === '') {
            array_pop($out);
        }
        self::writeAtomic(self::$path, implode("\n", $out) . "\n");
    }

    /** @return list<string> */
    private static function modulesBlockLines(): array
    {
        $lines = [
            '[modules]',
            '; id=0 or absent = disabled; id=1 = enabled (pin every module you want on)',
        ];
        $mods = self::section('modules');
        ksort($mods);
        foreach ($mods as $id => $val) {
            $lines[] = $id . '=' . (self::truthyFlag($val) ? '1' : '0');
        }
        return $lines;
    }
}
