<?php

namespace App\Services\Sync\Mappers;

use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Config-driven record transformer that converts raw source rows into the
 * normalized envelope expected by Target APIs:
 *   ['entity' => string, 'external_key' => string, 'payload' => array, 'synced_at' => iso8601]
 *
 * CUSTOMIZE:
 *   - For standard column renames, fallbacks, defaults, and type casts, edit
 *     `field_map` and `external_key` inside `config/sync.php`.
 *   - For complex custom transformations, implement `RecordMapperInterface`
 *     and register it via `'mapper_class' => YourMapper::class` on that entity.
 */
class ConfigRecordMapper implements RecordMapperInterface
{
    private const INTERNAL_KEYS = [
        '_sync_key',
        '_sync_source_table',
        '_sync_source_key',
    ];

    public function map(string $entity, array $record): array
    {
        $config = (array) data_get(config('sync.entities', []), $entity, []);

        $customMapperClass = $config['mapper_class'] ?? null;
        if (is_string($customMapperClass) && $customMapperClass !== '' && class_exists($customMapperClass)) {
            $customMapper = app($customMapperClass);
            if ($customMapper instanceof RecordMapperInterface) {
                return $customMapper->map($entity, $record);
            }
        }

        $externalKey = $this->resolveExternalKey($record, $config);
        $payload = $this->buildPayload($record, $config);

        return [
            'entity' => $entity,
            'external_key' => $externalKey,
            'payload' => $payload,
            'synced_at' => now()->toIso8601String(),
        ];
    }

    public function stripKeyPrefix(string $entity, string $externalKey): string
    {
        $prefix = trim((string) data_get(config('sync.entities', []), $entity.'.external_key.prefix', ''));
        $trimmed = trim($externalKey);

        if ($prefix !== '' && str_starts_with($trimmed, $prefix.':')) {
            return substr($trimmed, strlen($prefix) + 1);
        }

        return $trimmed;
    }

    private function resolveExternalKey(array $record, array $config): string
    {
        $keyConfig = (array) ($config['external_key'] ?? []);
        $candidates = (array) ($keyConfig['from'] ?? []);
        if ($candidates === []) {
            $sourceKey = (string) ($config['source_key'] ?? 'id');
            $candidates = [$sourceKey, '_sync_key', 'id'];
        } else {
            $candidates[] = '_sync_key';
        }

        $raw = $this->pick($record, $candidates);
        $value = trim((string) ($raw ?? ''));

        if ($value === '') {
            return '';
        }

        $prefix = trim((string) ($keyConfig['prefix'] ?? ''));

        return $this->applyPrefix($value, $prefix);
    }

    private function buildPayload(array $record, array $config): array
    {
        $passthrough = (bool) ($config['passthrough'] ?? false);
        $fieldMap = (array) ($config['field_map'] ?? []);

        $payload = [];

        if ($passthrough || $fieldMap === []) {
            $payload = Arr::except($record, self::INTERNAL_KEYS);
        } else {
            foreach ($fieldMap as $targetField => $rule) {
                if (is_string($rule)) {
                    $value = $this->pick($record, [$rule]);
                    if ($value !== null) {
                        $payload[$targetField] = $value;
                    }
                    continue;
                }

                if (!is_array($rule)) {
                    continue;
                }

                $from = (array) ($rule['from'] ?? [$targetField]);
                $raw = $this->pick($record, $from);
                $default = $rule['default'] ?? null;
                $cast = isset($rule['cast']) ? (string) $rule['cast'] : null;

                $value = $raw ?? $default;
                if ($value === null) {
                    continue;
                }

                $casted = $cast !== null ? $this->castValue($value, $cast) : $value;
                if ($casted !== null) {
                    $payload[$targetField] = $casted;
                }
            }
        }

        // Attach namespaced parent external keys (`_parent_keys`) so Target APIs
        // (and MockTargetService) can validate parent existence and return
        // `status: 'skipped'` (`skipped_target`) instead of crashing with FK errors.
        $parentRefs = (array) ($config['parent_refs'] ?? []);
        if ($parentRefs !== []) {
            $resolvedParents = [];
            foreach ($parentRefs as $parentEntity => $ref) {
                if (!is_array($ref)) {
                    continue;
                }

                $field = (string) ($ref['field'] ?? '');
                $prefix = trim((string) ($ref['prefix'] ?? ''));
                if ($field === '') {
                    continue;
                }

                $parentRaw = $this->pick($record, [$field]);
                if ($parentRaw !== null) {
                    $resolvedParents[$parentEntity] = $this->applyPrefix((string) $parentRaw, $prefix);
                }
            }

            if ($resolvedParents !== []) {
                $payload['_parent_keys'] = $resolvedParents;
            }
        }

        return $payload;
    }

    private function pick(array $record, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_string($key) || !array_key_exists($key, $record)) {
                continue;
            }

            $value = $record[$key];
            if ($value === null) {
                continue;
            }

            if (is_string($value) && trim($value) === '') {
                continue;
            }

            return $value;
        }

        return null;
    }

    private function applyPrefix(string $value, string $prefix): string
    {
        if ($prefix === '' || Str::contains($value, ':')) {
            return $value;
        }

        return $prefix.':'.$value;
    }

    private function castValue(mixed $value, string $cast): mixed
    {
        return match (Str::lower($cast)) {
            'int', 'integer' => is_numeric($value) ? (int) $value : null,
            'float', 'double', 'decimal' => is_numeric($value) ? round((float) $value, 2) : null,
            'string' => trim((string) $value),
            'bool', 'boolean' => $this->toBool($value),
            'date' => $this->normalizeDate($value, 'Y-m-d'),
            'datetime' => $this->normalizeDate($value, 'Y-m-d H:i:s'),
            default => $value,
        };
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $normalized = Str::lower(trim((string) $value));

        return !in_array($normalized, ['', '0', 'false', 'no', 'off', 'inactive'], true);
    }

    /**
     * Parse dates safely and turn legacy MySQL zero-dates ('0000-00-00')
     * into null so PostgreSQL/SQLite targets never reject invalid timestamps.
     */
    private function normalizeDate(mixed $value, string $format): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);
        if ($text === '' || $text === '0000-00-00' || $text === '0000-00-00 00:00:00') {
            return null;
        }

        try {
            return Carbon::parse($text)->format($format);
        } catch (\Throwable) {
            return null;
        }
    }
}
