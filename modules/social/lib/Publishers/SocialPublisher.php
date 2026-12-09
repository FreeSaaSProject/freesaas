<?php
declare(strict_types=1);

interface SocialPublisher
{
    public function driverId(): string;

    /**
     * @return list<string> supported post formats
     */
    public function supportedFormats(): array;

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $channel
     * @param list<array<string,mixed>> $media
     */
    public function validate(array $post, array $channel, array $media): void;

    /**
     * @param array<string,mixed> $outbox
     * @param array<string,mixed> $snapshot
     */
    public function publish(array $outbox, array $snapshot): SocialPublishResult;

    /**
     * Probe external status when previous attempt was ambiguous.
     *
     * @param array<string,mixed> $outbox
     */
    public function probe(array $outbox): ?SocialPublishResult;
}
