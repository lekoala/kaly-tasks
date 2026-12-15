<?php

declare(strict_types=1);

namespace Kaly\Tasks\Store;

use DateTimeImmutable;
use Kaly\Tasks\EncodedTask;

/**
 * Durable task storage with leases.
 *
 * A task is `pending`, then `running` under a lease held by an owner token,
 * then `done` or `failed`. Settling a task (complete, release, fail) only
 * applies while the caller still owns it: expiry alone does not revoke
 * ownership, but recovery does. Delivery is at least once.
 *
 * Task names, queue names, deduplication keys and owner tokens must not contain
 * NUL bytes: stores reject them with InvalidArgumentException before SQL runs.
 * NUL characters in the JSON payload remain supported through JSON escapes.
 */
interface TaskStore
{
    /**
     * With no date, availability uses the store clock. A pending task is eligible
     * at or after its stored availability, not guaranteed to run at that instant.
     * Stores normalize dates to UTC and round up when precision is limited.
     * Deduplication never changes an existing task's availability or payload.
     * The task may carry a flat continuation; only its first step may deduplicate.
     * Validate the entire continuation before writing anything.
     *
     * @return bool False when a task with the same name and deduplication key is already stored
     */
    public function push(EncodedTask $task, ?DateTimeImmutable $notBefore = null): bool;

    /**
     * Leases the next available task of the given queues to a new owner.
     * Return the stored continuation JSON verbatim, without decoding it: the
     * worker validates it and isolates malformed data as a failed task.
     *
     * @param list<string> $queues
     */
    public function reserve(array $queues, string $owner, int $leaseSeconds): ?ReservedTask;

    /**
     * Atomically marks the owned task done and inserts its next step with the
     * remaining continuation, clearing the completed row's chain. A lost owner
     * changes nothing and returns false. An insertion failure rolls back both
     * writes and propagates. Ordinary tasks need only the completion update.
     * Decode ReservedTask::$chain with TaskChain before completing it; malformed
     * JSON must never be silently discarded. Release, fail, recovery and manual
     * retry preserve the raw continuation, including malformed JSON.
     */
    public function complete(ReservedTask $task): bool;

    /**
     * Makes the task available again after `$delaySeconds` elapsed seconds on the store clock.
     */
    public function release(ReservedTask $task, int $delaySeconds, string $error): bool;

    public function fail(ReservedTask $task, string $error): bool;

    /**
     * Clears ownership and makes running tasks available again when the store
     * clock is strictly past their lease end.
     *
     * @return int The number of recovered tasks
     */
    public function recover(): int;
}
