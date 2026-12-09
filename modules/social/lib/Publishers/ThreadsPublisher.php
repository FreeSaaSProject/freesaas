<?php
declare(strict_types=1);

final class ThreadsPublisher implements SocialPublisher
{
    public function driverId(): string
    {
        return 'threads';
    }

    public function supportedFormats(): array
    {
        return ['text', 'image', 'video', 'carousel'];
    }

    public function validate(array $post, array $channel, array $media): void
    {
        if (!SocialConfig::metaConfigured()) {
            throw new InvalidArgumentException('Meta access token not configured');
        }
        $settings = is_array($channel['settings'] ?? null) ? $channel['settings'] : [];
        if (trim((string)($settings['threads_user_id'] ?? '')) === '') {
            throw new InvalidArgumentException('threads channel settings.threads_user_id required');
        }
        $format = (string)($post['format'] ?? 'text');
        if (!in_array($format, $this->supportedFormats(), true)) {
            throw new InvalidArgumentException('format not supported by threads: ' . $format);
        }
        if ($format !== 'text' && $media === []) {
            throw new InvalidArgumentException('media required for non-text threads posts');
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
        $userId = trim((string)($settings['threads_user_id'] ?? ''));
        $text = trim((string)($post['body'] ?? ''));
        if ($text === '') {
            $text = trim((string)($post['title'] ?? ''));
        }
        $hashtags = is_array($snapshot['hashtags'] ?? null) ? $snapshot['hashtags'] : [];
        $tags = [];
        foreach ($hashtags as $h) {
            $name = trim((string)($h['name'] ?? ''));
            if ($name !== '') {
                $tags[] = '#' . ltrim($name, '#');
            }
        }
        if ($tags !== []) {
            $text = trim($text . "\n\n" . implode(' ', $tags));
        }

        $extIds = is_array($outbox['external_ids'] ?? null) ? $outbox['external_ids'] : [];
        $containerId = (string)($extIds['container_id'] ?? '');

        try {
            if ($containerId === '') {
                $params = [
                    'media_type' => 'TEXT',
                    'text' => mb_substr($text, 0, 500),
                ];
                $media = is_array($post['media'] ?? null) ? $post['media'] : [];
                $format = (string)($post['format'] ?? 'text');
                if ($format === 'image' || $format === 'carousel') {
                    $url = $this->imageUrl($media);
                    if ($url !== '') {
                        $params['media_type'] = 'IMAGE';
                        $params['image_url'] = $url;
                    }
                } elseif ($format === 'video') {
                    $url = $this->videoUrl($media);
                    if ($url !== '') {
                        $params['media_type'] = 'VIDEO';
                        $params['video_url'] = $url;
                    }
                }
                $created = $client->post($userId . '/threads', $params);
                if (!$created['ok']) {
                    return new SocialPublishResult(
                        ok: false,
                        error: $created['error'],
                        permanent: stripos($created['error'], 'oauth') !== false,
                    );
                }
                $containerId = (string)(($created['data']['id'] ?? ''));
                if ($containerId === '') {
                    return new SocialPublishResult(ok: false, error: 'no threads container', permanent: false, ambiguous: true);
                }
                SocialOutboxRepository::saveExternalIds((int)$outbox['id'], ['container_id' => $containerId]);
            }

            $published = $client->post($userId . '/threads_publish', ['creation_id' => $containerId]);
            if (!$published['ok']) {
                return new SocialPublishResult(
                    ok: false,
                    error: $published['error'],
                    permanent: false,
                    ambiguous: true,
                    externalIds: ['container_id' => $containerId],
                );
            }
            $id = (string)(($published['data']['id'] ?? ''));

            return new SocialPublishResult(
                ok: true,
                externalId: $id,
                externalIds: ['container_id' => $containerId, 'threads_id' => $id],
            );
        } catch (Throwable $e) {
            return new SocialPublishResult(ok: false, error: $e->getMessage(), permanent: false, ambiguous: true);
        }
    }

    public function probe(array $outbox): ?SocialPublishResult
    {
        if ((string)($outbox['external_id'] ?? '') !== '') {
            return new SocialPublishResult(
                ok: true,
                externalId: (string)$outbox['external_id'],
                externalIds: is_array($outbox['external_ids'] ?? null) ? $outbox['external_ids'] : [],
            );
        }

        return null;
    }

    /** @param list<array<string,mixed>> $media */
    private function imageUrl(array $media): string
    {
        foreach ($media as $m) {
            $mediaId = (int)($m['media_attachment_id'] ?? 0);
            if ($mediaId > 0 && class_exists('MediaAttachmentsRepository', false)) {
                $att = MediaAttachmentsRepository::find($mediaId);
                if ($att !== null) {
                    $urls = MediaPublic::urlsForRow($att);
                    $url = (string)($urls['public_url'] ?? '');
                    if ($url !== '') {
                        $base = SocialConfig::publicBaseUrl();

                        return ($base !== '' && str_starts_with($url, '/')) ? $base . $url : $url;
                    }
                }
            }
        }

        return '';
    }

    /** @param list<array<string,mixed>> $media */
    private function videoUrl(array $media): string
    {
        foreach ($media as $m) {
            $assetId = (int)($m['asset_id'] ?? 0);
            if ($assetId > 0) {
                return SocialAssetStore::publicUrl($assetId);
            }
        }

        return '';
    }
}
