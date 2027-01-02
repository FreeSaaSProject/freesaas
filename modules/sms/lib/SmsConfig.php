<?php
declare(strict_types=1);

final class SmsConfig
{
    public const SECTION = 'sms';

    public static function get(string $key, string $default = ''): string
    {
        return trim((string)Config::get(self::SECTION, $key, $default));
    }

    public static function provider(): string
    {
        $p = strtolower(self::get('provider', ''));
        $all = SmsProviders::all();
        if ($p !== '' && isset($all[$p])) {
            return $p;
        }
        $ids = array_keys($all);
        return $ids[0] ?? '';
    }

    /** @param array<string,mixed> $in */
    public static function saveFromPost(array $in): void
    {
        $provider = strtolower(trim((string)($in['provider'] ?? '')));
        Config::set(self::SECTION, 'provider', $provider);
        Config::set(self::SECTION, 'sender', trim((string)($in['sender'] ?? '')));
        self::saveCredentials($in);
    }

    /** @return array<string,mixed> */
    public static function formValues(): array
    {
        return [
            'provider' => self::provider(),
            'sender' => self::get('sender'),
            'aggregators' => self::aggregatorForms(),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function aggregatorForms(): array
    {
        $out = [];
        foreach (SmsProviders::all() as $id => $meta) {
            $module = (string)($meta['module'] ?? '');
            $fields = [];
            foreach (is_array($meta['fields'] ?? null) ? $meta['fields'] : [] as $field) {
                $key = (string)$field['key'];
                $secret = !empty($field['secret']);
                $raw = self::pluginValue($id, $module, $key);
                $fields[] = [
                    'key' => $key,
                    'type' => (string)$field['type'],
                    'secret' => $secret,
                    'label_key' => (string)$field['label_key'],
                    'max' => (int)$field['max'],
                    'value' => $secret ? '' : $raw,
                    'set' => $raw !== '',
                ];
            }
            $out[] = [
                'id' => (string)$id,
                'module' => (string)($meta['module'] ?? ''),
                'label_key' => (string)($meta['label_key'] ?? $id),
                'hint_key' => (string)($meta['hint_key'] ?? ''),
                'fields' => $fields,
            ];
        }
        return $out;
    }

    /** @param array<string,mixed> $in */
    private static function saveCredentials(array $in): void
    {
        $cred = is_array($in['cred'] ?? null) ? $in['cred'] : [];
        $clear = is_array($in['clear'] ?? null) ? $in['clear'] : [];
        $jsonProviders = is_array($in['providers'] ?? null) ? $in['providers'] : [];
        foreach (SmsProviders::all() as $id => $meta) {
            $module = (string)($meta['module'] ?? '');
            if ($module === '') {
                continue;
            }
            $posted = is_array($cred[$id] ?? null) ? $cred[$id] : [];
            if ($posted === [] && is_array($jsonProviders[$id] ?? null)) {
                $posted = $jsonProviders[$id];
            }
            $cleared = is_array($clear[$id] ?? null) ? $clear[$id] : [];
            foreach (is_array($meta['fields'] ?? null) ? $meta['fields'] : [] as $field) {
                $key = (string)$field['key'];
                $secret = !empty($field['secret']);
                if (!empty($cleared[$key]) || !empty($posted['clear_' . $key])) {
                    Config::set($module, $key, '');
                    continue;
                }
                $flat = $id . '_' . $key;
                $has = array_key_exists($key, $posted) || array_key_exists($flat, $in);
                if (!$has) {
                    continue;
                }
                $value = array_key_exists($key, $posted)
                    ? trim((string)$posted[$key])
                    : trim((string)$in[$flat]);
                if ($secret && $value === '') {
                    continue;
                }
                Config::set($module, $key, $value);
            }
        }
    }

    private static function pluginValue(string $id, string $module, string $key): string
    {
        if ($module !== '') {
            $v = trim((string)Config::get($module, $key, ''));
            if ($v !== '') {
                return $v;
            }
            if ($key === 'api_key') {
                $v = trim((string)Config::get($module, 'key', ''));
                if ($v !== '') {
                    return $v;
                }
            }
        }
        $v = trim((string)Config::get(self::SECTION, $id . '_' . $key, ''));
        if ($v === '' && $key === 'api_key') {
            $v = trim((string)Config::get(self::SECTION, $id . '_key', ''));
        }
        return $v;
    }
}
