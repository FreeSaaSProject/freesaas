<?php
declare(strict_types=1);

/**
 * Whose memory a call works with. Repositories accept only this object, never a raw user id,
 * so a query without an owner cannot be written by accident. SUPERADMIN_ACCESS is not a bypass.
 */
final class MemScope
{
    private int $ownerId;

    private function __construct(int $ownerId)
    {
        if ($ownerId < 1) {
            throw new RuntimeException('Memory owner is required');
        }
        $this->ownerId = $ownerId;
    }

    /** Web, MCP and assistant calls: the authenticated user, never a request parameter. */
    public static function current(): self
    {
        return new self(Auth::userId());
    }

    /** Background jobs and lab scripts: one explicit owner per run, command line only. */
    public static function forJob(int $ownerId): self
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('MemScope::forJob is available from the command line only');
        }

        return new self($ownerId);
    }

    public function ownerId(): int
    {
        return $this->ownerId;
    }
}
