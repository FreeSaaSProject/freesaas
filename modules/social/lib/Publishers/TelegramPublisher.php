<?php
declare(strict_types=1);

final class TelegramPublisher implements SocialPublisher
{
    public function driverId(): string
    {
        return 'telegram';
    }

    public function supportedFormats(): array
    {
        return ['text', 'image', 'carousel', 'video', 'reel', 'article'];
    }

    public function validate(array $post, array $channel, array $media): void
    {
        if (!ModuleManager::isEnabled('bots')) {
            throw new InvalidArgumentException('bots module required for telegram driver');
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $chatId = trim((string)($settings['chat_id'] ?? ''));
        if ($chatId === '') {
            throw new InvalidArgumentException('telegram channel settings.chat_id required');
        }
        $format = (string)($post['format'] ?? 'text');
        if (!in_array($format, $this->supportedFormats(), true)) {
            throw new InvalidArgumentException('format not supported by telegram: ' . $format);
        }
        if (in_array($format, ['image', 'carousel'], true) && $media === []) {
            throw new InvalidArgumentException('image/carousel requires media');
        }
        if (in_array($format, ['video', 'reel'], true)) {
            $hasVideo = false;
            foreach ($media as $m) {
                if ((int)($m['asset_id'] ?? 0) > 0) {
                    $hasVideo = true;
                    break;
                }
            }
            if (!$hasVideo) {
                throw new InvalidArgumentException('video/reel requires social asset');
            }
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
            return new SocialPublishResult(ok: false, error: 'telegram token or chat_id missing', permanent: true);
        }

        $text = $this->buildCaption($post, is_array($snapshot['hashtags'] ?? null) ? $snapshot['hashtags'] : []);
        $parseMode = (string)($settings['parse_mode'] ?? 'HTML');
        $media = is_array($post['media'] ?? null) ? $post['media'] : [];
        $imagePaths = [];
        $videoPath = null;
        foreach ($media as $m) {
            $assetId = (int)($m['asset_id'] ?? 0);
            $mediaId = (int)($m['media_attachment_id'] ?? 0);
            if ($assetId > 0) {
                $asset = SocialAssetStore::find($assetId);
                if ($asset !== null) {
                    $abs = SocialAssetStore::absolutePath((string)$asset['storage_path']);
                    if (is_file($abs)) {
                        $videoPath = $abs;
                    }
                }
            } elseif ($mediaId > 0 && class_exists('MediaAttachmentsRepository', false) && class_exists('MediaStore', false)) {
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
            if ($videoPath !== null) {
                $res = $this->sendVideo($token, $chatId, $videoPath, $text, $parseMode);
            } elseif ($imagePaths !== []) {
                // Caption+parse_mode on first photo when text fits; otherwise photos then text with parse_mode.
                $res = BotClient::sendWithImages(
                    'telegram',
                    $token,
                    $chatId,
                    $text,
                    null,
                    $imagePaths,
                    $parseMode,
                    true
                );
            } else {
                $res = BotClient::sendMessage('telegram', $token, $chatId, $text, null, $parseMode);
            }
        } catch (Throwable $e) {
            return new SocialPublishResult(ok: false, error: $e->getMessage(), permanent: false);
        }

        if (empty($res['ok'])) {
            $err = (string)($res['error'] ?? 'telegram send failed');
            $permanent = stripos($err, 'chat not found') !== false
                || stripos($err, 'bot was blocked') !== false
                || stripos($err, 'unauthorized') !== false;

            return new SocialPublishResult(ok: false, error: $err, permanent: $permanent);
        }

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $msg = is_array($data['result'] ?? null) ? $data['result'] : $data;
        $msgId = (string)($msg['message_id'] ?? ($msg[0]['message_id'] ?? ''));

        return new SocialPublishResult(
            ok: true,
            externalId: $msgId,
            externalUrl: '',
            externalIds: ['message_id' => $msgId, 'chat_id' => $chatId],
        );
    }

    public function probe(array $outbox): ?SocialPublishResult
    {
        // Telegram has no reliable "get message" without chat history privileges.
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
        if (!empty($secrets['telegram_token'])) {
            return (string)$secrets['telegram_token'];
        }
        $botCode = trim((string)($secrets['bot_code'] ?? ($settings['bot_code'] ?? 'social')));
        if ($botCode === '') {
            $botCode = 'social';
        }
        $ch = BotRegistry::channel($botCode, 'telegram');
        if ($ch !== null && trim((string)$ch['token']) !== '') {
            return trim((string)$ch['token']);
        }
        // Fallback generic staff bot
        $staff = BotRegistry::channel('staff', 'telegram');

        return $staff !== null ? trim((string)$staff['token']) : '';
    }

    /**
     * Build Telegram HTML caption. Plain title is escaped then wrapped in <b>.
     * Body is Telegram HTML as authored — not re-escaped (so <b>, <a href>, <i> work).
     *
     * @param array<string,mixed> $post
     * @param list<array<string,mixed>> $hashtags
     */
    private function buildCaption(array $post, array $hashtags): string
    {
        $parts = [];
        $title = trim((string)($post['title'] ?? ''));
        $body = trim((string)($post['body'] ?? ''));
        if ($title !== '') {
            // Escape plain title only; do not escape body (would break intentional HTML).
            $parts[] = '<b>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b>';
        }
        if ($body !== '') {
            $parts[] = $body;
        }
        $tags = [];
        foreach ($hashtags as $h) {
            $name = trim((string)($h['name'] ?? ''));
            if ($name !== '') {
                $safe = htmlspecialchars(ltrim($name, '#'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if ($safe !== '') {
                    $tags[] = '#' . $safe;
                }
            }
        }
        if ($tags !== []) {
            $parts[] = implode(' ', $tags);
        }

        return implode("\n\n", $parts);
    }

    /** @return array{ok:bool,data:?array,error:string} */
    private function sendVideo(string $token, string $chatId, string $path, string $caption, string $parseMode): array
    {
        $fields = [
            'chat_id' => $chatId,
            'video' => new CURLFile($path, 'video/mp4', basename($path)),
            'caption' => mb_substr($caption, 0, 1024),
            'parse_mode' => $parseMode,
        ];
        $ref = new ReflectionClass(BotClient::class);
        if ($ref->hasMethod('tgRequest')) {
            $m = $ref->getMethod('tgRequest');
            $m->setAccessible(true);

            return $m->invoke(null, $token, 'sendVideo', $fields);
        }

        // Direct HTTP fallback
        $url = 'https://api.telegram.org/bot' . $token . '/sendVideo';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        if ($raw === false) {
            return ['ok' => false, 'data' => null, 'error' => $err !== '' ? $err : 'curl failed'];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['ok'])) {
            return ['ok' => false, 'data' => is_array($data) ? $data : null, 'error' => (string)($data['description'] ?? 'sendVideo failed')];
        }

        return ['ok' => true, 'data' => $data, 'error' => ''];
    }
}
