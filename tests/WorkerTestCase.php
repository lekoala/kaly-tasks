<?php

declare(strict_types=1);

namespace Kaly\Tasks\Tests;

use DateTimeImmutable;
use Kaly\Di\Container;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;
use Kaly\Tasks\DatabaseTaskDispatcher;
use Kaly\Tasks\EncodedTask;
use Kaly\Tasks\RetryPolicy;
use Kaly\Tasks\TaskRegistry;
use Kaly\Tasks\Tests\Fixtures\FailingTask;
use Kaly\Tasks\Tests\Fixtures\Journal;
use Kaly\Tasks\Tests\Fixtures\RecordTask;
use Kaly\Tasks\Worker;
use Kaly\Tasks\WorkerOptions;
use PDO;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

final class TestLogger extends AbstractLogger
{
    /**
     * @var list<string>
     */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = (is_string($level) ? $level : '') . ' ' . $message;
    }
}

final readonly class StealLeaseTask
{
    public function __construct(
        public string $table,
    ) {}

    public function __invoke(PDO $pdo): void
    {
        $pdo->exec("UPDATE {$this->table} SET owner = 'thief'");
    }
}

final readonly class StealThenFailTask
{
    public function __construct(
        public string $table,
    ) {}

    public function __invoke(PDO $pdo): void
    {
        $pdo->exec("UPDATE {$this->table} SET owner = 'thief'");
        throw new RuntimeException('Failed after losing the lease');
    }
}

final readonly class StopWorkerTask
{
    public function __construct() {}

    public function __invoke(Worker $worker): void
    {
        $worker->stop();
    }
}

final class ConstructorCountingTask
{
    public static int $constructed = 0;

    public function __construct(
        public readonly string $entry,
    ) {
        self::$constructed++;
    }

    public function __invoke(): void {}
}

final readonly class UrgentRecordTask
{
    public function __construct(
        public string $entry,
    ) {}

    public function __invoke(Journal $journal): void
    {
        $journal->record($this->entry);
    }
}

abstract class WorkerTestCase extends StoreTestCase
{
    private Journal $journal;

    private TestLogger $logger;

    private TaskRegistry $registry;

    private Worker $worker;

    private DatabaseTaskDispatcher $tasks;

    protected function tearDown(): void
    {
        // The worker and the container hold the PDO handle
        unset($this->worker, $this->tasks);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->journal = new Journal();
        $this->logger = new TestLogger();
        $this->registry = (new TaskRegistry())
            ->register('test.record', RecordTask::class, retry: new RetryPolicy(maxAttempts: 2, delay: 0))
            ->register('test.steal', StealLeaseTask::class)
            ->register('test.steal-fail', StealThenFailTask::class)
            ->register('test.stop', StopWorkerTask::class)
            ->register('test.constructor', ConstructorCountingTask::class, retry: new RetryPolicy(maxAttempts: 1, delay: 0))
            ->register('test.urgent', UrgentRecordTask::class, queue: 'urgent')
            ->register('test.failing', FailingTask::class, retry: new RetryPolicy(maxAttempts: 3, delay: 0));
        $container = new Container(
            Definitions::create()
                ->instance(Journal::class, $this->journal)
                ->instance(PDO::class, $this->pdo())
                // Lets a task stop the running worker
                ->factory(Worker::class, fn(): Worker => $this->worker),
        );
        $this->worker = new Worker($this->store(), $this->registry, (new Injector($container))->invoke(...), $this->logger);
        $this->tasks = new DatabaseTaskDispatcher($this->store(), $this->registry);
    }

    /**
     * @param list<string> $queues
     */
    private function work(
        int $maxTasks = 1000,
        int $memoryLimit = PHP_INT_MAX,
        array $queues = ['default'],
        bool $prioritizeQueues = false,
    ): int {
        return $this->worker->run(new WorkerOptions(
            queues: $queues,
            timeout: 0,
            maxTasks: $maxTasks,
            memoryLimit: $memoryLimit,
            sleepMs: 0,
            stopWhenEmpty: true,
            prioritizeQueues: $prioritizeQueues,
        ));
    }

    public function testRunsTasksWithTheirServices(): void
    {
        $this->tasks->dispatch(new RecordTask('first'));
        $this->tasks->dispatch(new RecordTask('second'));

        $this->assertSame(2, $this->work());
        $this->assertSame(['first', 'second'], $this->journal->entries);
        $this->assertSame(2, $this->countTasks('done'));
    }

    public function testSequenceResumesInAnotherWorkerAndQueue(): void
    {
        $this->tasks->sequence([new RecordTask('a'), new UrgentRecordTask('b'), new RecordTask('c')]);
        $this->assertSame(1, $this->work());
        $this->assertSame(['a'], $this->journal->entries);
        $this->assertSame(1, $this->countTasks('pending'));
        $next = new Worker($this->store(), $this->registry, fn(object $task) => $task($this->journal));
        $this->assertSame(1, $next->run(new WorkerOptions(queues: ['urgent'], timeout: 0, stopWhenEmpty: true)));
        $this->assertSame(1, $this->work());
        $this->assertSame(['a', 'b', 'c'], $this->journal->entries);
        $this->assertSame(3, $this->countTasks('done'));
    }

    public function testSequenceFailureRetriesOnlyTheCurrentStepAndKeepsTheRest(): void
    {
        $this->tasks->sequence([new RecordTask('a'), new RecordTask('fail-me'), new RecordTask('c')]);
        $this->assertSame(3, $this->work());
        $this->assertSame(['a'], $this->journal->entries);
        $failed = $this->store()->failed()[0];
        $this->assertSame(2, $failed['attempts']);
        $this->assertNotNull($this->row($failed['id'])['chain']);
        // Simulate the application repair that makes the failed operation succeed.
        $this->pdo()->exec('UPDATE ' . self::TABLE . " SET payload = '{\"entry\":\"b\"}' WHERE status = 'failed'");
        $this->assertTrue($this->store()->retryFailed($failed['id']));
        $this->assertSame(2, $this->work());
        $this->assertSame(['a', 'b', 'c'], $this->journal->entries);
    }

    public function testSequenceDecodeFailurePreservesItsContinuation(): void
    {
        $this->store()->push(new EncodedTask('unknown', 'default', '{}', chain: [$this->registry->encode(new RecordTask('b'))]));
        $this->assertSame(1, $this->work());
        $this->assertSame(1, $this->countTasks('failed'));
        $this->assertSame([], $this->journal->entries);
        $this->assertNotNull($this->row(1)['chain']);
    }

    public function testMalformedContinuationFailsOnlyItsTaskAndCanBeRepaired(): void
    {
        $this->tasks->sequence([new RecordTask('a'), new RecordTask('b')]);
        $original = $this->row(1)['chain'];
        $this->assertIsString($original);
        $this->pdo()->exec('UPDATE ' . self::TABLE . " SET chain = '[{}]'");
        $this->tasks->dispatch(new RecordTask('other'));
        $this->assertSame(2, $this->work());
        $this->assertSame(['other'], $this->journal->entries, 'The malformed task must not run or block unrelated work');
        $failed = $this->store()->failed()[0];
        $this->assertSame(1, $failed['id']);
        $this->assertSame(1, $failed['attempts']);
        $this->assertStringContainsString('continuation', $failed['error'] ?? '');
        $this->assertSame('[{}]', $this->row(1)['chain']);
        $this->assertTrue($this->store()->retryFailed(1));
        $this->assertSame(1, $this->work());
        $this->assertSame(['other'], $this->journal->entries);
        $repair = $this->pdo()->prepare('UPDATE ' . self::TABLE . ' SET chain = ? WHERE id = 1');
        $this->assertNotFalse($repair);
        $repair->execute([$original]);
        $this->assertTrue($this->store()->retryFailed(1));
        $this->assertSame(2, $this->work());
        $this->assertSame(['other', 'a', 'b'], $this->journal->entries);
        $this->assertSame([], $this->store()->failed());
    }

    public function testSequenceDoesNotAdvanceAfterLosingItsLease(): void
    {
        $this->tasks->sequence([new StealLeaseTask(self::TABLE), new RecordTask('b')]);
        $this->assertSame(1, $this->work());
        $this->assertSame(1, $this->countTasks('running'));
        $this->assertSame(1, $this->countTasks());
        $this->assertSame([], $this->journal->entries);
    }

    public function testWorkerSkipsScheduledTasksUntilTheyAreDue(): void
    {
        $this->tasks->dispatch(new RecordTask('scheduled'), notBefore: new DateTimeImmutable('+1 hour'));
        $this->assertSame(0, $this->work());
        $this->assertSame([], $this->journal->entries);
        $this->age(3610);
        $this->assertSame(1, $this->work());
        $this->assertSame(['scheduled'], $this->journal->entries);
    }

    public function testRetriesThenFails(): void
    {
        $this->tasks->dispatch(new RecordTask('fail-me'));

        $this->assertSame(2, $this->work());

        $row = $this->row(1);
        $this->assertSame(['failed', 2, 'RuntimeException: Cannot record fail-me'], [$row['status'], $row['attempts'], $row['last_error']]);
        $this->assertStringStartsWith('warning Task {task} #{id} will retry', $this->logger->records[0]);
        $this->assertStringStartsWith('error Task {task} #{id} failed', $this->logger->records[1]);
    }

    public function testUndecodableTasksFailWithoutRetry(): void
    {
        $this->store()->push(new EncodedTask('test.record', 'default', '{"bogus":1}'));
        $this->store()->push(new EncodedTask('test.unknown', 'default', '{}'));

        $this->assertSame(2, $this->work());

        $this->assertSame(2, $this->countTasks('failed'));
        $this->assertSame("Task 'test.unknown' is not registered", $this->row(2)['last_error']);
    }

    public function testTasksAbandonedTooOftenFailWithoutRunning(): void
    {
        $this->tasks->dispatch(new RecordTask('crash'));
        // Two workers died with the task: leases expired and were recovered
        foreach (['dead-1', 'dead-2'] as $owner) {
            $this->store()->reserve(['default'], $owner, 60);
            $this->age(61);
            $this->store()->recover();
        }

        $this->assertSame(1, $this->work());

        $this->assertSame([], $this->journal->entries);
        $this->assertSame(['failed', 'Exceeded 2 attempts'], [$this->row(1)['status'], $this->row(1)['last_error']]);
    }

    public function testTasksAbandonedTooOftenAreNotRebuilt(): void
    {
        // A constructor that killed its workers must not run again
        $this->tasks->dispatch(new ConstructorCountingTask('crash'));
        ConstructorCountingTask::$constructed = 0;
        foreach (['dead-1', 'dead-2'] as $owner) {
            $this->store()->reserve(['default'], $owner, 60);
            $this->age(61);
            $this->store()->recover();
        }

        $this->assertSame(1, $this->work());

        $this->assertSame(0, ConstructorCountingTask::$constructed);
        $this->assertSame(['failed', 'Exceeded 1 attempts'], [$this->row(1)['status'], $this->row(1)['last_error']]);
    }

    public function testRecoversExpiredLeasesOnStart(): void
    {
        $this->tasks->dispatch(new RecordTask('crash'));
        $this->store()->reserve(['default'], 'dead', 60);
        $this->age(61);

        $this->assertSame(1, $this->work());

        $this->assertSame(['crash'], $this->journal->entries);
        $this->assertStringStartsWith('warning Recovered {count} tasks', $this->logger->records[0]);
    }

    public function testWarnsWhenCompletingALostLease(): void
    {
        $this->tasks->dispatch(new StealLeaseTask(self::TABLE));

        $this->work();

        $this->assertSame('running', $this->row(1)['status']);
        $this->assertSame(['warning Task {task} #{id} was settled after losing its lease and may run twice'], $this->logger->records);
    }

    public function testWarnsWhenReleasingALostLease(): void
    {
        $this->tasks->dispatch(new StealThenFailTask(self::TABLE));

        $this->work();

        $this->assertSame(['running', 'thief'], [$this->row(1)['status'], $this->row(1)['owner']]);
        $this->assertSame('warning Task {task} #{id} was settled after losing its lease and may run twice', $this->logger->records[1]);
    }

    public function testStopsAtTheMemoryLimit(): void
    {
        $this->tasks->dispatch(new RecordTask('a'));
        $this->tasks->dispatch(new RecordTask('b'));

        $this->assertSame(1, $this->work(memoryLimit: 1));
        $this->assertSame(1, $this->countTasks('pending'));
    }

    public function testStopsAfterMaxTasks(): void
    {
        foreach (['a', 'b', 'c'] as $entry) {
            $this->tasks->dispatch(new RecordTask($entry));
        }

        $this->assertSame(2, $this->work(maxTasks: 2));
        $this->assertSame(1, $this->countTasks('pending'));
    }

    public function testStopFinishesTheCurrentTask(): void
    {
        $this->tasks->dispatch(new StopWorkerTask());
        $this->tasks->dispatch(new RecordTask('after'));

        $this->assertSame(1, $this->work());
        $this->assertSame([1, 1], [$this->countTasks('done'), $this->countTasks('pending')]);
    }

    public function testPrioritizedQueuesRunInOrder(): void
    {
        $this->tasks->dispatch(new RecordTask('low-1'));
        $this->tasks->dispatch(new RecordTask('low-2'));
        $this->tasks->dispatch(new UrgentRecordTask('urgent'));

        $this->assertSame(3, $this->work(queues: ['urgent', 'default'], prioritizeQueues: true));
        $this->assertSame(['urgent', 'low-1', 'low-2'], $this->journal->entries);
    }

    public function testPrioritizedQueuesSkipQueuesWithoutReservableTasks(): void
    {
        $this->tasks->dispatch(new UrgentRecordTask('later'), notBefore: new DateTimeImmutable('+1 hour'));
        $this->tasks->dispatch(new RecordTask('low'));

        // Stops once no queue has a reservable task, despite the scheduled one
        $this->assertSame(1, $this->work(queues: ['urgent', 'default'], prioritizeQueues: true));
        $this->assertSame(['low'], $this->journal->entries);
        $this->assertSame(1, $this->countTasks('pending'));
    }

    public function testPrioritizedQueuesStopWhenAllAreEmpty(): void
    {
        $this->assertSame(0, $this->work(queues: ['urgent', 'default'], prioritizeQueues: true));
    }

    public function testPermanentFailureFailsAtOnce(): void
    {
        $this->tasks->dispatch(new FailingTask());

        $this->assertSame(1, $this->work());

        $row = $this->row(1);
        $this->assertSame(['failed', 1, 'Kaly\Tasks\PermanentFailure: Invalid data'], [
            $row['status'],
            $row['attempts'],
            $row['last_error'],
        ]);
    }

    public function testRetryLaterDelaysTheNextAttempt(): void
    {
        $this->tasks->dispatch(new FailingTask(retryAfter: 600));

        // The policy has no delay: only the requested one keeps the task waiting
        $this->assertSame(1, $this->work());
        $stats = $this->store()->stats();
        $this->assertSame([0, 1], [$stats->ready, $stats->scheduled]);
        $this->assertSame('Kaly\Tasks\RetryLater: Rate limited', $this->row(1)['last_error']);

        $this->age(601);
        $this->assertSame(1, $this->work());
        $this->assertSame(['ran', 'ran'], $this->journal->entries);
    }
}
