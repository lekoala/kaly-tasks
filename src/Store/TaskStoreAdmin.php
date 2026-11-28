<?php

declare(strict_types=1);

namespace Kaly\Tasks\Store;

use InvalidArgumentException;

/**
 * Administrative operations on durable task storage.
 */
interface TaskStoreAdmin
{
    /**
     * Dates are Unix timestamps in whole seconds.
     *
     * @return list<array{id:int,queue:string,name:string,payload:string,attempts:int,error:string|null,created_at:int,finished_at:int}>
     */
    public function failed(int $limit = 50): array;

    /**
     * Makes a failed task available again, with a fresh attempt count.
     * The previous error is kept until the task succeeds or fails again.
     */
    public function retryFailed(int $id): bool;

    /**
     * Deletes a failed task and frees its deduplication key.
     */
    public function deleteFailed(int $id): bool;

    /**
     * Counts tasks by state, for one queue or the whole table.
     *
     * `ready` are pending tasks whose availability is reached, `scheduled` pending
     * tasks due later (retries included), `running` every reserved task, expired
     * leases included. `earliestPendingAt` is the oldest availability among pending
     * tasks, null without one: it is in the past or now when work is already ready.
     *
     * One aggregate statement, under the connection's isolation rules; values may
     * be stale as soon as it returns. Comparisons use the store clock and
     * `earliestPendingAt` is always UTC, floored to whole seconds.
     *
     * @throws InvalidArgumentException On an empty queue name or one containing NUL bytes
     */
    public function stats(?string $queue = null): TaskStats;

    /**
     * Deletes done tasks finished more than `$olderThanSeconds` ago, and failed
     * tasks finished more than `$failedOlderThanSeconds` ago when given.
     *
     * Done and failed tasks keep their deduplication key until purged: the
     * retention is the deduplication window. A failed task is never replaced
     * by a new dispatch with the same key unless deleted or purged.
     *
     * @return int The number of deleted tasks
     */
    public function purge(int $olderThanSeconds, ?int $failedOlderThanSeconds = null): int;
}
