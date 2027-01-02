<?php
declare(strict_types=1);

/**
 * Read access to a 1C database. Writes live on {@see OnecWriteTransport} and stay off until a connection
 * turns push on.
 *
 * Errors are CODES (`http_401`, `blocked_target`, `bad_json`, …) — never a message that may quote a value.
 */
interface OnecTransport
{
    /** @return array{ok:bool,sets:list<string>,error:string} entity set names from `$metadata` */
    public function entitySets(): array;

    /**
     * One page of one entity set.
     *
     * @param array{
     *   set:string,
     *   select:list<string>,
     *   key:string,
     *   cursor_field:string,
     *   after:string,
     *   top:int,
     *   skip:int
     * } $q `after`: 1C datetime literal `YYYY-MM-DDTHH:MM:SS` or '' (no lower bound); with a cursor field the order
     *   is (cursor_field, key), otherwise (key)
     * @return array{ok:bool,rows:list<array<string,mixed>>,error:string}
     */
    public function fetch(array $q): array;
}
