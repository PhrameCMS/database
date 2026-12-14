<?php

declare(strict_types=1);

namespace PhrameCms\Database\Idempotency;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\IdentifierValidator;
use Psr\Clock\ClockInterface;
use Throwable;

final class DatabaseIdempotencyStore implements IdempotencyStoreInterface
{
    public const string DEFAULT_TABLE = IdempotencySchemaInstaller::DEFAULT_TABLE;

    public const int DEFAULT_TTL_SECONDS = 86400;

    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private const int MAX_PUT_ATTEMPTS = 3;

    private readonly ClockInterface $clock;

    /**
     * @throws DatabaseException
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        ?ClockInterface $clock = null,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private readonly string $tableName = self::DEFAULT_TABLE,
    ) {
        IdentifierValidator::assertValid($this->tableName, 'table');

        if ($this->ttlSeconds < 1) {
            throw new DatabaseException(sprintf(
                'Idempotency TTL must be a positive integer (seconds), got %d.',
                $this->ttlSeconds,
            ));
        }

        $this->clock = $clock ?? new SystemClock(new DateTimeZone('UTC'));
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    /**
     * @throws DatabaseException
     * @throws IdempotencyConflictException
     */
    public function get(string $actorId, string $operation, string $key, ?string $inputHash = null): ?OperationResult
    {
        $row = $this->findRow($actorId, $operation, $key, includeResult: true);

        if ($row === null) {
            return null;
        }

        $now = $this->clock->now();
        $expiresAt = self::parseUtcDateTime($row['expires_at'] ?? null);

        if ($expiresAt->getTimestamp() <= $now->getTimestamp()) {
            return null;
        }

        $storedInputHash = self::extractNullableString($row, 'input_hash');

        if ($inputHash !== null && ($storedInputHash === null || !hash_equals($storedInputHash, $inputHash))) {
            throw IdempotencyConflictException::forKey($operation, $key);
        }

        return self::decodeResult($row['result_json'] ?? null);
    }

    /**
     * @throws DatabaseException
     * @throws IdempotencyConflictException
     */
    public function put(
        string $actorId,
        string $operation,
        string $key,
        OperationResult $result,
        ?string $inputHash = null,
    ): void {
        $now = $this->clock->now();
        $nowFormatted = self::formatUtcDateTime($now);
        $expiresAtFormatted = self::formatUtcDateTime($now->setTimestamp($now->getTimestamp() + $this->ttlSeconds));
        $resultJson = self::encodeResult($result);

        $payload = [
            'input_hash' => $inputHash,
            'result_json' => $resultJson,
            'created_at' => $nowFormatted,
            'expires_at' => $expiresAtFormatted,
        ];

        for ($attempt = 0; $attempt < self::MAX_PUT_ATTEMPTS; $attempt++) {
            $existing = $this->findRow($actorId, $operation, $key, includeResult: false);

            if ($existing !== null) {
                if ($this->handleExistingRow($actorId, $operation, $key, $existing, $inputHash, $now, $nowFormatted, $payload)) {
                    return;
                }

                continue;
            }

            try {
                $this->insertRow($actorId, $operation, $key, $payload);

                return;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === self::MAX_PUT_ATTEMPTS - 1) {
                    throw $e;
                }
            }
        }

        throw new DatabaseException(sprintf(
            'Unable to store idempotency record for operation "%s" and key "%s" after %d attempts due to concurrent modifications.',
            $operation,
            $key,
            self::MAX_PUT_ATTEMPTS,
        ));
    }

    /**
     * Deletes all expired idempotency records as of the current clock time (or an explicit cutoff)
     * and returns the number of deleted rows.
     *
     * @throws DatabaseException
     */
    public function pruneExpired(?DateTimeImmutable $before = null): int
    {
        $cutoff = self::formatUtcDateTime($before ?? $this->clock->now());

        return $this->connection->query()
            ->table($this->tableName)
            ->where('expires_at', '<=', $cutoff)
            ->delete();
    }

    /**
     * @return array<string, mixed>|null
     * @throws DatabaseException
     */
    private function findRow(string $actorId, string $operation, string $key, bool $includeResult): ?array
    {
        $query = $this->connection->query()->table($this->tableName);

        if ($includeResult) {
            $query->select('input_hash', 'result_json', 'expires_at');
        } else {
            $query->select('input_hash', 'expires_at');
        }

        return $query
            ->where('actor_id', '=', $actorId)
            ->andWhere('operation', '=', $operation)
            ->andWhere('idempotency_key', '=', $key)
            ->first();
    }

    /**
     * @param array<string, mixed> $existing
     * @param array{input_hash: ?string, result_json: string, created_at: string, expires_at: string} $payload
     * @throws DatabaseException
     * @throws IdempotencyConflictException
     */
    private function handleExistingRow(
        string $actorId,
        string $operation,
        string $key,
        array $existing,
        ?string $inputHash,
        DateTimeImmutable $now,
        string $nowFormatted,
        array $payload,
    ): bool {
        $expiresAt = self::parseUtcDateTime($existing['expires_at'] ?? null);

        if ($expiresAt->getTimestamp() <= $now->getTimestamp()) {
            $updated = $this->connection->query()
                ->table($this->tableName)
                ->where('actor_id', '=', $actorId)
                ->andWhere('operation', '=', $operation)
                ->andWhere('idempotency_key', '=', $key)
                ->andWhere('expires_at', '<=', $nowFormatted)
                ->update($payload);

            return $updated > 0;
        }

        $storedInputHash = self::extractNullableString($existing, 'input_hash');

        if ($storedInputHash !== null || $inputHash !== null) {
            if ($storedInputHash === null || $inputHash === null || !hash_equals($storedInputHash, $inputHash)) {
                throw IdempotencyConflictException::forKey($operation, $key);
            }

            return true;
        }

        $updated = $this->connection->query()
            ->table($this->tableName)
            ->where('actor_id', '=', $actorId)
            ->andWhere('operation', '=', $operation)
            ->andWhere('idempotency_key', '=', $key)
            ->andWhere('input_hash', 'IS NULL')
            ->update($payload);

        if ($updated > 0) {
            return true;
        }

        // MySQL/MariaDB reports 0 affected rows when column values are unchanged;
        // verify whether the hashless row still exists before retrying.
        $afterUpdate = $this->findRow($actorId, $operation, $key, includeResult: false);

        return $afterUpdate !== null && self::extractNullableString($afterUpdate, 'input_hash') === null;
    }

    /**
     * @param array{input_hash: ?string, result_json: string, created_at: string, expires_at: string} $payload
     * @throws DatabaseException
     */
    private function insertRow(string $actorId, string $operation, string $key, array $payload): void
    {
        $insert = fn(): int => $this->connection->query()
            ->table($this->tableName)
            ->insert([
                'actor_id' => $actorId,
                'operation' => $operation,
                'idempotency_key' => $key,
                ...$payload,
            ]);

        if ($this->connection->inTransaction()) {
            $this->connection->transactional($insert);

            return;
        }

        $insert();
    }

    private static function formatUtcDateTime(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone('UTC'))->format(self::DATETIME_FORMAT);
    }

    /**
     * @throws DatabaseException
     */
    private static function parseUtcDateTime(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            throw new DatabaseException(sprintf(
                'Stored idempotency expires_at value must be a non-empty string, got "%s".',
                get_debug_type($value),
            ));
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            throw new DatabaseException(
                sprintf('Stored idempotency expires_at value "%s" is not a valid timestamp.', $value),
                previous: $e,
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @throws DatabaseException
     */
    private static function extractNullableString(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        if ($value === null || is_string($value)) {
            return $value;
        }

        throw new DatabaseException(sprintf(
            'Stored idempotency "%s" column must be string or null, got "%s".',
            $column,
            get_debug_type($value),
        ));
    }

    /**
     * @throws DatabaseException
     */
    private static function encodeResult(OperationResult $result): string
    {
        try {
            return json_encode(
                [
                    'data' => $result->data,
                    'dry_run' => $result->dryRun,
                    'diff' => $result->diff,
                    'target' => $result->target,
                    'before_hash' => $result->beforeHash,
                    'after_hash' => $result->afterHash,
                    'meta' => $result->meta,
                ],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new DatabaseException('Failed to encode OperationResult for idempotency storage.', previous: $e);
        }
    }

    /**
     * @throws DatabaseException
     */
    private static function decodeResult(mixed $raw): OperationResult
    {
        if (!is_string($raw)) {
            throw new DatabaseException(sprintf(
                'Stored idempotency result_json value must be a string, got "%s".',
                get_debug_type($raw),
            ));
        }

        try {
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DatabaseException('Stored idempotency result_json payload is not valid JSON.', previous: $e);
        }

        if (!is_array($decoded)) {
            throw new DatabaseException('Stored idempotency result_json payload must decode to a JSON object.');
        }

        $data = $decoded['data'] ?? null;
        if (!is_array($data)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "data" field.');
        }

        $dryRun = $decoded['dry_run'] ?? null;
        if (!is_bool($dryRun)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "dry_run" field.');
        }

        $diff = $decoded['diff'] ?? null;
        if ($diff !== null && !is_array($diff)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "diff" field.');
        }

        $target = $decoded['target'] ?? null;
        if ($target !== null && !is_string($target)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "target" field.');
        }

        $beforeHash = $decoded['before_hash'] ?? null;
        if ($beforeHash !== null && !is_string($beforeHash)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "before_hash" field.');
        }

        $afterHash = $decoded['after_hash'] ?? null;
        if ($afterHash !== null && !is_string($afterHash)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "after_hash" field.');
        }

        $rawMeta = $decoded['meta'] ?? [];
        if (!is_array($rawMeta)) {
            throw new DatabaseException('Stored idempotency result payload has invalid "meta" field.');
        }

        /** @var array<string, mixed> $meta */
        $meta = [];
        foreach ($rawMeta as $metaKey => $metaValue) {
            if (!is_string($metaKey)) {
                throw new DatabaseException('Stored idempotency result payload has non-string key in "meta" field.');
            }

            $meta[$metaKey] = $metaValue;
        }

        return new OperationResult(
            data: $data,
            dryRun: $dryRun,
            diff: $diff,
            target: $target,
            beforeHash: $beforeHash,
            afterHash: $afterHash,
            meta: $meta,
        );
    }
}
