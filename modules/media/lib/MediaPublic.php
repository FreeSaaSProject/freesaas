<?php
declare(strict_types=1);

/** Public URL helpers for visibility=public attachments. */
final class MediaPublic
{
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isPublicRow(array $row): bool
    {
        return (int)($row['visibility'] ?? 0) === 1
            && trim((string)($row['public_token'] ?? '')) !== '';
    }

    public static function url(int $id, string $token, bool $thumb = false): string
    {
        $id = max(0, $id);
        $token = strtolower(trim($token));
        if ($id < 1 || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            return '';
        }
        $path = '/media/o/' . $id . '/' . $token;
        return $thumb ? ($path . '?thumb=1') : $path;
    }

    /**
     * @return array{public_url:?string,thumb_url:?string}
     */
    public static function urlsForRow(array $row): array
    {
        if (!self::isPublicRow($row)) {
            return ['public_url' => null, 'thumb_url' => null];
        }
        $id = (int)($row['id'] ?? 0);
        $token = (string)($row['public_token'] ?? '');
        return [
            'public_url' => self::url($id, $token, false),
            'thumb_url' => self::url($id, $token, true),
        ];
    }

    /**
     * Enrich list/item rows with public_url / thumb_url when applicable.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function enrich(array $row): array
    {
        $urls = self::urlsForRow($row);
        $row['public_url'] = $urls['public_url'];
        $row['thumb_url'] = $urls['thumb_url'];
        $row['meta'] = self::decodeMeta((string)($row['meta_json'] ?? ''));

        return $row;
    }

    /**
     * Localized alt / caption from META_JSON:
     * {"alt":{"ru":"…","en":"…"},"caption":{"ru":"…","en":"…"}}
     * or flat {"alt":"…","caption":"…"}.
     *
     * @param array<string,mixed> $row
     */
    public static function localizedText(array $row, string $field, string $locale = ''): string
    {
        $meta = is_array($row['meta'] ?? null) ? $row['meta'] : self::decodeMeta((string)($row['meta_json'] ?? ''));
        $raw = $meta[$field] ?? null;
        $locale = strtolower(trim($locale));
        if (is_array($raw)) {
            if ($locale !== '' && isset($raw[$locale]) && trim((string)$raw[$locale]) !== '') {
                return trim((string)$raw[$locale]);
            }
            if ($locale !== '' && strpos($locale, '-') !== false) {
                $short = substr($locale, 0, (int)strpos($locale, '-'));
                if (isset($raw[$short]) && trim((string)$raw[$short]) !== '') {
                    return trim((string)$raw[$short]);
                }
            }
            foreach ($raw as $v) {
                if (trim((string)$v) !== '') {
                    return trim((string)$v);
                }
            }

            return '';
        }

        return trim((string)($raw ?? ''));
    }

    /**
     * Article/cover image: prefer full public URL; srcset = thumb + full when both exist.
     *
     * @param array<string,mixed> $row enriched attachment
     * @return array{src:string,srcset:string,sizes:string,width:int,height:int,alt:string,caption:string,full_url:string}
     */
    public static function imageAttrs(array $row, string $locale = '', string $sizes = '(max-width: 800px) 100vw, 800px'): array
    {
        $row = self::enrich($row);
        $full = (string)($row['public_url'] ?? '');
        $thumb = (string)($row['thumb_url'] ?? '');
        $w = max(0, (int)($row['width'] ?? 0));
        $h = max(0, (int)($row['height'] ?? 0));
        $src = $full !== '' ? $full : $thumb;
        $srcset = '';
        if ($thumb !== '' && $full !== '' && $thumb !== $full) {
            $tw = 400;
            $parts = [$thumb . ' ' . $tw . 'w'];
            if ($w > 0) {
                $parts[] = $full . ' ' . $w . 'w';
            } else {
                $parts[] = $full . ' 1600w';
            }
            $srcset = implode(', ', $parts);
        }

        return [
            'src' => $src,
            'srcset' => $srcset,
            'sizes' => $sizes,
            'width' => $w,
            'height' => $h,
            'alt' => self::localizedText($row, 'alt', $locale),
            'caption' => self::localizedText($row, 'caption', $locale),
            'full_url' => $full !== '' ? $full : $src,
        ];
    }

    /** @return array<string,mixed> */
    public static function decodeMeta(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Merge alt/caption (string or locale map) into META_JSON payload.
     *
     * @param array<string,mixed> $existing
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public static function mergeMeta(array $existing, array $patch): array
    {
        foreach (['alt', 'caption'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $val = $patch[$field];
            if (is_array($val)) {
                $cur = is_array($existing[$field] ?? null) ? $existing[$field] : [];
                foreach ($val as $loc => $text) {
                    $loc = strtolower(trim((string)$loc));
                    $text = trim((string)$text);
                    if ($loc === '') {
                        continue;
                    }
                    if ($text === '') {
                        unset($cur[$loc]);
                    } else {
                        $cur[$loc] = mb_substr($text, 0, 500);
                    }
                }
                if ($cur === []) {
                    unset($existing[$field]);
                } else {
                    $existing[$field] = $cur;
                }
            } else {
                $text = trim((string)$val);
                if ($text === '') {
                    unset($existing[$field]);
                } else {
                    $existing[$field] = mb_substr($text, 0, 500);
                }
            }
        }

        return $existing;
    }
}
