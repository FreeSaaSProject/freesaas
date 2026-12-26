<?php
declare(strict_types=1);

/** Voice questions: the recording goes through the shared speech queue of the `asr` module, the text comes back as a message. */
final class AssistantVoice
{
    public const CONSUMER = 'assistant';
    private const MAX_BYTES = 25 * 1024 * 1024;
    private const EXT = ['audio/webm' => 'webm', 'video/webm' => 'webm', 'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'video/mp4' => 'm4a', 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav'];

    /** Speech recognition is on and has a worker to do it. */
    public static function enabled(): bool
    {
        return class_exists('VoiceTranscribeQueue', false)
            && (AsrWorkerAuth::configuredToken() !== '' || (class_exists('AsrPushWorkers', false) && AsrPushWorkers::available() && AsrPushWorkers::enabled() !== []));
    }

    /** Recording made on the page. @param array<string,mixed> $file one entry of $_FILES @return string job id */
    public static function upload(array $file): string
    {
        $path = (string)($file['tmp_name'] ?? '');
        $type = strtolower(trim(explode(';', (string)($file['type'] ?? ''))[0]));
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($path) || !isset(self::EXT[$type])) {
            throw new InvalidArgumentException(t('assistant.voice.err.file'));
        }
        if ((int)filesize($path) > self::MAX_BYTES) {
            throw new InvalidArgumentException(t('assistant.voice.err.too_long'));
        }
        $res = VoiceTranscribeQueue::enqueue('web', '', Auth::userId(), $path, self::EXT[$type], ['consumer_module' => self::CONSUMER]);
        if (!$res['ok']) {
            throw new InvalidArgumentException(t('assistant.voice.err.failed'));
        }

        return $res['job_id'];
    }

    /** Own recording made on the page. @return array{state:string,text:string,error:string}|null null = no such recording of this user */
    public static function status(string $jobId): ?array
    {
        foreach (['done', 'processing', 'pending'] as $state) {
            $job = VoiceTranscribeQueue::load($state, $jobId);
            if ($job === null) {
                continue;
            }
            if (($job['platform'] ?? '') !== 'web' || ($job['consumer_module'] ?? '') !== self::CONSUMER || (int)($job['user_id'] ?? 0) !== Auth::userId()) {
                return null;
            }
            $text = trim((string)($job['text'] ?? ''));
            $error = '';
            if ($state === 'done' && $text === '') {
                $error = trim((string)($job['error'] ?? '')) !== '' ? t('assistant.voice.err.failed') : t('assistant.voice.err.empty');
            }

            return ['state' => $state, 'text' => $text, 'error' => $error];
        }

        return null;
    }

    /**
     * Voice sent to the bot while the assistant is listening. @param array<string,mixed> $ctx
     *
     * @return string|null text for the person; null = not a voice message
     */
    public static function fromBot(array $ctx, int $userId): ?string
    {
        $audio = VoiceTranscribeBotPlugin::extractAudioResult($ctx, is_array($ctx['raw'] ?? null) ? $ctx['raw'] : []);
        if ($audio === null) {
            return null;
        }
        if (!$audio['ok']) {
            return t($audio['error'] === 'too_large' ? 'assistant.voice.err.too_long' : 'assistant.voice.err.file');
        }
        $res = VoiceTranscribeQueue::enqueue(
            (string)($ctx['platform'] ?? 'telegram'),
            (string)($ctx['chat_id'] ?? ''),
            $userId,
            $audio['path'],
            $audio['ext'],
            ['consumer_module' => self::CONSUMER, 'bot' => (string)($ctx['bot'] ?? 'staff')] + VoiceTranscribeBotPlugin::metaExtra($audio)
        );

        return t($res['ok'] ? 'assistant.voice.listening' : 'assistant.voice.err.failed');
    }
}
