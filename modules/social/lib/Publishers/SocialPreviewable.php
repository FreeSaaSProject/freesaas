<?php
declare(strict_types=1);

/**
 * Optional capability of a SocialPublisher: show how a post will look in the channel, before it is
 * placed or queued. Implementations MUST be side-effect free (no outbox rows, no status/date writes,
 * no network calls to the channel) and MUST build what they show with the same composition code the
 * publisher uses in publish().
 *
 * Register a new driver's preview by letting its publisher implement this interface — nothing else.
 */
interface SocialPreviewable
{
    /**
     * @param array<string,mixed> $snapshot publisher snapshot: post (saved or unsaved candidate), channel, hashtags
     * @return array{
     *   mode:string,
     *   title:string,
     *   html:string,
     *   warnings:list<string>,
     *   facts:array<string,string>,
     *   plan?:array<string,mixed>
     * } mode `frame` = `html` is a full document shown in a sandboxed device frame;
     *   mode `inline` = `html` is a trusted fragment built by the driver (escape all user content)
     */
    public function preview(array $snapshot): array;
}
