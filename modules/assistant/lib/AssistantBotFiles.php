<?php
declare(strict_types=1);

/**
 * Photos and PDF sent to the staff bot. A caption is the question; files without words wait for it in a folder of this
 * chat for an hour. Max puts an album into one message. Telegram sends every photo of an album as an update of its own and
 * waits for the answer to each, so the album is gathered here and asked about once, by a call of the bot to itself.
 */
final class AssistantBotFiles
{
    private const DIR = 'var/assistant/bot';
    private const TTL = 3600;
    /** Seconds without a new photo after which an album is complete. */
    private const ALBUM_WAIT = 2;
    /** Mark of the call to itself inside the message. */
    private const GATHERED = 'fs_album_gathered';

    /**
     * Pictures and PDF of a message.
     *
     * @param array<string,mixed> $ctx
     * @return list<array{ref:string,name:string}> ref = file_id of Telegram or a link of Max
     */
    public static function found(array $ctx): array
    {
        $raw = is_array($ctx['raw'] ?? null) ? $ctx['raw'] : [];
        $out = [];
        if (($ctx['platform'] ?? '') === 'telegram') {
            if (is_array($raw['photo'] ?? null) && $raw['photo'] !== []) {
                $out[] = ['ref' => (string)(end($raw['photo'])['file_id'] ?? ''), 'name' => 'photo.jpg'];
            }
            $doc = is_array($raw['document'] ?? null) ? $raw['document'] : [];
            if (preg_match('~^(image/|application/pdf$)~', (string)($doc['mime_type'] ?? '')) === 1) {
                $out[] = ['ref' => (string)($doc['file_id'] ?? ''), 'name' => (string)($doc['file_name'] ?? '')];
            }
        } else {
            $own = $raw['body']['attachments'] ?? null;
            foreach (is_array($own) && $own !== [] ? $own : (array)($raw['link']['message']['attachments'] ?? []) as $a) {
                $type = is_array($a) ? strtolower((string)($a['type'] ?? '')) : '';
                $name = (string)($a['filename'] ?? $a['payload']['filename'] ?? '');
                if ($type === 'image' || ($type === 'file' && preg_match('/\.(jpe?g|png|webp|gif|heic|pdf)$/i', $name) === 1)) {
                    $out[] = ['ref' => (string)($a['payload']['url'] ?? ''), 'name' => $name !== '' ? $name : 'photo.jpg'];
                }
            }
        }

        return array_values(array_filter($out, static fn(array $f): bool => $f['ref'] !== ''));
    }

    /** @param array<string,mixed> $ctx */
    public static function caption(array $ctx): string
    {
        $raw = is_array($ctx['raw'] ?? null) ? $ctx['raw'] : [];

        return trim((string)($ctx['text'] ?? '')) ?: trim((string)($raw['caption'] ?? ''));
    }

    /**
     * Downloads the files of this message next to those already waiting.
     *
     * @param array<string,mixed> $ctx
     * @param list<array{ref:string,name:string}> $files
     * @return string text of an error, '' = all are here
     */
    public static function keep(array $ctx, array $files): string
    {
        $dir = self::dir($ctx);
        self::sweep();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return t('memory.files.err.temp');
        }
        $order = sprintf('%020s', (string)($ctx['raw']['message_id'] ?? (int)(microtime(true) * 1000)));
        foreach ($files as $i => $f) {
            $dl = ($ctx['platform'] ?? '') === 'telegram'
                ? BotClient::downloadTelegramFile((string)($ctx['token'] ?? ''), $f['ref'], 'bin')
                : BotClient::downloadUrlToTemp($f['ref'], 'bin', 40 * 1048576, 90);
            if (!$dl['ok']) {
                return t(preg_match('/too (big|large)|size|exceed|limit/i', $dl['error']) === 1 ? 'assistant.bot.file_big' : 'assistant.bot.file_failed');
            }
            $to = $dir . '/' . $order . sprintf('-%02d', $i);
            file_put_contents($to . '.name', $f['name'] !== '' ? $f['name'] : 'file');
            if (!@rename($dl['path'], $to . '.bin')) {
                @unlink($dl['path']);

                return t('assistant.bot.file_failed');
            }
        }

        return '';
    }

    /** Files are waiting for a question. @param array<string,mixed> $ctx */
    public static function waiting(array $ctx): bool
    {
        self::sweep();

        return (glob(self::dir($ctx) . '/*.bin') ?: []) !== [];
    }

    /**
     * Hands the waiting files over to one question, in the order they were sent, and removes them after it.
     * Photos that come meanwhile belong to the next question.
     *
     * @param array<string,mixed> $ctx
     * @param callable(list<array{path:string,name:string}>):mixed $fn
     * @return mixed
     */
    public static function take(array $ctx, callable $fn)
    {
        $dir = self::dir($ctx) . '-' . bin2hex(random_bytes(4));
        $files = [];
        if (@rename(self::dir($ctx), $dir)) {
            foreach (glob($dir . '/*.bin') ?: [] as $path) {
                $files[] = ['path' => $path, 'name' => (string)@file_get_contents(substr($path, 0, -4) . '.name')];
            }
        }
        try {
            return $fn($files);
        } finally {
            self::remove($dir);
        }
    }

    /** @param array<string,mixed> $ctx */
    public static function drop(array $ctx): void
    {
        self::remove(self::dir($ctx));
    }

    /**
     * Caption of a Telegram album when it is complete and this call has to ask about it.
     *
     * @param array<string,mixed> $ctx
     * @return string|null null = photos are still coming, or another call asks
     */
    public static function album(array $ctx): ?string
    {
        $dir = self::dir($ctx);
        $me = (string)($ctx['raw']['message_id'] ?? '');
        if (empty($ctx['raw'][self::GATHERED])) {
            if (self::caption($ctx) !== '') {
                file_put_contents($dir . '/caption', self::caption($ctx));
            }
            file_put_contents($dir . '/last', $me);
            self::callSelf($ctx);

            return null;
        }
        sleep(self::ALBUM_WAIT);
        // Only the call made for the last photo finds its own mark, and only once.
        $taken = $dir . '/taken';
        if ((string)@file_get_contents($dir . '/last') !== $me || !@rename($dir . '/last', $taken)) {
            return null;
        }

        return trim((string)@file_get_contents($dir . '/caption'));
    }

    /** @param array<string,mixed> $ctx */
    public static function inAlbum(array $ctx): bool
    {
        return ($ctx['platform'] ?? '') === 'telegram' && (string)($ctx['raw']['media_group_id'] ?? '') !== '';
    }

    /** Files of the message were already downloaded by the first call. @param array<string,mixed> $ctx */
    public static function gathered(array $ctx): bool
    {
        return !empty($ctx['raw'][self::GATHERED]);
    }

    /** Sends the message to the own webhook once more and does not wait for the answer. @param array<string,mixed> $ctx */
    private static function callSelf(array $ctx): void
    {
        $bot = (string)($ctx['bot'] ?? 'staff');
        $secret = (string)(BotRegistry::channel($bot, 'telegram')['webhook_secret'] ?? '');
        $ch = curl_init(AssistantLinks::base() . '/bots/webhook/telegram/' . rawurlencode($bot));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => 900,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: ' . $secret],
            CURLOPT_POSTFIELDS => (string)json_encode(['message' => [self::GATHERED => 1] + $ctx['raw']], JSON_UNESCAPED_UNICODE),
        ]);
        curl_exec($ch);
    }

    /** @param array<string,mixed> $ctx */
    private static function dir(array $ctx): string
    {
        return base_path(self::DIR . '/' . substr(hash('sha256', implode('|', [(int)($ctx['user']['id'] ?? 0), $ctx['platform'] ?? '', $ctx['bot'] ?? '', $ctx['chat_id'] ?? ''])), 0, 32));
    }

    private static function sweep(): void
    {
        foreach (glob(base_path(self::DIR . '/*'), GLOB_ONLYDIR) ?: [] as $d) {
            if ((int)filemtime($d) < time() - self::TTL) {
                self::remove($d);
            }
        }
    }

    private static function remove(string $dir): void
    {
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
}
