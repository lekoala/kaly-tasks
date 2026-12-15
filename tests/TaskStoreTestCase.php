<?php

declare(strict_types=1);

namespace Kaly\Tasks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Kaly\Tasks\Connection\PdoConnection;
use Kaly\Tasks\EncodedTask;
use Kaly\Tasks\Store\ReservedTask;
use Kaly\Tasks\Store\SqliteTaskStore;
use Kaly\Tasks\Store\TaskStore;
use Kaly\Tasks\TaskRegistry;
use Kaly\Tasks\Tests\Fixtures\Priority;
use Kaly\Tasks\Tests\Fixtures\TypedTask;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The TaskStore contract, run against every store: no engine-specific SQL here.
 */
abstract class TaskStoreTestCase extends StoreTestCase
{
    use SequenceStoreTests;

    private function reserve(string $queue = 'default', string $owner = 'owner-a'): ?ReservedTask
    {
        return $this->store()->reserve([$queue], $owner, 60);
    }

    public function testStatsOnAnEmptyTable(): void
    {
        $stats = $this->store()->stats();
        $this->assertSame([0, 0, 0, 0], [$stats->ready, $stats->scheduled, $stats->running, $stats->failed]);
        $this->assertNull($stats->earliestPendingAt);
    }

    public function testStatsSeparatesReadyScheduledRunningAndFailed(): void
    {
        foreach (['running', 'failed', 'done'] as $state) {
            $this->store()->push(new EncodedTask($state, 'default', '{}'));
            $task = $this->reserve();
            $this->assertNotNull($task);
            if ($state === 'failed') {
                $this->assertTrue($this->store()->fail($task, 'Permanent failure'));
            } elseif ($state === 'done') {
                $this->assertTrue($this->store()->complete($task));
            }
        }
        $this->store()->push(new EncodedTask('ready', 'default', '{}'));
        $this->store()->push(new EncodedTask('scheduled', 'default', '{}'), new DateTimeImmutable('+1 hour'));
        $stats = $this->store()->stats();
        $this->assertSame([1, 1, 1, 1], [$stats->ready, $stats->scheduled, $stats->running, $stats->failed]);
    }

    public function testStatsCountsRunningTasksWithAnExpiredLease(): void
    {
        $this->store()->push(new EncodedTask('running', 'default', '{}'));
        $this->assertNotNull($this->reserve());
        $this->age(61);
        $stats = $this->store()->stats();
        $this->assertSame(1, $stats->running);
        $this->assertSame(0, $stats->ready);
        $this->assertNull($stats->earliestPendingAt);
    }

    public function testStatsCountsRetriesAsScheduled(): void
    {
        $this->store()->push(new EncodedTask('retry', 'default', '{}'));
        $task = $this->reserve();
        $this->assertNotNull($task);
        $this->assertTrue($this->store()->release($task, 30, 'Retry later'));
        $stats = $this->store()->stats();
        $this->assertSame(0, $stats->ready);
        $this->assertSame(1, $stats->scheduled);
    }

    public function testStatsReportsTheEarliestPendingAvailability(): void
    {
        $this->store()->push(new EncodedTask('later', 'default', '{}'), new DateTimeImmutable('+2 hours'));
        $this->store()->push(new EncodedTask('first', 'default', '{}'), new DateTimeImmutable('+1 hour'));
        $earliest = $this->store()->stats()->earliestPendingAt;
        $this->assertNotNull($earliest);
        $this->assertEqualsWithDelta(time() + 3600, $earliest->getTimestamp(), 5);
        $this->assertSame('+00:00', $earliest->getTimezone()->getName());
        $this->assertSame('000000', $earliest->format('u'));

        $past = new DateTimeImmutable('2000-01-01T00:00:00Z');
        $this->store()->push(new EncodedTask('past', 'default', '{}'), $past);
        $stats = $this->store()->stats();
        $this->assertSame($past->getTimestamp(), $stats->earliestPendingAt?->getTimestamp());
        $this->assertSame(1, $stats->ready);
    }

    public function testStatsFiltersByQueue(): void
    {
        $this->store()->push(new EncodedTask('running', 'mail', '{}'));
        $this->assertNotNull($this->reserve('mail'));
        $this->store()->push(new EncodedTask('failed', 'default', '{}'));
        $failed = $this->reserve();
        $this->assertNotNull($failed);
        $this->assertTrue($this->store()->fail($failed, 'Permanent failure'));
        $past = new DateTimeImmutable('2000-01-01T00:00:00Z');
        $future = new DateTimeImmutable('+1 hour');
        $this->store()->push(new EncodedTask('mail', 'mail', '{}'), $past);
        $this->store()->push(new EncodedTask('default', 'default', '{}'), $future);
        $mail = $this->store()->stats('mail');
        $default = $this->store()->stats('default');
        $all = $this->store()->stats();
        $this->assertSame([1, 0, 1, 0], [$mail->ready, $mail->scheduled, $mail->running, $mail->failed]);
        $this->assertSame([0, 1, 0, 1], [$default->ready, $default->scheduled, $default->running, $default->failed]);
        foreach (['ready', 'scheduled', 'running', 'failed'] as $state) {
            $this->assertSame($mail->$state + $default->$state, $all->$state);
        }
        $this->assertSame($past->getTimestamp(), $mail->earliestPendingAt?->getTimestamp());
        $this->assertSame($past->getTimestamp(), $all->earliestPendingAt?->getTimestamp());
        $this->assertEqualsWithDelta($future->getTimestamp(), $default->earliestPendingAt?->getTimestamp(), 1);
        $unknown = $this->store()->stats('unknown');
        $this->assertSame([0, 0, 0, 0], [$unknown->ready, $unknown->scheduled, $unknown->running, $unknown->failed]);
        $this->assertNull($unknown->earliestPendingAt);
    }

    public function testStatsRejectsAnEmptyOrNulQueueName(): void
    {
        foreach (['', "default\0other"] as $queue) {
            try {
                $this->store()->stats($queue);
                $this->fail('Invalid queue must be rejected');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($queue === '' ? 'empty' : 'NUL', $e->getMessage());
            }
        }
    }

    public function testStatsReportsDatesBeforeTheEpoch(): void
    {
        $this->store()->push(new EncodedTask('past', 'default', '{}'), new DateTimeImmutable('1960-01-01T00:00:00Z'));
        $this->assertSame(-315_619_200, $this->store()->stats()->earliestPendingAt?->getTimestamp());
    }

    public function testStatsFloorsFractionalDatesBeforeTheEpoch(): void
    {
        if ($this->store() instanceof SqliteTaskStore) {
            $this->markTestSkipped('SQLite rounds stored availability up to whole seconds, including dates before 1970');
        }
        $this->store()->push(new EncodedTask('past', 'default', '{}'), new DateTimeImmutable('1960-01-01T00:00:00.5Z'));
        $this->assertSame(-315_619_200, $this->store()->stats()->earliestPendingAt?->getTimestamp());
    }

    public function testFutureTasksBecomeAvailableOnlyAfterTheirDeadline(): void
    {
        $future = new DateTimeImmutable('+1 hour');
        $this->store()->push(new EncodedTask('scheduled', 'default', '{}'), notBefore: $future);
        $this->store()->push(new EncodedTask('immediate', 'default', '{}'));
        $this->assertSame('immediate', $this->reserve()?->name);
        $this->assertNull($this->reserve());
        $this->age(3610);
        $task = $this->reserve();
        $this->assertNotNull($task);
        $this->assertSame('scheduled', $task->name);
        $this->assertSame(1, $task->attempts);
        $this->assertTrue($this->store()->release($task, 30, 'retry'));
        $this->assertNull($this->reserve());
        $this->age(31);
        $this->assertSame(2, $this->reserve()?->attempts);
    }

    public function testPastDatesAreImmediatelyEligible(): void
    {
        $this->store()->push(new EncodedTask('past', 'default', '{}'), new DateTimeImmutable('2000-01-01T00:00:00Z'));
        $this->assertSame('past', $this->reserve()?->name);
    }

    public function testAvailabilityIsInclusiveAtTheStoreClock(): void
    {
        [$store, $now, $nextTick] = $this->storeWithPinnedClock();
        $store->push(new EncodedTask('future', 'default', '{}'), notBefore: $nextTick);
        $this->assertNull($store->reserve(['default'], 'owner-before', 60));

        $store->push(new EncodedTask('due', 'default', '{}'), notBefore: $now);
        $this->assertSame('due', $store->reserve(['default'], 'owner-at', 60)?->name);
    }

    public function testEquivalentInstantsHaveTheSameAvailability(): void
    {
        $this->store()->push(new EncodedTask('utc', 'default', '{}'), new DateTimeImmutable('2030-01-01T10:00:00.123456Z'));
        $this->store()->push(new EncodedTask('offset', 'default', '{}'), new DateTimeImmutable('2030-01-01T15:30:00.123456+05:30'));
        $this->assertSame($this->row(1)['available_at'], $this->row(2)['available_at']);
    }

    public function testDeduplicationDoesNotBringADeadlineForward(): void
    {
        $task = new EncodedTask('scheduled', 'default', '{"version":1}', 'delivery');
        $this->assertTrue($this->store()->push($task, new DateTimeImmutable('+1 hour')));
        $original = $this->row(1);
        $this->assertFalse($this->store()->push(
            new EncodedTask('scheduled', 'default', '{"version":2}', 'delivery'),
            new DateTimeImmutable('2000-01-01Z'),
        ));
        $this->assertSame($original, $this->row(1));
        $this->assertNull($this->reserve());
        $this->age(3610);
        $this->assertSame('{"version":1}', $this->reserve()?->payload);
    }

    public function testDeduplicationDoesNotPostponeAnExistingTask(): void
    {
        $task = new EncodedTask('scheduled', 'default', '{}', 'delivery');
        $this->assertTrue($this->store()->push($task));
        $this->assertFalse($this->store()->push($task, new DateTimeImmutable('+1 day')));
        $this->assertSame('scheduled', $this->reserve()?->name);
    }

    public function testDifferentDeadlinesDetermineReservationOrder(): void
    {
        $this->store()->push(new EncodedTask('later', 'default', '{}'), new DateTimeImmutable('+2 hours'));
        $this->store()->push(new EncodedTask('earlier', 'default', '{}'), new DateTimeImmutable('+1 hour'));
        $this->assertNull($this->reserve());
        $this->age(3610);
        $this->assertSame('earlier', $this->reserve()?->name);
        $this->assertNull($this->reserve());
        $this->age(3600);
        $this->assertSame('later', $this->reserve()?->name);
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function invalidBounds(): iterable
    {
        yield 'no lease' => ['lease'];
        yield 'overflowing lease' => ['leaseOverflow'];
        yield 'no queues' => ['noQueues'];
        yield 'empty queue name' => ['emptyQueue'];
        yield 'negative delay' => ['delay'];
        yield 'no limit' => ['limit'];
        yield 'negative retention' => ['retention'];
        yield 'negative failed retention' => ['failedRetention'];
        yield 'overflowing retention' => ['overflow'];
    }

    #[DataProvider('invalidBounds')]
    public function testRejectsOutOfRangeDurationsAndLimits(string $case): void
    {
        $task = new ReservedTask(1, 'a', 'default', '{}', 1, 'owner');

        $this->expectException(InvalidArgumentException::class);
        match ($case) {
            'lease' => $this->store()->reserve(['default'], 'owner', 0),
            'leaseOverflow' => $this->store()->reserve(['default'], 'owner', 2_147_483_648),
            'noQueues' => $this->store()->reserve([], 'owner', 60),
            'emptyQueue' => $this->store()->reserve(['default', ''], 'owner', 60),
            'delay' => $this->store()->release($task, -5, 'no'),
            'limit' => $this->store()->failed(0),
            'retention' => $this->store()->purge(-1),
            'failedRetention' => $this->store()->purge(60, -1),
            default => $this->store()->purge(2_147_483_648),
        };
    }

    public function testReservesInOrderAndLeasesToTheOwner(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{"n":1}'));
        $this->store()->push(new EncodedTask('b', 'default', '{"n":2}'));

        $first = $this->reserve();
        $this->assertSame(1, $this->countTasks('running'), 'A reservation claims exactly one task');
        $second = $this->reserve(owner: 'owner-b');

        $this->assertSame(['a', '{"n":1}', 1, 'owner-a'], [$first?->name, $first?->payload, $first?->attempts, $first?->owner]);
        $this->assertSame('b', $second?->name);
        $this->assertNull($this->reserve());
        $this->assertSame(2, $this->countTasks('running'));
    }

    /**
     * @return iterable<string,array{string,string,string|null}>
     */
    public static function nulMetadata(): iterable
    {
        yield 'name' => ["a\0other", 'default', 'event'];
        yield 'queue' => ['a', "default\0private", 'event'];
        yield 'key' => ['a', 'default', "event\0other"];
    }

    #[DataProvider('nulMetadata')]
    public function testPushRejectsNulMetadataWithoutInserting(string $name, string $queue, ?string $key): void
    {
        try {
            $this->store()->push(new EncodedTask($name, $queue, '{}', $key));
            $this->fail('NUL metadata must be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('NUL', $e->getMessage());
        }
        $this->assertSame(0, $this->countTasks());
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'default', '{}', 'event')));
    }

    /**
     * @return iterable<string,array{list<string>,string}>
     */
    public static function nulReservations(): iterable
    {
        yield 'queue' => [['default', "default\0private"], 'owner'];
        yield 'owner' => [['default'], "owner\0other"];
    }

    /**
     * @param list<string> $queues
     */
    #[DataProvider('nulReservations')]
    public function testReserveRejectsNulMetadataWithoutClaiming(array $queues, string $owner): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        try {
            $this->store()->reserve($queues, $owner, 60);
            $this->fail('NUL metadata must be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('NUL', $e->getMessage());
        }
        $this->assertSame(1, $this->countTasks('pending'));
        $this->assertSame(1, $this->reserve()?->attempts);
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function settlements(): iterable
    {
        yield 'complete' => ['complete'];
        yield 'release' => ['release'];
        yield 'fail' => ['fail'];
    }

    #[DataProvider('settlements')]
    public function testSettlementRejectsNulOwnerWithoutChangingTheTask(string $operation): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        $task = $this->reserve();
        $this->assertNotNull($task);
        $impostor = new ReservedTask($task->id, $task->name, $task->queue, $task->payload, $task->attempts, $task->owner . "\0other");
        try {
            match ($operation) {
                'complete' => $this->store()->complete($impostor),
                'release' => $this->store()->release($impostor, 0, 'Retry'),
                default => $this->store()->fail($impostor, 'Failed'),
            };
            $this->fail('NUL owner tokens must be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('NUL', $e->getMessage());
        }
        $this->assertSame(1, $this->countTasks('running'));
        $this->assertTrue($this->store()->complete($task));
    }

    public function testTextMetadataPreservesUnicodeAndLiteralNulEscapes(): void
    {
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'courriels-é', '{}', 'événement\\u0000')));
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'courriels-é', '{}', 'événement')));
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'courriels-é', '{}', '')));
        $this->assertFalse($this->store()->push(new EncodedTask('a', 'courriels-é', '{}', 'événement\\u0000')));
        $task = $this->reserve('courriels-é', 'propriétaire-é');
        $this->assertNotNull($task);
        $this->assertSame('propriétaire-é', $task->owner);
        $this->assertTrue($this->store()->complete($task));
    }

    public function testPayloadsRoundTripVerbatim(): void
    {
        $registry = (new TaskRegistry())->register('test.typed', TypedTask::class);
        // Key order and NUL escapes survive storage (JSONB would lose both)
        $task = new TypedTask('doc-1', 1, 0.5, false, ['zz' => 1, 'a' => ['y' => 2, 'b' => 3], "nul\0" => "\0"], Priority::Low);
        $this->store()->push($registry->encode($task));

        $reserved = $this->reserve();

        $this->assertNotNull($reserved);
        $this->assertSame($registry->encode($task)->payload, $reserved->payload);
        $decoded = $registry->decode($reserved->name, $reserved->payload);
        $this->assertInstanceOf(TypedTask::class, $decoded);
        $this->assertSame($task->tags, $decoded->tags);
    }

    public function testErrorsAreStoredAsBoundedValidText(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        $this->store()->push(new EncodedTask('b', 'default', '{}'));

        $this->assertTrue($this->store()->fail($this->reserve() ?? $this->fail('No task'), "Bad \xFF byte\0"));
        $this->assertTrue($this->store()->release($this->reserve() ?? $this->fail('No task'), 0, str_repeat('é', 3000)));

        $this->assertSame('Bad ? byte', $this->row(1)['last_error']);
        $error = $this->row(2)['last_error'];
        $this->assertIsString($error);
        // A cut multibyte character is dropped
        $this->assertSame(4095, strlen($error));
        $this->assertStringEndsWith('é…', $error);
    }

    public function testReservesOnlyTheRequestedQueues(): void
    {
        $this->store()->push(new EncodedTask('a', 'mail', '{}'));

        $this->assertNull($this->reserve('default'));
        $task = $this->store()->reserve(['default', 'mail'], 'owner', 60);
        $this->assertSame(['a', 'mail'], [$task?->name, $task?->queue]);
    }

    public function testDeduplicatesByNameAndKeyAcrossStatuses(): void
    {
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'default', '{}', 'event-1')));
        $this->assertFalse($this->store()->push(new EncodedTask('a', 'default', '{}', 'event-1')));
        $this->assertTrue($this->store()->push(new EncodedTask('b', 'default', '{}', 'event-1')));
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'default', '{}')));
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'default', '{}')));

        $task = $this->reserve();
        $this->assertNotNull($task);
        $this->store()->complete($task);
        $this->assertFalse(
            $this->store()->push(new EncodedTask('a', 'default', '{}', 'event-1')),
            'Done tasks keep their key until purged',
        );

        $this->age(3600);
        $this->assertSame(1, $this->store()->purge(60));
        $this->assertTrue($this->store()->push(new EncodedTask('a', 'default', '{}', 'event-1')));
    }

    public function testOnlyTheOwnerSettlesATask(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        $task = $this->reserve();
        $this->assertNotNull($task);
        $impostor = new ReservedTask($task->id, $task->name, $task->queue, $task->payload, $task->attempts, 'owner-b');

        $this->assertFalse($this->store()->complete($impostor));
        $this->assertFalse($this->store()->fail($impostor, 'no'));
        $this->assertFalse($this->store()->release($impostor, 0, 'no'));
        $this->assertTrue($this->store()->complete($task));
        $this->assertFalse($this->store()->complete($task), 'A settled task is no longer owned');
        $this->assertSame('done', $this->row($task->id)['status']);
    }

    public function testReleaseDelaysTheNextAttempt(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        $task = $this->reserve();
        $this->assertNotNull($task);

        $this->assertTrue($this->store()->release($task, 30, 'Timeout'));
        $this->assertNull($this->reserve(), 'Not available before its delay');

        $this->age(31);
        $retried = $this->reserve();
        $this->assertSame(2, $retried?->attempts);
        $this->assertSame('Timeout', $this->row($task->id)['last_error']);
    }

    public function testZeroDelayRetryIsImmediatelyReservable(): void
    {
        [$store] = $this->storeWithPinnedClock();
        $store->push(new EncodedTask('retry', 'default', '{}'));
        $first = $store->reserve(['default'], 'owner-a', 60);
        $this->assertNotNull($first);

        $this->assertTrue($store->release($first, delaySeconds: 0, error: 'Retry'));
        $retry = $store->reserve(['default'], 'owner-b', 60);
        $this->assertSame([$first->id, 2], [$retry?->id, $retry?->attempts]);
    }

    public function testRecoversExpiredLeasesOnly(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        $this->store()->push(new EncodedTask('b', 'default', '{}'));
        $crashed = $this->reserve();
        $this->assertNotNull($crashed);

        $this->assertSame(0, $this->store()->recover(), 'A live lease is kept');
        $this->age(61);
        $alive = $this->reserve(owner: 'owner-b');
        $this->assertSame(1, $this->store()->recover());

        $recovered = $this->reserve(owner: 'owner-c');
        $this->assertSame([$crashed->id, 2], [$recovered?->id, $recovered?->attempts]);
        $this->assertFalse($this->store()->complete($crashed), 'The crashed owner lost the task');
        $this->assertNotNull($alive);
        $this->assertTrue($this->store()->complete($alive));
    }

    public function testRecoveryRequiresTheStoreClockToBeStrictlyPastTheLease(): void
    {
        [$store] = $this->storeWithPinnedClock();
        $store->push(new EncodedTask('leased', 'default', '{}'));
        $this->assertNotNull($store->reserve(['default'], 'owner-a', leaseSeconds: 60));

        $this->age(60);
        $this->assertSame(0, $store->recover(), 'The lease ends at the pinned clock');

        $this->age(1);
        $this->assertSame(1, $store->recover(), 'The lease now ends before the pinned clock');
    }

    public function testFailedTasksCanBeListedAndRetried(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{"n":1}'));
        $task = $this->reserve();
        $this->assertNotNull($task);
        $this->store()->fail($task, 'Broken');

        $failed = $this->store()->failed();
        $this->assertCount(1, $failed);
        $this->assertGreaterThan(0, $failed[0]['created_at']);
        $this->assertGreaterThanOrEqual($failed[0]['created_at'], $failed[0]['finished_at']);
        $this->assertEqualsWithDelta(time(), $failed[0]['finished_at'], 60);
        $this->assertSame(
            [
                'id' => $task->id,
                'queue' => 'default',
                'name' => 'a',
                'payload' => '{"n":1}',
                'attempts' => 1,
                'error' => 'Broken',
                'created_at' => $failed[0]['created_at'],
                'finished_at' => $failed[0]['finished_at'],
            ],
            $failed[0],
        );
        $this->assertTrue($this->store()->retryFailed($task->id));
        $this->assertFalse($this->store()->retryFailed($task->id));
        $this->assertSame('Broken', $this->row($task->id)['last_error']);
        $this->assertSame(1, $this->reserve()?->attempts);
    }

    public function testDeleteFailedOnlyDeletesFailedTasksAndFreesTheirKey(): void
    {
        $encoded = new EncodedTask('a', 'default', '{}', 'event-1');
        $this->store()->push($encoded);
        $this->assertFalse($this->store()->deleteFailed(1), 'Pending tasks are kept');
        $task = $this->reserve();
        $this->assertNotNull($task);
        $this->assertFalse($this->store()->deleteFailed($task->id), 'Running tasks are kept');
        $this->store()->fail($task, 'Broken');

        $this->assertTrue($this->store()->deleteFailed($task->id));
        $this->assertSame([], $this->store()->failed());
        $this->assertFalse($this->store()->deleteFailed($task->id));
        $this->assertFalse($this->store()->deleteFailed(PHP_INT_MAX));
        $this->assertTrue($this->store()->push($encoded), 'Deleting frees the deduplication key');

        $done = $this->reserve();
        $this->assertNotNull($done);
        $this->store()->complete($done);
        $this->assertFalse($this->store()->deleteFailed($done->id), 'Done tasks are kept');
        $this->assertFalse($this->store()->push($encoded));
    }

    public function testPurgeKeepsRecentAndUnfinishedTasks(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}'));
        $this->store()->push(new EncodedTask('b', 'default', '{}'));
        $this->store()->push(new EncodedTask('c', 'default', '{}'));
        $done = $this->reserve();
        $failed = $this->reserve();
        $this->assertNotNull($done);
        $this->assertNotNull($failed);
        $this->store()->complete($done);
        $this->store()->fail($failed, 'Broken');

        $this->assertSame(0, $this->store()->purge(60));
        $this->age(120);
        $this->assertSame(1, $this->store()->purge(60));
        $this->assertSame(2, $this->countTasks());
        $this->assertSame(1, $this->store()->purge(60, 60), 'Failed tasks are purged on demand');
        $this->assertSame(['pending'], [$this->row(3)['status']]);
    }

    public function testFailedTasksKeepTheirDeduplicationKey(): void
    {
        $this->store()->push(new EncodedTask('a', 'default', '{}', 'event-1'));
        $task = $this->reserve();
        $this->assertNotNull($task);
        $this->store()->fail($task, 'Broken');

        $this->assertFalse($this->store()->push(new EncodedTask('a', 'default', '{}', 'event-1')));
        $this->assertTrue($this->store()->retryFailed($task->id));
    }

    /**
     * @return array{TaskStore, DateTimeImmutable, DateTimeImmutable}
     */
    private function storeWithPinnedClock(): array
    {
        $pdo = $this->pdo();
        $engine = $this->engine();
        ['now' => $now, 'nextTick' => $nextTick] = $engine->pinClock($pdo);
        // The clock is connection-local; use the same handle even in adapter suites.
        return [$engine->store(new PdoConnection($pdo), self::TABLE), $now, $nextTick];
    }
}
