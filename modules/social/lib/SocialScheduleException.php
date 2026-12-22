<?php
declare(strict_types=1);

/**
 * Explicit "cannot move / cancel the schedule" error (delivery already started or finished).
 * UI shows the message; agent ops answer HTTP 409 with `code` = reason.
 */
final class SocialScheduleException extends RuntimeException
{
    public const IN_FLIGHT = 'in_flight';
    public const ALREADY_SENT = 'already_sent';

    public function __construct(string $message, private string $reason, private int $outboxId = 0)
    {
        parent::__construct($message);
    }

    public static function inFlight(int $outboxId): self
    {
        return new self(t('social.err.schedule_in_flight'), self::IN_FLIGHT, $outboxId);
    }

    public static function alreadySent(int $outboxId): self
    {
        return new self(t('social.err.schedule_already_sent'), self::ALREADY_SENT, $outboxId);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function outboxId(): int
    {
        return $this->outboxId;
    }
}
