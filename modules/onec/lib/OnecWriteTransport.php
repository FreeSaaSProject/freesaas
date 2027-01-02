<?php
declare(strict_types=1);

/**
 * Optional write surface of a 1C connection. Pull stays on OnecTransport (GET).
 * Errors are codes, never a quoted record value.
 */
interface OnecWriteTransport
{
    /**
     * @param array<string,mixed> $fields
     * @return array{ok:bool,id:string,error:string}
     */
    public function odataCreate(string $set, array $fields): array;

    /**
     * @param array<string,mixed> $fields
     * @return array{ok:bool,id:string,error:string}
     */
    public function odataPatch(string $set, string $id, array $fields): array;

    /** @return array{ok:bool,id:string,error:string} */
    public function odataDelete(string $set, string $id): array;

    /**
     * HTTP service of the publication (`/hs/api/v1/...`). `$path` is relative to the HTTP base.
     *
     * @param list<string> $headers
     * @return array{ok:bool,http:int,body:string,error:string}
     */
    public function http(string $method, string $path, array $headers, string $body): array;
}
