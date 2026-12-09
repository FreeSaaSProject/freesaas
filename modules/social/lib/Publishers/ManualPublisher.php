<?php
declare(strict_types=1);

final class ManualPublisher implements SocialPublisher
{
    public function driverId(): string
    {
        return 'manual';
    }

    public function supportedFormats(): array
    {
        return SocialPostsRepository::FORMATS;
    }

    public function validate(array $post, array $channel, array $media): void
    {
        // Always valid — human places content.
    }

    public function publish(array $outbox, array $snapshot): SocialPublishResult
    {
        // Cron skips auto-send; operator marks posted via UI/API.
        return new SocialPublishResult(
            ok: false,
            error: 'manual channel — mark as posted in UI',
            permanent: false,
        );
    }

    public function probe(array $outbox): ?SocialPublishResult
    {
        return null;
    }
}
