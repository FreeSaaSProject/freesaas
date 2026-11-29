<?php
declare(strict_types=1);

/** Staff bot: accept voice/audio → queue → Mac/Whisper worker → reply or EventBus consumer. */
final class VoiceTranscribeBotPlugin
{
    /** Max attachment download. Telegram stays at the Bot API ceiling (~20 MB) and is not affected. */
    private const MAX_DOWNLOAD_BYTES = 300 * 1024 * 1024;
    private const MAX_DOWNLOAD_SEC = 600;
    public static function register(): void
    {
        if (!ModuleManager::isEnabled('bots') || !class_exists('BotPlugins', false)) {
            return;
        }

        BotPlugins::register('voice_transcribe', [
            'priority' => 80,
            'audiences' => ['staff'],
            'label' => 'bots.catalog.staff.voice_transcribe',
            'module' => 'asr',
            'cabinet_buttons' => static function (array $ctx): array {
                if (($ctx['audience'] ?? '') !== 'staff') {
                    return [];
                }
                return [[[
                    'text' => t('bots.catalog.staff.voice_transcribe'),
                    'callback_data' => 'voice_transcribe',
                ]]];
            },
            'handle_callback' => static function (array $ctx) {
                if (($ctx['audience'] ?? '') !== 'staff') {
                    return null;
                }
                if ((string)($ctx['callback_data'] ?? '') !== 'voice_transcribe') {
                    return null;
                }
                self::reply($ctx, t('asr.bot.voice.help'), [
                    'inline_keyboard' => [[[
                        'text' => t('bots.cabinet.refresh'),
                        'callback_data' => 'cabinet',
                    ]]],
                ]);
                return true;
            },
            'handle_message' => static function (array $ctx) {
                if (($ctx['audience'] ?? '') !== 'staff') {
                    return null;
                }
                $user = is_array($ctx['user'] ?? null) ? $ctx['user'] : null;
                $uid = (int)($user['id'] ?? 0);
                if ($uid < 1) {
                    return null;
                }
                $raw = is_array($ctx['raw'] ?? null) ? $ctx['raw'] : [];
                // Video (incl. round video notes): the edge worker cuts the audio track with ffmpeg.
                $extracted = self::extractAudioResult($ctx, $raw, true);
                if ($extracted === null) {
                    return null;
                }
                if (!$extracted['ok']) {
                    self::reply($ctx, $extracted['error'] === 'too_large'
                        ? t('asr.bot.voice.too_large')
                        : t('asr.bot.voice.download_fail'));
                    return true;
                }
                $res = VoiceTranscribeQueue::enqueue(
                    (string)($ctx['platform'] ?? 'telegram'),
                    (string)($ctx['chat_id'] ?? ''),
                    $uid,
                    $extracted['path'],
                    $extracted['ext'],
                    self::metaExtra($extracted)
                );
                if (!$res['ok']) {
                    self::reply($ctx, t('asr.bot.voice.enqueue_fail'));
                    return true;
                }
                self::reply($ctx, t('asr.bot.voice.accepted', ['id' => $res['job_id']]));
                return true;
            },
        ]);
    }

    /**
     * Public enqueue for other plugins (e.g. fit_food_entry).
     *
     * @param array<string,mixed> $extra
     * @return array{ok:bool,job_id:string,error:string}
     */
    public static function enqueueFromPath(
        string $platform,
        string $chatId,
        int $userId,
        string $tmpPath,
        string $ext,
        array $extra = []
    ): array {
        return VoiceTranscribeQueue::enqueue($platform, $chatId, $userId, $tmpPath, $ext, $extra);
    }

    /**
     * BC wrapper for consumer plugins: null when no audio or download failed.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $raw
     * @return array{path:string,ext:string,message_date:int,duration:int}|null
     */
    public static function extractAudio(array $ctx, array $raw): ?array
    {
        $res = self::extractAudioResult($ctx, $raw);
        if ($res === null || !$res['ok']) {
            return null;
        }
        return [
            'path' => $res['path'],
            'ext' => $res['ext'],
            'message_date' => $res['message_date'],
            'duration' => $res['duration'],
        ];
    }

    /**
     * null = message has no audio attachment; ok=false = audio present but not downloadable
     * (error: too_large | download_failed).
     *
     * $allowVideo also accepts Telegram video / video_note and Max video attachments (media_kind=video);
     * consumers that only want voice keep the default false.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $raw
     * @return array{ok:bool,path:string,ext:string,error:string,message_date:int,duration:int,media_kind:string}|null
     */
    public static function extractAudioResult(array $ctx, array $raw, bool $allowVideo = false): ?array
    {
        $platform = (string)($ctx['platform'] ?? 'telegram');
        $token = (string)($ctx['token'] ?? '');
        if ($platform === 'telegram') {
            $voice = is_array($raw['voice'] ?? null) ? $raw['voice'] : null;
            $audio = is_array($raw['audio'] ?? null) ? $raw['audio'] : null;
            $document = is_array($raw['document'] ?? null) ? $raw['document'] : null;
            $video = null;
            if ($allowVideo) {
                $video = is_array($raw['video'] ?? null)
                    ? $raw['video']
                    : (is_array($raw['video_note'] ?? null) ? $raw['video_note'] : null);
            }
            $att = $voice ?? $audio ?? $video ?? $document;
            if ($att === null) {
                return null;
            }
            $fileId = (string)($att['file_id'] ?? '');
            $mime = (string)($att['mime_type'] ?? '');
            if ($document !== null && $voice === null && $audio === null && $video === null
                && preg_match('#^(image/|text/|application/pdf)#', $mime) === 1) {
                return null;
            }
            if ($fileId === '' || $token === '') {
                return null;
            }
            $isVideo = ($att === $video) || strpos(strtolower($mime), 'video/') === 0;
            $meta = [
                'message_date' => (int)($raw['date'] ?? 0),
                'duration' => (int)($att['duration'] ?? 0),
                'media_kind' => $isVideo ? 'video' : 'audio',
            ];
            $prefer = self::extFromMime($mime, $isVideo ? 'mp4' : 'ogg');
            $dl = BotClient::downloadTelegramFile($token, $fileId, $prefer);
            if (!$dl['ok']) {
                return self::failed(self::failReason((string)($dl['error'] ?? '')), $meta);
            }
            return ['ok' => true, 'path' => $dl['path'], 'ext' => $dl['ext'], 'error' => ''] + $meta;
        }

        // Max
        $body = is_array($raw['body'] ?? null) ? $raw['body'] : [];
        $attachments = is_array($body['attachments'] ?? null) ? $body['attachments'] : [];
        if ($attachments === [] && isset($raw['link']['message']['attachments']) && is_array($raw['link']['message']['attachments'])) {
            $attachments = $raw['link']['message']['attachments'];
        }
        $ts = (int)($raw['timestamp'] ?? $body['timestamp'] ?? 0);
        if ($ts > 100000000000) {
            $ts = intdiv($ts, 1000);
        }
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $type = strtolower((string)($att['type'] ?? ''));
            $payload = is_array($att['payload'] ?? null) ? $att['payload'] : [];
            $typeIsVideo = $allowVideo && strpos($type, 'video') !== false;
            $maybeAudio = in_array($type, ['audio', 'voice'], true) || strpos($type, 'audio') !== false
                || $type === 'file' || $typeIsVideo;
            if (!$maybeAudio) {
                continue;
            }
            $url = '';
            foreach (['url', 'download_url', 'file_url', 'link', 'href'] as $k) {
                if (!empty($payload[$k]) && is_string($payload[$k])) {
                    $url = trim($payload[$k]);
                    break;
                }
            }
            if ($url === '') {
                continue;
            }
            $mime = (string)($payload['mime_type'] ?? $payload['content_type'] ?? '');
            $isVideo = $typeIsVideo || ($allowVideo && strpos(strtolower($mime), 'video/') === 0);
            $meta = [
                'message_date' => $ts,
                'duration' => (int)($payload['duration'] ?? $att['duration'] ?? 0),
                'media_kind' => $isVideo ? 'video' : 'audio',
            ];
            $ext = self::extFromMime($mime, $isVideo ? 'mp4' : 'ogg');
            // Telegram getFile stops at 20 MB. Max gives a direct URL, so a long video can come through.
            @set_time_limit(self::MAX_DOWNLOAD_SEC + 30);
            $dl = BotClient::downloadUrlToTemp($url, $ext, self::MAX_DOWNLOAD_BYTES, self::MAX_DOWNLOAD_SEC);
            if (!$dl['ok']) {
                return self::failed(self::failReason((string)($dl['error'] ?? '')), $meta);
            }
            return ['ok' => true, 'path' => $dl['path'], 'ext' => $dl['ext'], 'error' => ''] + $meta;
        }
        return null;
    }

    /**
     * Job extra from extractAudioResult (message time + duration for later import into base_records).
     *
     * @param array<string,mixed> $extracted
     * @return array<string,int|string>
     */
    public static function metaExtra(array $extracted): array
    {
        $out = [];
        foreach (['message_date', 'duration'] as $k) {
            if ((int)($extracted[$k] ?? 0) > 0) {
                $out[$k] = (int)$extracted[$k];
            }
        }
        if (($extracted['media_kind'] ?? '') === 'video') {
            $out['media_kind'] = 'video';
        }
        return $out;
    }

    /** MIME subtype → file extension (ffmpeg probes content; the extension only drives worker routing). */
    private static function extFromMime(string $mime, string $default): string
    {
        $mime = strtolower(trim($mime));
        if ($mime === '' || strpos($mime, '/') === false) {
            return $default;
        }
        $sub = substr($mime, strpos($mime, '/') + 1);
        $sub = trim((string)explode(';', $sub)[0]);
        $map = [
            'quicktime' => 'mov',
            'x-matroska' => 'mkv',
            'x-msvideo' => 'avi',
            'x-m4a' => 'm4a',
            'mpeg' => $default === 'mp4' ? 'mp4' : 'mp3',
        ];
        $ext = $map[$sub] ?? $sub;
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: $default;
        return $ext !== '' ? $ext : $default;
    }

    private static function failReason(string $error): string
    {
        $e = strtolower($error);
        foreach (['too big', 'too large', 'size', 'exceed', 'limit'] as $needle) {
            if (strpos($e, $needle) !== false) {
                return 'too_large';
            }
        }
        return 'download_failed';
    }

    /**
     * @param array{message_date:int,duration:int,media_kind?:string} $meta
     * @return array{ok:bool,path:string,ext:string,error:string,message_date:int,duration:int,media_kind?:string}
     */
    private static function failed(string $reason, array $meta): array
    {
        return ['ok' => false, 'path' => '', 'ext' => '', 'error' => $reason] + $meta;
    }

    /**
     * Called after the job is done — consumers via EventBus, else transcript reply in the chat.
     * Consumers may set handled (no default reply) and audio_taken (they moved audio_path away).
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed> final event payload
     */
    public static function deliverResult(
        array $job,
        string $text,
        string $error,
        string $textRaw = '',
        ?int $playtime = null
    ): array {
        $audioPath = VoiceTranscribeQueue::audioPath($job);
        $payload = EventBus::emit('bots.voice.transcription_result', [
            'job' => $job,
            'text' => $text,
            'text_raw' => $textRaw !== '' ? $textRaw : $text,
            'playtime' => $playtime,
            'audio_path' => ($audioPath !== '' && is_file($audioPath)) ? $audioPath : '',
            'error' => $error,
            'handled' => false,
            'audio_taken' => false,
        ]);
        if (!is_array($payload)) {
            $payload = [];
        }
        if (!empty($payload['handled']) || !class_exists('BotsConfig', false) || !class_exists('BotClient', false)) {
            return $payload;
        }

        $platform = (string)($job['platform'] ?? 'telegram');
        $chatId = (string)($job['chat_id'] ?? '');
        $jobId = (string)($job['job_id'] ?? '');
        $cfg = BotsConfig::channel('staff', $platform === 'max' ? 'max' : 'telegram');
        $token = is_array($cfg) ? (string)($cfg['token'] ?? '') : '';
        if ($token === '' || $chatId === '') {
            return $payload;
        }
        if ($error !== '') {
            BotClient::sendMessage($platform, $token, $chatId, t('asr.bot.voice.err', [
                'id' => $jobId,
                'error' => $error,
            ]));
            return $payload;
        }
        if ($text === '') {
            BotClient::sendMessage($platform, $token, $chatId, t('asr.bot.voice.empty', ['id' => $jobId]));
            return $payload;
        }
        $body = t('asr.bot.voice.result', ['id' => $jobId]) . "\n\n"
            . VoiceTranscribeQueue::replyBody($text, $textRaw !== '' ? $textRaw : $text);
        BotClient::sendMessage($platform, $token, $chatId, $body);
        return $payload;
    }

    /**
     * @param array<string,mixed> $ctx
     * @param array<string,mixed>|null $markup
     */
    private static function reply(array $ctx, string $text, ?array $markup = null): void
    {
        if ((string)($ctx['token'] ?? '') === '' || (string)($ctx['chat_id'] ?? '') === '') {
            return;
        }
        BotClient::replyUi($ctx, $text, $markup);
    }
}
