<?php

namespace App\Services\Sync\Mappers;

interface RecordMapperInterface
{
    /**
     * Map a raw source record into a normalized target API payload.
     *
     * Expected return structure:
     * [
     *     'entity' => string,
     *     'external_key' => string,
     *     'payload' => array,
     *     'synced_at' => string (ISO-8601),
     * ]
     */
    public function map(string $entity, array $record): array;
}
