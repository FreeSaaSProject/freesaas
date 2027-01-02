<?php
declare(strict_types=1);

/**
 * A configuration plugin that can push FreeSaaS changes back to 1C.
 * Accounting plugins stay read-only and do not implement this interface.
 */
interface OnecWritable
{
    /**
     * Dentistry (and similar) write through a separate HTTP publication, not OData.
     * The connection form then asks for clinic id, HTTP base and the API key.
     */
    public function usesHttpApi(): bool;

    /**
     * @param array<string,mixed> $conn public connection (no password / token in the row; the hub opens secrets)
     * @param array<string,mixed> $payload
     * @return array{ok:bool,ext_id:string,error:string}
     */
    public function push(array $conn, OnecWriteTransport $io, string $entity, int $localId, string $op, array $payload): array;
}
