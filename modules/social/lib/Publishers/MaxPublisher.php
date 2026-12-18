<?php
declare(strict_types=1);

final class MaxPublisher implements SocialPublisher
{
    public function driverId(): string
    {
        return 'max';
    }

    public function supportedFormats(): array
    {
        // video/reel need Max video upload in BotClient — not in v1
        return ['text', 'image', 'carousel', 'article'];
    }

    public function validate(array $post, array $channel, array $media): void
    {
        if (!ModuleManager::isEnabled('bots')) {
            throw new InvalidArgumentException('bots module required for max driver');
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $chatId = trim((string)($settings['chat_id'] ?? ''));
        if ($chatId === '') {
            throw new InvalidArgumentException('max channel settings.chat_id required');
        }
        $format = (string)($post['format'] ?? 'text');
        if (!in_array($format, $this->supportedFormats(), true)) {
            throw new InvalidArgumentException('format not supported by max: ' . $format);
        }
        if (in_array($format, ['image', 'carousel'], true) && $media === []) {
            throw new InvalidArgumentException('image/carousel requires media');
        }
    }

    public function publish(array $outbox, array $snapshot): SocialPublishResult
    {
        if (!class_exists('BotClient', false) || !class_exists('BotRegistry', false)) {
            return new SocialPublishResult(ok: false, error: 'bots not loaded', permanent: true);
        }
        $post = is_array($snapshot['post'] ?? null) ? $snapshot['post'] : [];
        $channel = is_array($snapshot['channel'] ?? null) ? $snapshot['channel'] : [];
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $chatId = trim((string)($settings['chat_id'] ?? ''));
        $token = $this->resolveToken((int)($outbox['channel_id'] ?? 0), $settings);
        if ($token === '' || $chatId === '') {
            return new SocialPublishResult(ok: false, error: 'max token or chat_id missing', permanent: true);
        }

        $text = $this->buildCaption($post, is_array($snapshot['hashtags'] ?? null) ? $snapshot['hashtags'] : []);
        $media = is_array($post['media'] ?? null) ? $post['media'] : [];
        $imagePaths = [];
        foreach ($media as $m) {
            $mediaId = (int)($m['media_attachment_id'] ?? 0);
            if ($mediaId > 0 && class_exists('MediaAttachmentsRepository', false) && class_exists('MediaStore', false)) {
                $att = MediaAttachmentsRepository::find($mediaId);
                if ($att !== null && !empty($att['storage_path'])) {
                    try {
                        $abs = (new MediaStore())->materialize((string)$att['storage_path']);
                        if (is_file($abs)) {
                            $imagePaths[] = $abs;
                        }
                    } catch (Throwable $e) {
                        // skip missing image
                    }
                }
            }
        }

        try {
            if ($imagePaths !== []) {
                $res = BotClient::sendWithImages('max', $token, $chatId, $text, null, $imagePaths);
            } else {
                $res = BotClient::sendMessage('max', $token, $chatId, $text, null, '');
            }
        } catch (Throwable $e) {
            return new SocialPublishResult(ok: false, error: $e->getMessage(), permanent: false);
        }

        if (empty($res['ok'])) {
            $err = (string)($res['error'] ?? 'max send failed');
            $permanent = stripos($err, 'chat not found') !== false
                || stripos($err, 'unauthorized') !== false
                || stripos($err, 'forbidden') !== false
                || stripos($err, 'invalid token') !== false;

            return new SocialPublishResult(ok: false, error: $err, permanent: $permanent);
        }

        $data = is_array($res['data'] ?? null) ? $res['data'] : null;
        $msgId = BotClient::extractMessageId('max', $data) ?? '';

        return new SocialPublishResult(
            ok: true,
            externalId: $msgId,
            externalUrl: '',
            externalIds: ['message_id' => $msgId, 'chat_id' => $chatId],
        );
    }

    public function probe(array $outbox): ?SocialPublishResult
    {
        if ((string)($outbox['external_id'] ?? '') !== '') {
            return new SocialPublishResult(
                ok: true,
                externalId: (string)$outbox['external_id'],
                externalUrl: (string)($outbox['external_url'] ?? ''),
                externalIds: is_array($outbox['external_ids'] ?? null) ? $outbox['external_ids'] : [],
            );
        }

        return null;
    }

    /** @param array<string,mixed> $settings */
    private function resolveToken(int $channelId, array $settings): string
    {
        $secrets = SocialConfig::channelSecrets($channelId);
        if (!empty($secrets['max_token'])) {
            return (string)$secrets['max_token'];
        }
        $botCode = trim((string)($secrets['bot_code'] ?? ($settings['bot_code'] ?? 'social')));
        if ($botCode === '') {
            $botCode = 'social';
        }
        $ch = BotRegistry::channel($botCode, 'max');
        if ($ch !== null && trim((string)$ch['token']) !== '') {
            return trim((string)$ch['token']);
        }
        $staff = BotRegistry::channel('staff', 'max');

        return $staff !== null ? trim((string)$staff['token']) : '';
    }

    /**
     * @param array<string,mixed> $post
     * @param list<array<string,mixed>> $hashtags
     */
    private function buildCaption(array $post, array $hashtags): string
    {
        $parts = [];
        $title = trim((string)($post['title'] ?? ''));
        $body = trim((string)($post['body'] ?? ''));
        if ($title !== '') {
            $parts[] = '<b>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b>';
        }
        if ($body !== '') {
            $parts[] = $body;
        }
        $tags = [];
        foreach ($hashtags as $h) {
            $name = trim((string)($h['name'] ?? ''));
            if ($name !== '') {
                $tags[] = '#' . ltrim($name, '#');
            }
        }
        if ($tags !== []) {
            $parts[] = implode(' ', $tags);
        }

        return implode("\n\n", $parts);
    }
}
