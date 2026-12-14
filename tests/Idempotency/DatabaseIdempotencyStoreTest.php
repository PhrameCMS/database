<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Idempotency;

use Closure;
use DateTimeImmutable;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Idempotency\DatabaseIdempotencyStore;
use PhrameCms\Database\Idempotency\IdempotencySchemaInstaller;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class DatabaseIdempotencyStoreTest extends TestCase
{
    public function testConstructorDefaultsAndValidation(): void
    {
        $connection = new InMemoryConnection();
        $store = new DatabaseIdempotencyStore($connection);

        self::assertSame(DatabaseIdempotencyStore::DEFAULT_TABLE, $store->tableName());
        self::assertSame(DatabaseIdempotencyStore::DEFAULT_TTL_SECONDS, $store->ttlSeconds());

        $custom = new DatabaseIdempotencyStore($connection, ttlSeconds: 120, tableName: 'custom_idem');
        self::assertSame('custom_idem', $custom->tableName());
        self::assertSame(120, $custom->ttlSeconds());

        try {
            new DatabaseIdempotencyStore($connection, tableName: 'invalid;table');
            self::fail('Expected SchemaException for invalid table name.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        foreach ([0, -1, -60] as $invalidTtl) {
            try {
                new DatabaseIdempotencyStore($connection, ttlSeconds: $invalidTtl);
                self::fail(sprintf('Expected DatabaseException for TTL %d.', $invalidTtl));
            } catch (DatabaseException $e) {
                self::assertStringContainsString((string) $invalidTtl, $e->getMessage());
            }
        }
    }

    public function testCrossInstanceReplayAndFullOperationResultRoundTrip(): void
    {
        $connection = new InMemoryConnection();
        (new IdempotencySchemaInstaller($connection))->install();

        $clock = $this->createClock('2026-05-01 12:00:00+00:00');
        $writer = new DatabaseIdempotencyStore($connection, $clock, ttlSeconds: 3600);
        $reader = new DatabaseIdempotencyStore($connection, $clock, ttlSeconds: 3600);

        $expected = new OperationResult(
            data: [
                'id' => 'ent-42',
                'title' => 'Héllo / PhrameCMS',
                'count' => 7,
                'ratio' => 1.0,
                'active' => true,
                'nullable' => null,
                'tags' => ['cms', 'ai'],
                'nested' => ['a' => 1, 'b' => [2.5, false]],
            ],
            dryRun: true,
            diff: [
                'created' => [['path' => 'title', 'value' => 'Héllo / PhrameCMS']],
                'removed' => [],
            ],
            target: 'entity:article:ent-42',
            beforeHash: 'sha256:before',
            afterHash: 'sha256:after',
            meta: ['source' => 'mcp', 'attempt' => 1],
        );

        $hash = hash('sha256', '{"title":"Héllo"}');
        $writer->put('actor:1', 'entity.create', 'req-1', $expected, $hash);

        $replayed = $reader->get('actor:1', 'entity.create', 'req-1', $hash);
        self::assertNotNull($replayed);
        self::assertSame($expected->data, $replayed->data);
        self::assertSame(1.0, $replayed->data['ratio']);
        self::assertSame($expected->dryRun, $replayed->dryRun);
        self::assertSame($expected->diff, $replayed->diff);
        self::assertSame($expected->target, $replayed->target);
        self::assertSame($expected->beforeHash, $replayed->beforeHash);
        self::assertSame($expected->afterHash, $replayed->afterHash);
        self::assertSame($expected->meta, $replayed->meta);

        // Minimal OperationResult with nullable fields left null also round-trips cleanly.
        $minimal = new OperationResult(data: ['ok' => true]);
        $writer->put('actor:1', 'entity.create', 'req-minimal', $minimal, 'hash-minimal');
        $replayedMinimal = $reader->get('actor:1', 'entity.create', 'req-minimal', 'hash-minimal');

        self::assertNotNull($replayedMinimal);
        self::assertSame(['ok' => true], $replayedMinimal->data);
        self::assertFalse($replayedMinimal->dryRun);
        self::assertNull($replayedMinimal->diff);
        self::assertNull($replayedMinimal->target);
        self::assertNull($replayedMinimal->beforeHash);
        self::assertNull($replayedMinimal->afterHash);
        self::assertSame([], $replayedMinimal->meta);

        // Missing key returns null.
        self::assertNull($reader->get('actor:1', 'entity.create', 'missing-key', $hash));
    }

    public function testActorAndOperationBoundariesAreStrictlyIsolated(): void
    {
        $connection = new InMemoryConnection();
        (new IdempotencySchemaInstaller($connection))->install();

        $store = new DatabaseIdempotencyStore($connection, $this->createClock('2026-05-01 12:00:00+00:00'));

        $r1 = new OperationResult(data: ['who' => 'actor-1-create']);
        $r2 = new OperationResult(data: ['who' => 'actor-2-create']);
        $r3 = new OperationResult(data: ['who' => 'actor-1-update']);

        $store->put('actor:1', 'entity.create', 'shared-key', $r1, 'hash-1');
        $store->put('actor:2', 'entity.create', 'shared-key', $r2, 'hash-2');
        $store->put('actor:1', 'entity.update', 'shared-key', $r3, 'hash-3');

        self::assertSame(['who' => 'actor-1-create'], $store->get('actor:1', 'entity.create', 'shared-key', 'hash-1')?->data);
        self::assertSame(['who' => 'actor-2-create'], $store->get('actor:2', 'entity.create', 'shared-key', 'hash-2')?->data);
        self::assertSame(['who' => 'actor-1-update'], $store->get('actor:1', 'entity.update', 'shared-key', 'hash-3')?->data);
        self::assertNull($store->get('actor:2', 'entity.update', 'shared-key', 'hash-1'));
    }

    public function testInputHashMismatchAndNullHashContractEnforcement(): void
    {
        $connection = new InMemoryConnection();
        (new IdempotencySchemaInstaller($connection))->install();

        $store = new DatabaseIdempotencyStore($connection, $this->createClock('2026-05-01 12:00:00+00:00'));

        $original = new OperationResult(data: ['version' => 1]);
        $store->put('actor:1', 'config.set', 'k-hashed', $original, 'hash-a');

        // get() with null inputHash succeeds on hashed entry
        self::assertSame(['version' => 1], $store->get('actor:1', 'config.set', 'k-hashed')?->data);

        // get() with mismatched inputHash throws IdempotencyConflictException
        try {
            $store->get('actor:1', 'config.set', 'k-hashed', 'hash-b');
            self::fail('Expected IdempotencyConflictException on get() hash mismatch.');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('config.set', $e->operation());
            self::assertSame('k-hashed', $e->idempotencyKey());
        }

        // put() with same inputHash is an idempotent no-op (does NOT overwrite original result)
        $store->put('actor:1', 'config.set', 'k-hashed', new OperationResult(data: ['version' => 99]), 'hash-a');
        self::assertSame(['version' => 1], $store->get('actor:1', 'config.set', 'k-hashed', 'hash-a')?->data);

        // put() with different inputHash rejects without overwriting
        try {
            $store->put('actor:1', 'config.set', 'k-hashed', new OperationResult(data: ['version' => 2]), 'hash-b');
            self::fail('Expected IdempotencyConflictException on put() hash mismatch.');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('config.set', $e->operation());
            self::assertSame('k-hashed', $e->idempotencyKey());
        }
        $afterMismatch = $store->get('actor:1', 'config.set', 'k-hashed', 'hash-a');
        self::assertSame(['version' => 1], $afterMismatch->data);

        // put() with null inputHash against hashed entry rejects without overwriting
        try {
            $store->put('actor:1', 'config.set', 'k-hashed', new OperationResult(data: ['version' => 3]), null);
            self::fail('Expected IdempotencyConflictException when putting null hash over hashed entry.');
        } catch (IdempotencyConflictException) {
            $this->addToAssertionCount(1);
        }
        $afterNullReject = $store->get('actor:1', 'config.set', 'k-hashed', 'hash-a');
        self::assertSame(['version' => 1], $afterNullReject->data);

        // Hashless entry (inputHash: null): get() with non-null hash or put() with non-null hash rejects
        $store->put('actor:1', 'config.set', 'k-unhashed', new OperationResult(data: ['v' => 1]), null);
        self::assertSame(['v' => 1], $store->get('actor:1', 'config.set', 'k-unhashed', null)?->data);

        try {
            $store->get('actor:1', 'config.set', 'k-unhashed', 'hash-a');
            self::fail('Expected IdempotencyConflictException on get() with hash against hashless entry.');
        } catch (IdempotencyConflictException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->put('actor:1', 'config.set', 'k-unhashed', new OperationResult(data: ['v' => 2]), 'hash-a');
            self::fail('Expected IdempotencyConflictException on put() with hash against hashless entry.');
        } catch (IdempotencyConflictException) {
            $this->addToAssertionCount(1);
        }

        // Both sides null: updates existing hashless entry (matches InMemoryIdempotencyStore)
        $store->put('actor:1', 'config.set', 'k-unhashed', new OperationResult(data: ['v' => 2]), null);
        self::assertSame(['v' => 2], $store->get('actor:1', 'config.set', 'k-unhashed', null)?->data);
    }

    public function testTtlExpirationReuseAfterExpiryAndUtcNormalization(): void
    {
        $connection = new InMemoryConnection();
        (new IdempotencySchemaInstaller($connection))->install();

        // Use non-UTC timezone (+03:00) to verify UTC storage normalization.
        $clock = $this->createClock('2026-08-20 15:00:00+03:00');
        $store = new DatabaseIdempotencyStore($connection, $clock, ttlSeconds: 60);

        $store->put('actor:1', 'config.set', 'ttl-key', new OperationResult(data: ['gen' => 1]), 'hash-1');

        $row = $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->first();
        self::assertNotNull($row);
        self::assertSame('2026-08-20 12:00:00', $row['created_at']);
        self::assertSame('2026-08-20 12:01:00', $row['expires_at']);

        // 59 seconds later: still valid
        $clock->setNow('2026-08-20 15:00:59+03:00');
        self::assertSame(['gen' => 1], $store->get('actor:1', 'config.set', 'ttl-key', 'hash-1')?->data);

        // Exactly 60 seconds later (expires_at <= now): expired -> ignored on get(), even with different hash
        $clock->setNow('2026-08-20 15:01:00+03:00');
        self::assertNull($store->get('actor:1', 'config.set', 'ttl-key', 'hash-1'));
        self::assertNull($store->get('actor:1', 'config.set', 'ttl-key', 'hash-different'));

        // Re-using the expired key with a different input_hash safely replaces the row
        $store->put('actor:1', 'config.set', 'ttl-key', new OperationResult(data: ['gen' => 2]), 'hash-2');
        self::assertSame(['gen' => 2], $store->get('actor:1', 'config.set', 'ttl-key', 'hash-2')?->data);

        $updatedRow = $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->first();
        self::assertNotNull($updatedRow);
        self::assertSame('2026-08-20 12:01:00', $updatedRow['created_at']);
        self::assertSame('2026-08-20 12:02:00', $updatedRow['expires_at']);
        self::assertSame('hash-2', $updatedRow['input_hash']);
    }

    public function testPruneExpiredDeletesOnlyExpiredRecordsAndSupportsExplicitCutoff(): void
    {
        $connection = new InMemoryConnection();
        (new IdempotencySchemaInstaller($connection))->install();

        $clock = $this->createClock('2026-05-01 10:00:00+00:00');
        $store = new DatabaseIdempotencyStore($connection, $clock, ttlSeconds: 60);

        $store->put('actor:1', 'op.a', 'k1', new OperationResult(data: ['k' => 1]), 'h1');

        $clock->setNow('2026-05-01 10:00:30+00:00');
        $store->put('actor:1', 'op.a', 'k2', new OperationResult(data: ['k' => 2]), 'h2');

        $clock->setNow('2026-05-01 10:01:00+00:00');
        $store->put('actor:1', 'op.a', 'k3', new OperationResult(data: ['k' => 3]), 'h3');

        // At 10:01:00, only k1 (expires 10:01:00) is expired.
        self::assertSame(1, $store->pruneExpired());
        self::assertSame(0, $store->pruneExpired());
        self::assertSame(2, $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->count());
        self::assertNull($store->get('actor:1', 'op.a', 'k1', 'h1'));
        self::assertSame(['k' => 2], $store->get('actor:1', 'op.a', 'k2', 'h2')?->data);
        self::assertSame(['k' => 3], $store->get('actor:1', 'op.a', 'k3', 'h3')?->data);

        // Explicit non-UTC cutoff at 12:01:30+02:00 (= 10:01:30 UTC) prunes k2 (expires 10:01:30) and leaves k3 (10:02:00).
        $pruned = $store->pruneExpired(new DateTimeImmutable('2026-05-01 12:01:30+02:00'));
        self::assertSame(1, $pruned);
        self::assertSame(1, $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->count());
        $remaining = $store->get('actor:1', 'op.a', 'k3', 'h3');
        self::assertSame(['k' => 3], $remaining->data);
    }

    public function testConcurrentDuplicateInsertHandledGracefullyForMatchingAndMismatchedHashesAndInsideTransaction(): void
    {
        $inner = new InMemoryConnection();
        (new IdempotencySchemaInstaller($inner))->install();
        $clock = $this->createClock('2026-05-01 10:00:00+00:00');

        // Case 1: Concurrent writer inserts the SAME hash between SELECT and INSERT
        $raceInjected = false;
        $racingConn = $this->createRacingConnection($inner, onInsert: static function () use ($inner, &$raceInjected): void {
            if ($raceInjected) {
                return;
            }
            $raceInjected = true;
            $inner->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
                'actor_id' => 'actor:1',
                'operation' => 'config.set',
                'idempotency_key' => 'race-same',
                'input_hash' => 'hash-same',
                'result_json' => '{"data":{"winner":"first"},"dry_run":false,"diff":null,"target":null,"before_hash":null,"after_hash":null,"meta":[]}',
                'created_at' => '2026-05-01 10:00:00',
                'expires_at' => '2026-05-01 11:00:00',
            ]);
        });

        $store = new DatabaseIdempotencyStore($racingConn, $clock, ttlSeconds: 3600);
        $store->put('actor:1', 'config.set', 'race-same', new OperationResult(data: ['winner' => 'second']), 'hash-same');

        self::assertTrue($raceInjected);
        self::assertSame(['winner' => 'first'], $store->get('actor:1', 'config.set', 'race-same', 'hash-same')?->data);

        // Case 2: Concurrent writer inserts a DIFFERENT hash inside an active transaction -> savepoint protects outer tx & throws conflict
        $mismatchInjected = false;
        $mismatchConn = $this->createRacingConnection($inner, onInsert: static function () use ($inner, &$mismatchInjected): void {
            if ($mismatchInjected) {
                return;
            }
            $mismatchInjected = true;
            $inner->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
                'actor_id' => 'actor:1',
                'operation' => 'config.set',
                'idempotency_key' => 'race-diff',
                'input_hash' => 'hash-winner',
                'result_json' => '{"data":{"winner":"first"},"dry_run":false,"diff":null,"target":null,"before_hash":null,"after_hash":null,"meta":[]}',
                'created_at' => '2026-05-01 10:00:00',
                'expires_at' => '2026-05-01 11:00:00',
            ]);
        });

        $txStore = new DatabaseIdempotencyStore($mismatchConn, $clock, ttlSeconds: 3600);
        $mismatchConn->transactional(static function () use ($txStore): void {
            // Also verify normal insert works inside an active transaction
            $txStore->put('actor:1', 'config.set', 'tx-normal', new OperationResult(data: ['tx' => true]), 'hash-tx');

            try {
                $txStore->put('actor:1', 'config.set', 'race-diff', new OperationResult(data: ['winner' => 'second']), 'hash-loser');
                self::fail('Expected IdempotencyConflictException on concurrent mismatched hash.');
            } catch (IdempotencyConflictException $e) {
                self::assertSame('config.set', $e->operation());
                self::assertSame('race-diff', $e->idempotencyKey());
            }
        });

        self::assertSame(['tx' => true], $store->get('actor:1', 'config.set', 'tx-normal', 'hash-tx')?->data);

        // Case 3: Expired row deleted concurrently right before conditional UPDATE -> retries and inserts cleanly
        $inner->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
            'actor_id' => 'actor:1',
            'operation' => 'config.set',
            'idempotency_key' => 'race-expired-pruned',
            'input_hash' => 'hash-old',
            'result_json' => '{"data":{"old":true},"dry_run":false}',
            'created_at' => '2026-05-01 08:00:00',
            'expires_at' => '2026-05-01 09:00:00',
        ]);

        $prunedBeforeUpdate = false;
        $pruneRaceConn = $this->createRacingConnection($inner, onUpdate: static function () use ($inner, &$prunedBeforeUpdate): void {
            if ($prunedBeforeUpdate) {
                return;
            }
            $prunedBeforeUpdate = true;
            $inner->query()
                ->table(DatabaseIdempotencyStore::DEFAULT_TABLE)
                ->where('idempotency_key', '=', 'race-expired-pruned')
                ->delete();
        });

        $pruneRaceStore = new DatabaseIdempotencyStore($pruneRaceConn, $clock, ttlSeconds: 3600);
        $pruneRaceStore->put('actor:1', 'config.set', 'race-expired-pruned', new OperationResult(data: ['fresh' => true]), 'hash-new');
        self::assertTrue($prunedBeforeUpdate);
        self::assertSame(['fresh' => true], $store->get('actor:1', 'config.set', 'race-expired-pruned', 'hash-new')?->data);

        // Case 4: Persistent UniqueConstraintViolationException across all attempts is rethrown
        $alwaysFailConn = $this->createRacingConnection($inner, onInsert: static function (): void {
            throw new UniqueConstraintViolationException('Simulated persistent unique constraint conflict.');
        });
        $alwaysFailStore = new DatabaseIdempotencyStore($alwaysFailConn, $clock, ttlSeconds: 3600);

        try {
            $alwaysFailStore->put('actor:1', 'config.set', 'never-inserted', new OperationResult(data: []), 'hash-x');
            self::fail('Expected UniqueConstraintViolationException after exhausting insert retries.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // Case 5: Exhausting conditional UPDATE retries on an expired row throws DatabaseException instead of silent return
        $inner->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
            'actor_id' => 'actor:1',
            'operation' => 'config.set',
            'idempotency_key' => 'race-exhausted',
            'input_hash' => 'hash-old',
            'result_json' => '{"data":{"old":true},"dry_run":false}',
            'created_at' => '2026-05-01 08:00:00',
            'expires_at' => '2026-05-01 09:00:00',
        ]);

        $zeroUpdateConn = $this->createRacingConnection($inner, updateReturnOverride: 0);
        $zeroUpdateStore = new DatabaseIdempotencyStore($zeroUpdateConn, $clock, ttlSeconds: 3600);

        try {
            $zeroUpdateStore->put('actor:1', 'config.set', 'race-exhausted', new OperationResult(data: ['new' => true]), 'hash-new');
            self::fail('Expected DatabaseException when conditional UPDATE retries are exhausted.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('after 3 attempts', $e->getMessage());
        }

        // Case 6: MySQL/MariaDB 0-affected-row no-op UPDATE for identical hashless put() succeeds cleanly
        $inner->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
            'actor_id' => 'actor:1',
            'operation' => 'config.set',
            'idempotency_key' => 'hashless-noop',
            'input_hash' => null,
            'result_json' => '{"data":{"same":true},"dry_run":false,"diff":null,"target":null,"before_hash":null,"after_hash":null,"meta":[]}',
            'created_at' => '2026-05-01 10:00:00',
            'expires_at' => '2026-05-01 11:00:00',
        ]);

        $zeroUpdateStore->put('actor:1', 'config.set', 'hashless-noop', new OperationResult(data: ['same' => true]), null);
        self::assertSame(['same' => true], $store->get('actor:1', 'config.set', 'hashless-noop', null)?->data);
    }

    public function testCorruptPayloadAndUnencodableResultThrowDatabaseException(): void
    {
        $connection = new InMemoryConnection();
        (new IdempotencySchemaInstaller($connection))->install();
        $clock = $this->createClock('2026-05-01 10:00:00+00:00');
        $store = new DatabaseIdempotencyStore($connection, $clock);

        // Unencodable OperationResult (INF)
        try {
            $store->put('actor:1', 'op', 'bad-encode', new OperationResult(data: ['x' => INF]), 'h');
            self::fail('Expected DatabaseException for non-JSON-encodable OperationResult.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('Failed to encode OperationResult', $e->getMessage());
        }

        $corruptCases = [
            'bad-json' => '{not-valid-json',
            'non-object' => '"just-a-string"',
            'bad-data' => '{"data":"nope","dry_run":false}',
            'bad-dry-run' => '{"data":{},"dry_run":"yes"}',
            'bad-diff' => '{"data":{},"dry_run":false,"diff":"nope"}',
            'bad-target' => '{"data":{},"dry_run":false,"target":123}',
            'bad-before-hash' => '{"data":{},"dry_run":false,"before_hash":123}',
            'bad-after-hash' => '{"data":{},"dry_run":false,"after_hash":123}',
            'bad-meta' => '{"data":{},"dry_run":false,"meta":"nope"}',
            'bad-meta-keys' => '{"data":{},"dry_run":false,"meta":["indexed"]}',
        ];

        foreach ($corruptCases as $key => $payload) {
            $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
                'actor_id' => 'actor:1',
                'operation' => 'op',
                'idempotency_key' => $key,
                'input_hash' => 'h',
                'result_json' => $payload,
                'created_at' => '2026-05-01 10:00:00',
                'expires_at' => '2026-05-01 11:00:00',
            ]);

            try {
                $store->get('actor:1', 'op', $key, 'h');
                self::fail(sprintf('Expected DatabaseException for corrupt case "%s".', $key));
            } catch (DatabaseException) {
                $this->addToAssertionCount(1);
            }
        }

        // Invalid expires_at
        $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
            'actor_id' => 'actor:1',
            'operation' => 'op',
            'idempotency_key' => 'bad-expires',
            'input_hash' => 'h',
            'result_json' => '{"data":{},"dry_run":false}',
            'created_at' => '2026-05-01 10:00:00',
            'expires_at' => 'not-a-timestamp',
        ]);

        try {
            $store->get('actor:1', 'op', 'bad-expires', 'h');
            self::fail('Expected DatabaseException for invalid expires_at timestamp.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('expires_at', $e->getMessage());
        }

        $connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->insert([
            'actor_id' => 'actor:1',
            'operation' => 'op',
            'idempotency_key' => 'empty-expires',
            'input_hash' => 'h',
            'result_json' => '{"data":{},"dry_run":false}',
            'created_at' => '2026-05-01 10:00:00',
            'expires_at' => '',
        ]);

        try {
            $store->get('actor:1', 'op', 'empty-expires', 'h');
            self::fail('Expected DatabaseException for empty expires_at timestamp.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('expires_at', $e->getMessage());
        }
    }

    public function testSqlitePersistenceAcrossSeparateConnectionsAndKernelBoots(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $dbPath = sys_get_temp_dir() . '/phrame-idempotency-' . bin2hex(random_bytes(8)) . '.sqlite';
        $dsn = 'sqlite:///' . $dbPath;

        try {
            $clock = $this->createClock('2026-06-01 08:00:00+00:00');
            /** @var \ArrayObject<int, int> $executions */
            $executions = new \ArrayObject([0]);

            $bootKernel = static function () use ($dsn, $clock, $executions): Kernel {
                $appModule = new class ($clock, $executions) implements ModuleInterface {
                    /**
                     * @param \ArrayObject<int, int> $executions
                     */
                    public function __construct(
                        private readonly ClockInterface $clock,
                        private readonly \ArrayObject $executions,
                    ) {}

                    public function name(): string
                    {
                        return 'test.sqlite_app';
                    }

                    public function dependencies(): array
                    {
                        return [DatabaseModule::NAME];
                    }

                    public function register(ContainerBuilderInterface $builder): void
                    {
                        $clock = $this->clock;
                        $builder->singleton(ClockInterface::class, static fn(): ClockInterface => $clock);
                        $builder->singleton(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);

                        $executions = $this->executions;
                        $builder->singleton(
                            'test.op.echo',
                            static fn(): OperationInterface => new class ($executions) implements OperationInterface {
                                /**
                                 * @param \ArrayObject<int, int> $executions
                                 */
                                public function __construct(
                                    private readonly \ArrayObject $executions,
                                ) {}

                                public function metadata(): OperationMetadata
                                {
                                    return new OperationMetadata(
                                        name: 'demo.create',
                                        description: 'Demo mutation',
                                        inputSchema: [
                                            'type' => 'object',
                                            'required' => ['title'],
                                            'properties' => [
                                                'title' => ['type' => 'string'],
                                            ],
                                            'additionalProperties' => false,
                                        ],
                                        outputSchema: ['type' => 'object'],
                                        mutatesState: true,
                                    );
                                }

                                public function execute(array $input, ExecutionContext $context): OperationResult
                                {
                                    $run = ($this->executions[0] ?? 0) + 1;
                                    $this->executions[0] = $run;

                                    return new OperationResult(
                                        data: ['title' => $input['title'], 'execution' => $run],
                                        diff: ['created' => [$input['title']]],
                                        target: 'demo:1',
                                        beforeHash: null,
                                        afterHash: 'sha256:v1',
                                        meta: ['driver' => 'sqlite'],
                                    );
                                }
                            },
                            [OperationRegistry::OPERATION_TAG],
                        );
                    }

                    public function boot(ContainerInterface $container): void {}
                };

                $kernel = new Kernel([
                    new DatabaseModule($dsn, idempotencyTtlSeconds: 120),
                    $appModule,
                ]);
                $kernel->boot();

                return $kernel;
            };

            $actor = new class implements ActorInterface {
                public function id(): string
                {
                    return 'user:sqlite-1';
                }

                public function type(): ActorType
                {
                    return ActorType::Human;
                }

                public function onBehalfOf(): ?string
                {
                    return null;
                }

                public function sessionId(): ?string
                {
                    return null;
                }

                public function scopes(): array
                {
                    return ['*'];
                }
            };

            // Boot 1: install schema & execute operation
            $kernel1 = $bootKernel();
            $runner1 = $kernel1->container()->get(SchemaInstallRunner::class);
            self::assertInstanceOf(SchemaInstallRunner::class, $runner1);
            $runner1->installAll();

            $bus1 = $kernel1->container()->get(OperationBus::class);
            self::assertInstanceOf(OperationBus::class, $bus1);

            $firstResult = $bus1->execute(new OperationRequest(
                operation: 'demo.create',
                input: ['title' => 'Persisted'],
                context: new ExecutionContext($actor, 'corr-1', idempotencyKey: 'sqlite-idem-1'),
            ));

            self::assertSame(1, $executions[0]);
            self::assertSame(['title' => 'Persisted', 'execution' => 1], $firstResult->data);
            unset($bus1, $runner1, $kernel1);

            // Boot 2: fresh Kernel + fresh SQLite connection replays identical result without executing handler
            $kernel2 = $bootKernel();
            $bus2 = $kernel2->container()->get(OperationBus::class);
            self::assertInstanceOf(OperationBus::class, $bus2);

            $replayedResult = $bus2->execute(new OperationRequest(
                operation: 'demo.create',
                input: ['title' => 'Persisted'],
                context: new ExecutionContext($actor, 'corr-2', idempotencyKey: 'sqlite-idem-1'),
            ));

            self::assertSame(1, $executions[0]);
            self::assertSame($firstResult->data, $replayedResult->data);
            self::assertSame($firstResult->diff, $replayedResult->diff);
            self::assertSame($firstResult->target, $replayedResult->target);
            self::assertSame($firstResult->afterHash, $replayedResult->afterHash);
            self::assertSame($firstResult->meta, $replayedResult->meta);

            // Reusing the same key with a different payload rejects with IdempotencyConflictException
            try {
                $bus2->execute(new OperationRequest(
                    operation: 'demo.create',
                    input: ['title' => 'Different'],
                    context: new ExecutionContext($actor, 'corr-3', idempotencyKey: 'sqlite-idem-1'),
                ));
                self::fail('Expected IdempotencyConflictException across SQLite connections.');
            } catch (IdempotencyConflictException $e) {
                self::assertSame('demo.create', $e->operation());
                self::assertSame('sqlite-idem-1', $e->idempotencyKey());
            }
            self::assertSame(1, $executions[0]);

            // Advance past TTL and prune on a standalone connection
            $clock->setNow('2026-06-01 08:02:00+00:00');
            $store2 = $kernel2->container()->get(IdempotencyStoreInterface::class);
            self::assertInstanceOf(DatabaseIdempotencyStore::class, $store2);
            self::assertSame(1, $store2->pruneExpired());

            $verifyConn = DbalConnection::fromDsn($dsn);
            self::assertSame(0, $verifyConn->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->count());
        } finally {
            if (is_file($dbPath)) {
                unlink($dbPath);
            }
        }
    }

    private function createClock(string $initial): MutableIdempotencyTestClock
    {
        return new MutableIdempotencyTestClock(new DateTimeImmutable($initial));
    }

    /**
     * @param ?Closure(): void $onInsert
     * @param ?Closure(): void $onUpdate
     */
    private function createRacingConnection(
        ConnectionInterface $inner,
        ?Closure $onInsert = null,
        ?Closure $onUpdate = null,
        ?int $updateReturnOverride = null,
    ): ConnectionInterface {
        return new class ($inner, $onInsert, $onUpdate, $updateReturnOverride) implements ConnectionInterface {
            /**
             * @param ?Closure(): void $onInsert
             * @param ?Closure(): void $onUpdate
             */
            public function __construct(
                private readonly ConnectionInterface $inner,
                private readonly ?Closure $onInsert,
                private readonly ?Closure $onUpdate,
                private readonly ?int $updateReturnOverride,
            ) {}

            public function driverName(): string
            {
                return $this->inner->driverName();
            }

            public function select(string $sql, array $params = []): array
            {
                return $this->inner->select($sql, $params);
            }

            public function execute(string $sql, array $params = []): int
            {
                return $this->inner->execute($sql, $params);
            }

            public function lastInsertId(?string $name = null): string
            {
                return $this->inner->lastInsertId($name);
            }

            public function beginTransaction(): void
            {
                $this->inner->beginTransaction();
            }

            public function commit(): void
            {
                $this->inner->commit();
            }

            public function rollback(): void
            {
                $this->inner->rollback();
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function transactional(callable $callback): mixed
            {
                return $this->inner->transactional(fn(): mixed => $callback($this));
            }

            public function afterCommit(callable $callback): void
            {
                $this->inner->afterCommit($callback);
            }

            public function schema(): SchemaBuilderInterface
            {
                return $this->inner->schema();
            }

            public function query(): QueryBuilderInterface
            {
                return new class ($this->inner->query(), $this->onInsert, $this->onUpdate, $this->updateReturnOverride) implements QueryBuilderInterface {
                    /**
                     * @param ?Closure(): void $onInsert
                     * @param ?Closure(): void $onUpdate
                     */
                    public function __construct(
                        private readonly QueryBuilderInterface $inner,
                        private readonly ?Closure $onInsert,
                        private readonly ?Closure $onUpdate,
                        private readonly ?int $updateReturnOverride,
                    ) {}

                    public function table(string $table): self
                    {
                        $this->inner->table($table);

                        return $this;
                    }

                    public function select(string ...$columns): self
                    {
                        $this->inner->select(...$columns);

                        return $this;
                    }

                    public function where(string $column, string $operator, mixed $value = null): self
                    {
                        $this->inner->where($column, $operator, $value);

                        return $this;
                    }

                    public function andWhere(string $column, string $operator, mixed $value = null): self
                    {
                        $this->inner->andWhere($column, $operator, $value);

                        return $this;
                    }

                    public function orWhere(string $column, string $operator, mixed $value = null): self
                    {
                        $this->inner->orWhere($column, $operator, $value);

                        return $this;
                    }

                    public function orderBy(string $column, string $direction = 'ASC'): self
                    {
                        $this->inner->orderBy($column, $direction);

                        return $this;
                    }

                    public function limit(?int $limit): self
                    {
                        $this->inner->limit($limit);

                        return $this;
                    }

                    public function offset(?int $offset): self
                    {
                        $this->inner->offset($offset);

                        return $this;
                    }

                    public function get(): array
                    {
                        return $this->inner->get();
                    }

                    public function first(): ?array
                    {
                        return $this->inner->first();
                    }

                    public function count(): int
                    {
                        return $this->inner->count();
                    }

                    public function insert(array $values): int
                    {
                        if ($this->onInsert !== null) {
                            ($this->onInsert)();
                        }

                        return $this->inner->insert($values);
                    }

                    public function update(array $values): int
                    {
                        if ($this->onUpdate !== null) {
                            ($this->onUpdate)();
                        }

                        if ($this->updateReturnOverride !== null) {
                            return $this->updateReturnOverride;
                        }

                        return $this->inner->update($values);
                    }

                    public function delete(): int
                    {
                        return $this->inner->delete();
                    }
                };
            }
        };
    }
}

final class MutableIdempotencyTestClock implements ClockInterface
{
    public function __construct(
        private DateTimeImmutable $now,
    ) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function setNow(string $timestamp): void
    {
        $this->now = new DateTimeImmutable($timestamp);
    }
}
