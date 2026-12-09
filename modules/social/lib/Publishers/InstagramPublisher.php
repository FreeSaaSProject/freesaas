<?php
declare(strict_types=1);

final class InstagramPublisher implements SocialPublisher
{
    public function driverId(): string
    {
        return 'instagram';
    }

    public function supportedFormats(): array
    {
        return ['image', 'carousel', 'video', 'reel', 'text'];
    }

    public function validate(array $post, array $channel, array $media): void
    {
        if (!SocialConfig::metaConfigured()) {
            throw new InvalidArgumentException('Meta access token not configured');
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        if (trim((string)($settings['ig_user_id'] ?? '')) === '') {
            throw new InvalidArgumentException('instagram channel settings.ig_user_id required');
        }
        $format = (string)($post['format'] ?? 'image');
        if (!in_array($format, $this->supportedFormats(), true)) {
            throw new InvalidArgumentException('format not supported by instagram: ' . $format);
        }
        if ($format === 'text') {
            throw new InvalidArgumentException('instagram does not support text-only posts');
        }
        if ($media === []) {
            throw new InvalidArgumentException('instagram requires media');
        }
        if (SocialConfig::publicBaseUrl() === '') {
            throw new InvalidArgumentException('social.public_base_url required for Meta media URLs');
        }
    }

    public function publish(array $outbox, array $snapshot): SocialPublishResult
    {
        $client = MetaGraphClient::fromConfig();
        if ($client === null) {
            return new SocialPublishResult(ok: false, error: 'meta not configured', permanent: true);
        }
        $post = is_array($snapshot['post'] ?? null) ? $snapshot['post'] : [];
        $channel = is_array($snapshot['channel'] ?? null) ? $snapshot['channel'] : [];
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        $igUserId = trim((string)($settings['ig_user_id'] ?? ''));
        $caption = $this->caption($post, is_array($snapshot['hashtags'] ?? null) ? $snapshot['hashtags'] : []);
        $media = is_array($post['media'] ?? null) ? $post['media'] : [];
        $format = (string)($post['format'] ?? 'image');

        $extIds = is_array($outbox['external_ids'] ?? null) ? $outbox['external_ids'] : [];
        $containerId = (string)($extIds['container_id'] ?? '');

        try {
            if ($containerId === '') {
                $url = $this->firstMediaUrl($media, $format);
                if ($url === '') {
                    return new SocialPublishResult(ok: false, error: 'no public media url', permanent: true);
                }
                $params = ['caption' => $caption];
                if (in_array($format, ['video', 'reel'], true)) {
                    $params['media_type'] = $format === 'reel' ? 'REELS' : 'VIDEO';
                    $params['video_url'] = $url;
                } else {
                    $params['image_url'] = $url;
                }
                $created = $client->post($igUserId . '/media', $params);
                if (!$created['ok']) {
                    return new SocialPublishResult(
                        ok: false,
                        error: $created['error'],
                        permanent: $this->isPermanent($created['error']),
                        ambiguous: false,
                    );
                }
                $containerId = (string)(($created['data']['id'] ?? ''));
                if ($containerId === '') {
                    return new SocialPublishResult(ok: false, error: 'no container id', permanent: false, ambiguous: true);
                }
                SocialOutboxRepository::saveExternalIds((int)$outbox['id'], ['container_id' => $containerId]);
            }

            $published = $client->post($igUserId . '/media_publish', ['creation_id' => $containerId]);
            if (!$published['ok']) {
                // Media may still be processing — treat as temp / ambiguous.
                $ambiguous = stripos($published['error'], 'not ready') !== false
                    || stripos($published['error'], 'IN_PROGRESS') !== false;

                return new SocialPublishResult(
                    ok: false,
                    error: $published['error'],
                    permanent: !$ambiguous && $this->isPermanent($published['error']),
                    ambiguous: $ambiguous,
                    externalIds: ['container_id' => $containerId],
                );
            }
            $mediaId = (string)(($published['data']['id'] ?? ''));

            return new SocialPublishResult(
                ok: true,
                externalId: $mediaId,
                externalUrl: '',
                externalIds: ['container_id' => $containerId, 'media_id' => $mediaId],
            );
        } catch (Throwable $e) {
            return new SocialPublishResult(ok: false, error: $e->getMessage(), permanent: false, ambiguous: true);
        }
    }

    public function probe(array $outbox): ?SocialPublishResult
    {
        $client = MetaGraphClient::fromConfig();
        if ($client === null) {
            return null;
        }
        $extIds = is_array($outbox['external_ids'] ?? null) ? $outbox['external_ids'] : [];
        $mediaId = (string)($outbox['external_id'] ?? ($extIds['media_id'] ?? ''));
        if ($mediaId === '') {
            return null;
        }
        $res = $client->get($mediaId, ['fields' => 'id,permalink']);
        if (!$res['ok']) {
            return null;
        }
        $data = $res['data'] ?? [];

        return new SocialPublishResult(
            ok: true,
            externalId: (string)($data['id'] ?? $mediaId),
            externalUrl: (string)($data['permalink'] ?? ''),
            externalIds: $extIds + ['media_id' => $mediaId],
        );
    }

    /**
     * @param list<array<string,mixed>> $media
     */
    private function firstMediaUrl(array $media, string $format): string
    {
        foreach ($media as $m) {
            $assetId = (int)($m['asset_id'] ?? 0);
            $mediaId = (int)($m['media_attachment_id'] ?? 0);
            if (in_array($format, ['video', 'reel'], true) && $assetId > 0) {
                return SocialAssetStore::publicUrl($assetId);
            }
            if ($mediaId > 0 && class_exists('MediaPublic', false) && class_exists('MediaAttachmentsRepository', false)) {
                $att = MediaAttachmentsRepository::find($mediaId);
                if ($att !== null) {
                    $urls = MediaPublic::urlsForRow($att);
                    $url = (string)($urls['public_url'] ?? '');
                    if ($url !== '') {
                        $base = SocialConfig::publicBaseUrl();
                        if ($base !== '' && str_starts_with($url, '/')) {
                            return $base . $url;
                        }

                        return $url;
                    }
                }
            }
            if ($assetId > 0) {
                return SocialAssetStore::publicUrl($assetId);
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $post
     * @param list<array<string,mixed>> $hashtags
     */
    private function caption(array $post, array $hashtags): string
    {
        $parts = [];
        $body = trim((string)($post['body'] ?? ''));
        if ($body === '') {
            $body = trim((string)($post['title'] ?? ''));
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

        return mb_substr(implode("\n\n", $parts), 0, 2200);
    }

    private function isPermanent(string $error): bool
    {
        $e = strtolower($error);

        return str_contains($e, 'oauth')
            || str_contains($e, 'permission')
            || str_contains($e, 'invalid')
            || str_contains($e, 'does not exist');
    }
}
