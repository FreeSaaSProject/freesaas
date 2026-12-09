<?php
declare(strict_types=1);

final class SocialPublishResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $externalId = '',
        public readonly string $externalUrl = '',
        /** @var array<string,mixed> */
        public readonly array $externalIds = [],
        public readonly string $error = '',
        public readonly bool $permanent = false,
        public readonly bool $ambiguous = false,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'external_id' => $this->externalId,
            'external_url' => $this->externalUrl,
            'external_ids' => $this->externalIds,
            'error' => $this->error,
            'permanent' => $this->permanent,
            'ambiguous' => $this->ambiguous,
        ];
    }
}
