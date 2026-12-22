<?php
declare(strict_types=1);

final class TelegramPublisher implements SocialPublisher, SocialPreviewable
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

        $composed = $this->compose($post, is_array($snapshot['hashtags'] ?? null) ? $snapshot['hashtags'] : [], $settings);
        $text = $composed['text'];
        $parseMode = $composed['parse_mode'];
        $imagePaths = [];
        $videoPath = null;
        foreach ($composed['asset_ids'] as $assetId) {
            $asset = SocialAssetStore::find($assetId);
            if ($asset !== null) {
                $abs = SocialAssetStore::absolutePath((string)$asset['storage_path']);
                if (is_file($abs)) {
                    $videoPath = $abs;
                }
            }
        }
        foreach ($composed['attachment_ids'] as $mediaId) {
            if (class_exists('MediaAttachmentsRepository', false) && class_exists('MediaStore', false)) {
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
                $res = BotClient::sendTelegramVideo($token, $chatId, $videoPath, $text, $parseMode);
            } elseif ($imagePaths !== []) {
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

    /**
     * What goes to Telegram for a post — shared by publish() and preview() so they cannot drift.
     * Pure: no network, no file access. Media are references; publish() materializes them.
     *
     * @param array<string,mixed> $post
     * @param list<array<string,mixed>> $hashtags
     * @param array<string,mixed> $settings channel settings
     * @return array{text:string,parse_mode:string,attachment_ids:list<int>,asset_ids:list<int>}
     */
    public function compose(array $post, array $hashtags, array $settings): array
    {
        $parseMode = trim((string)($settings['parse_mode'] ?? 'HTML'));
        if ($parseMode === '') {
            $parseMode = 'HTML';
        }
        $attachmentIds = [];
        $assetIds = [];
        foreach ((is_array($post['media'] ?? null) ? $post['media'] : []) as $m) {
            $assetId = (int)($m['asset_id'] ?? 0);
            $mediaId = (int)($m['media_attachment_id'] ?? 0);
            if ($assetId > 0) {
                $assetIds[] = $assetId;
            } elseif ($mediaId > 0) {
                $attachmentIds[] = $mediaId;
            }
        }

        return [
            'text' => $this->buildCaption($post, $hashtags),
            'parse_mode' => $parseMode,
            'attachment_ids' => $attachmentIds,
            'asset_ids' => $assetIds,
        ];
    }

    public function preview(array $snapshot): array
    {
        $post = is_array($snapshot['post'] ?? null) ? $snapshot['post'] : [];
        $channel = is_array($snapshot['channel'] ?? null) ? $snapshot['channel'] : [];
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $hashtags = is_array($snapshot['hashtags'] ?? null) ? $snapshot['hashtags'] : [];
        $warnings = [];
        try {
            $this->validate($post, $channel, is_array($post['media'] ?? null) ? $post['media'] : []);
        } catch (Throwable $e) {
            $warnings[] = $e->getMessage();
        }
        if (!class_exists('BotClient', false)) {
            return [
                'mode' => 'inline',
                'title' => t('social.preview.tg.title'),
                'html' => '',
                'warnings' => array_merge($warnings, [t('social.preview.tg.no_bots')]),
                'facts' => [],
            ];
        }

        $c = $this->compose($post, $hashtags, $settings);
        $images = [];
        foreach ($c['attachment_ids'] as $mediaId) {
            $att = class_exists('MediaAttachmentsRepository', false) ? MediaAttachmentsRepository::find($mediaId) : null;
            if ($att === null || empty($att['storage_path'])) {
                $warnings[] = t('social.preview.tg.image_missing', ['id' => $mediaId]);
                continue;
            }
            $url = '';
            if (class_exists('MediaPublic', false)) {
                $en = MediaPublic::enrich($att);
                $url = (string)($en['thumb_url'] ?? '') !== '' ? (string)$en['thumb_url'] : (string)($en['public_url'] ?? '');
            }
            $images[] = ['id' => $mediaId, 'url' => $url];
        }
        $hasVideo = false;
        $videoName = '';
        foreach ($c['asset_ids'] as $assetId) {
            $asset = SocialAssetStore::find($assetId);
            if ($asset !== null && is_file(SocialAssetStore::absolutePath((string)$asset['storage_path']))) {
                $hasVideo = true;
                $videoName = (string)($asset['title'] ?? ('#' . $assetId));
            }
        }
        $plan = BotClient::planTelegram($c['text'], count($images), $c['parse_mode'], true, null, $hasVideo);
        if ($plan['images_dropped'] > 0) {
            $warnings[] = t('social.preview.tg.album_cap', ['max' => BotClient::ALBUM_MAX, 'n' => $plan['images_dropped']]);
        }
        foreach ($plan['steps'] as $st) {
            if (!empty($st['truncated'])) {
                $warnings[] = t('social.preview.tg.video_truncated', ['max' => BotClient::CAPTION_MAX]);
            }
        }
        $steps = [];
        foreach ($plan['steps'] as $st) {
            $r = SocialTelegramHtml::render((string)$st['text'], (string)$st['parse_mode']);
            $warnings = array_merge($warnings, $r['warnings']);
            $st['html'] = $r['html'];
            $steps[] = $st;
        }
        $botName = trim((string)($channel['name'] ?? ''));
        $html = SocialPreview::capture('telegram', [
            'steps' => $steps,
            'images' => $images,
            'video_name' => $hasVideo ? $videoName : '',
            'channel_name' => $botName !== '' ? $botName : 'Telegram',
        ]);

        return [
            'mode' => 'inline',
            'title' => t('social.preview.tg.title'),
            'html' => $html,
            'warnings' => array_values(array_unique($warnings)),
            'facts' => [
                t('social.preview.tg.fact.parse_mode') => $c['parse_mode'],
                t('social.preview.tg.fact.length') => $plan['text_length'] . ' / ' . BotClient::CAPTION_MAX . ' ('
                    . t('social.preview.tg.fact.caption_limit') . '), ' . BotClient::MESSAGE_MAX . ' (' . t('social.preview.tg.fact.message_limit') . ')',
                t('social.preview.tg.fact.messages') => (string)count($plan['steps']),
            ],
            'plan' => [
                'steps' => array_map(static fn (array $st): array => [
                    'type' => $st['type'], 'count' => $st['count'], 'caption' => $st['caption'],
                    'parse_mode' => $st['parse_mode'], 'text' => $st['text'], 'truncated' => $st['truncated'],
                ], $steps),
                'text_length' => $plan['text_length'],
                'images' => count($images),
            ],
        ];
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
}
