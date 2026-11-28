<?php

declare(strict_types=1);

namespace Kaly\Tasks\Store;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kaly\Tasks\Connection\Connection;
use Kaly\Tasks\Connection\TransactionalConnection;
use Kaly\Tasks\EncodedTask;
use LogicException;
use UnexpectedValueException;

/**
 * PostgreSQL task store.
 *
 * Workers reserve with `FOR UPDATE SKIP LOCKED` in a single statement, so any
 * number of them can poll the same table without blocking each other. Leases
 * and delays use the database clock: workers on several hosts share one time
 * authority.
 *
 * Payloads are stored as JSON, not JSONB: the text is kept verbatim, with the
 * key order of PHP arrays and `\u0000` escapes that JSONB would drop or reject.
 */
final readonly class PostgresTaskStore implements TaskStore, TaskStoreAdmin
{
    // 63 bytes minus the longest index suffix, "_pending"
    private const MAX_TABLE_LENGTH = 55;

    public function __construct(
        private TransactionalConnection $connection,
        private string $table = 'kaly_tasks',
    ) {
        if (preg_match('/^(?:[a-z_][a-z0-9_]*\.)?[a-z_][a-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException("Table name '{$table}' must be a lowercase identifier, optionally schema-qualified");
        }
        // PostgreSQL truncates identifiers to 63 bytes: index names must stay distinct
        if (strlen($table) > self::MAX_TABLE_LENGTH) {
            throw new InvalidArgumentException("Table name '{$table}' must be at most " . self::MAX_TABLE_LENGTH . ' characters');
        }
    }

    /**
     * The DDL to create the table, for your migrations.
     *
     * @return list<string>
     */
    public function schema(): array
    {
        $t = $this->table;
        $prefix = str_replace('.', '_', $t);
        return [
            "CREATE TABLE {$t} (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                queue TEXT NOT NULL,
                name TEXT NOT NULL,
                payload JSON NOT NULL,
                chain JSON,
                dedup_key TEXT,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'running', 'done', 'failed')),
                attempts INTEGER NOT NULL DEFAULT 0,
                available_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                owner TEXT,
                lease_until TIMESTAMPTZ,
                last_error TEXT,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                finished_at TIMESTAMPTZ
            )",
            "CREATE INDEX {$prefix}_pending ON {$t} (queue, available_at, id) WHERE status = 'pending'",
            "CREATE INDEX {$prefix}_running ON {$t} (lease_until) WHERE status = 'running'",
            "CREATE INDEX {$prefix}_done ON {$t} (finished_at) WHERE status = 'done'",
            "CREATE INDEX {$prefix}_failed ON {$t} (finished_at) WHERE status = 'failed'",
            "CREATE UNIQUE INDEX {$prefix}_dedup ON {$t} (name, dedup_key) WHERE dedup_key IS NOT NULL",
        ];
    }

    /**
     * The opt-in DDL that notifies listeners when a task becomes available.
     *
     * It changes no table or index: run it through migrations after `schema()`.
     * The function is created in the table's schema when the table is
     * schema-qualified. Dropping the trigger restores plain polling.
     *
     * The trigger calls `pg_notify()`, which cannot run in a prepared
     * transaction: `PREPARE TRANSACTION` fails for a transaction that inserted,
     * released, recovered or retried a task. Do not install it with two-phase
     * commit (XA), or enqueue outside the prepared transaction.
     *
     * @return list<string>
     */
    public function notificationSchema(): array
    {
        $function = $this->notifyFunction();
        $channel = $this->notificationChannel();
        return [
            "CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.status = 'pending' AND (
                    TG_OP = 'INSERT'
                    OR OLD.status IS DISTINCT FROM 'pending'
                    OR OLD.available_at IS DISTINCT FROM NEW.available_at
                    OR OLD.queue IS DISTINCT FROM NEW.queue
                ) THEN
                    PERFORM pg_notify('{$channel}', '');
                END IF;
                RETURN NULL;
            END
            \$\$",
            "DROP TRIGGER IF EXISTS {$this->notifyTrigger()} ON {$this->table}",
            "CREATE TRIGGER {$this->notifyTrigger()} AFTER INSERT OR UPDATE ON {$this->table}
            FOR EACH ROW EXECUTE FUNCTION {$function}()",
        ];
    }

    /**
     * The DDL that removes `notificationSchema()`.
     *
     * @return list<string>
     */
    public function dropNotificationSchema(): array
    {
        return [
            "DROP TRIGGER IF EXISTS {$this->notifyTrigger()} ON {$this->table}",
            "DROP FUNCTION IF EXISTS {$this->notifyFunction()}()",
        ];
    }

    /**
     * The channel `PostgresNotifyWaiter` listens on. It hashes the table name
     * so `schema.table` and `schema_table` never collide, and so two
     * applications sharing a database do not wake each other.
     */
    public function notificationChannel(): string
    {
        // 11 + 40 + 6 = 57 bytes, within the 63 byte identifier limit
        return 'kaly_tasks_' . substr(hash('sha256', $this->table), 0, 40) . '_ready';
    }

    /**
     * Whether `notificationSchema()` is currently installed on the table.
     */
    public function notificationsEnabled(): bool
    {
        $row = $this->connection->fetchAll('SELECT CAST(EXISTS (
                SELECT 1 FROM pg_trigger t
                JOIN pg_class c ON c.oid = t.tgrelid
                WHERE t.tgname = ? AND c.oid = to_regclass(?) AND t.tgenabled IN (\'O\', \'A\')
            ) AS TEXT) AS enabled', [$this->notifyTrigger(), $this->table])[0] ?? null;
        return ($row['enabled'] ?? null) === 'true';
    }

    /**
     * Milliseconds until the earliest pending task of these queues, relative to
     * the database clock. Null when none is pending; zero or less means work is
     * due. This bound keeps a deferred task from waiting for the fallback.
     *
     * @internal Used by PostgresNotifyWaiter
     * @param list<string> $queues
     */
    public function nextDueInMs(array $queues): ?int
    {
        if ($queues === []) {
            throw new InvalidArgumentException('Next due needs at least one queue');
        }
        if (in_array('', $queues, true)) {
            throw new InvalidArgumentException('Next due queue names cannot be empty');
        }
        foreach ($queues as $queue) {
            StoreValues::assertNoNul($queue, 'The queue name');
        }
        $queues = array_values(array_unique($queues));
        $values = $this->queueValues($queues);
        $row = $this->connection->fetchAll("SELECT CEIL(EXTRACT(EPOCH FROM (MIN(head.available_at) - now())) * 1000)::BIGINT AS ms
            FROM (VALUES {$values}) AS subscriptions(queue)
            CROSS JOIN LATERAL (
                SELECT available_at FROM {$this->table}
                WHERE status = 'pending' AND queue = subscriptions.queue
                ORDER BY available_at
                LIMIT 1
            ) AS head", $queues)[0] ?? null;
        $value = $row['ms'] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && is_numeric($value))) {
            throw new UnexpectedValueException('Expected an integer column, got ' . get_debug_type($value));
        }
        return (int) $value;
    }

    public function push(EncodedTask $task, ?DateTimeImmutable $notBefore = null): bool
    {
        return $this->insert($this->connection, $task, $notBefore);
    }

    private function insert(Connection $connection, EncodedTask $task, ?DateTimeImmutable $notBefore = null): bool
    {
        $chain = TaskChain::encode($task->chain);
        StoreValues::assertNoNul($task->name, 'The task name');
        StoreValues::assertNoNul($task->queue, 'The queue name');
        if ($task->deduplicationKey !== null) {
            StoreValues::assertNoNul($task->deduplicationKey, 'The deduplication key');
        }
        return $connection->execute(
            "INSERT INTO {$this->table} (queue, name, payload, dedup_key, chain, available_at) VALUES (?, ?, CAST(? AS JSON), ?, CAST(? AS JSON), COALESCE(CAST(? AS TIMESTAMPTZ), now()))
            ON CONFLICT (name, dedup_key) WHERE dedup_key IS NOT NULL DO NOTHING",
            [
                $task->queue,
                $task->name,
                $task->payload,
                $task->deduplicationKey,
                $chain,
                $notBefore?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            ],
        ) === 1;
    }

    public function reserve(array $queues, string $owner, int $leaseSeconds): ?ReservedTask
    {
        if ($queues === []) {
            throw new InvalidArgumentException('Reserve needs at least one queue');
        }
        if (in_array('', $queues, true)) {
            throw new InvalidArgumentException('Reserve queue names cannot be empty');
        }
        foreach ($queues as $queue) {
            StoreValues::assertNoNul($queue, 'The queue name');
        }
        StoreValues::assertNoNul($owner, 'The owner token');
        StoreValues::assertDuration($leaseSeconds, 'The lease', 1);
        $queues = array_values(array_unique($queues));
        $values = $this->queueValues($queues);
        // Each queue can use the pending index in order. Only the queue heads
        // are sorted globally, and each subquery locks at most one row.
        $row = $this->connection->fetchAll("WITH next AS (
                SELECT head.id
                FROM (VALUES {$values}) AS subscriptions(queue)
                CROSS JOIN LATERAL (
                    SELECT id, available_at FROM {$this->table}
                    WHERE status = 'pending' AND queue = subscriptions.queue AND available_at <= now()
                    ORDER BY available_at, id
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                ) AS head
                ORDER BY head.available_at, head.id
                LIMIT 1
            )
            UPDATE {$this->table} AS t
            SET status = 'running', owner = ?, attempts = t.attempts + 1,
                lease_until = now() + CAST(? AS INTEGER) * INTERVAL '1 second'
            FROM next WHERE t.id = next.id
            RETURNING t.id, t.name, t.queue, CAST(t.payload AS TEXT) AS payload, t.attempts, CAST(t.chain AS TEXT) AS chain", [...$queues, $owner, $leaseSeconds])[0] ?? null;

        return $row === null ? null : StoreValues::reserved($row, $owner);
    }

    /** @param non-empty-list<string> $queues */
    private function queueValues(array $queues): string
    {
        return implode(', ', array_fill(0, count($queues), '(CAST(? AS TEXT))'));
    }

    public function complete(ReservedTask $task): bool
    {
        StoreValues::assertNoNul($task->owner, 'The owner token');
        $chain = TaskChain::decode($task->chain);
        if ($chain === []) {
            return $this->finish($this->connection, $task);
        }
        return $this->connection->transaction(function (Connection $connection) use ($task, $chain): bool {
            if (!$this->finish($connection, $task)) {
                return false;
            }
            $next = $chain[0];
            if (!$this->insert($connection, new EncodedTask($next->name, $next->queue, $next->payload, chain: array_slice($chain, 1)))) {
                throw new LogicException('The next sequence step could not be inserted');
            }
            return true;
        });
    }

    private function finish(Connection $connection, ReservedTask $task): bool
    {
        return $connection->execute(
            "UPDATE {$this->table}
            SET status = 'done', chain = NULL, owner = NULL, lease_until = NULL, last_error = NULL, finished_at = now()
            WHERE id = ? AND owner = ? AND status = 'running'",
            [$task->id, $task->owner],
        ) === 1;
    }

    public function release(ReservedTask $task, int $delaySeconds, string $error): bool
    {
        StoreValues::assertNoNul($task->owner, 'The owner token');
        StoreValues::assertDuration($delaySeconds, 'The retry delay');
        return $this->connection->execute(
            "UPDATE {$this->table}
            SET status = 'pending', owner = NULL, lease_until = NULL, last_error = ?,
                available_at = now() + CAST(? AS INTEGER) * INTERVAL '1 second'
            WHERE id = ? AND owner = ? AND status = 'running'",
            [StoreValues::error($error), $delaySeconds, $task->id, $task->owner],
        ) === 1;
    }

    public function fail(ReservedTask $task, string $error): bool
    {
        StoreValues::assertNoNul($task->owner, 'The owner token');
        return $this->connection->execute(
            "UPDATE {$this->table}
            SET status = 'failed', owner = NULL, lease_until = NULL, last_error = ?, finished_at = now()
            WHERE id = ? AND owner = ? AND status = 'running'",
            [StoreValues::error($error), $task->id, $task->owner],
        ) === 1;
    }

    public function recover(): int
    {
        return $this->connection->execute("UPDATE {$this->table}
            SET status = 'pending', owner = NULL, lease_until = NULL, last_error = 'Lease expired'
            WHERE status = 'running' AND lease_until < now()");
    }

    public function failed(int $limit = 50): array
    {
        StoreValues::assertDuration($limit, 'The limit', 1);
        $rows = $this->connection->fetchAll("SELECT id, queue, name, CAST(payload AS TEXT) AS payload, attempts, last_error,
                FLOOR(EXTRACT(EPOCH FROM created_at))::BIGINT AS created_at,
                FLOOR(EXTRACT(EPOCH FROM finished_at))::BIGINT AS finished_at FROM {$this->table} AS t
            WHERE status = 'failed' ORDER BY t.finished_at DESC, id DESC LIMIT CAST(? AS INTEGER)", [$limit]);
        return array_map(StoreValues::failed(...), $rows);
    }

    public function retryFailed(int $id): bool
    {
        return $this->connection->execute("UPDATE {$this->table}
            SET status = 'pending', attempts = 0, available_at = now(), finished_at = NULL
            WHERE id = ? AND status = 'failed'", [$id]) === 1;
    }

    public function deleteFailed(int $id): bool
    {
        return $this->connection->execute("DELETE FROM {$this->table} WHERE id = ? AND status = 'failed'", [$id]) === 1;
    }

    public function stats(?string $queue = null): TaskStats
    {
        if ($queue === '') {
            throw new InvalidArgumentException('Stats queue name cannot be empty');
        }
        if ($queue !== null) {
            StoreValues::assertNoNul($queue, 'The queue name');
        }
        $filter = $queue === null ? '' : ' AND queue = ?';
        $row = $this->connection->fetchAll(
            "SELECT
            (SELECT COUNT(*) FROM {$this->table} WHERE status = 'pending' AND available_at <= now(){$filter}) AS ready,
            (SELECT COUNT(*) FROM {$this->table} WHERE status = 'pending' AND available_at > now(){$filter}) AS scheduled,
            (SELECT COUNT(*) FROM {$this->table} WHERE status = 'running'{$filter}) AS running,
            (SELECT COUNT(*) FROM {$this->table} WHERE status = 'failed'{$filter}) AS failed,
            (SELECT FLOOR(EXTRACT(EPOCH FROM MIN(available_at)))::BIGINT FROM {$this->table} WHERE status = 'pending'{$filter}) AS earliest_pending_at",
            $queue === null ? [] : array_fill(0, 5, $queue),
        )[0] ?? throw new UnexpectedValueException('Stats query returned no row');

        return StoreValues::stats($row);
    }

    public function purge(int $olderThanSeconds, ?int $failedOlderThanSeconds = null): int
    {
        StoreValues::assertDuration($olderThanSeconds, 'The done retention');
        if ($failedOlderThanSeconds !== null) {
            StoreValues::assertDuration($failedOlderThanSeconds, 'The failed retention');
        }
        $deleted = $this->connection->execute("DELETE FROM {$this->table}
            WHERE status = 'done' AND finished_at < now() - CAST(? AS INTEGER) * INTERVAL '1 second'", [$olderThanSeconds]);
        if ($failedOlderThanSeconds !== null) {
            $deleted += $this->connection->execute("DELETE FROM {$this->table}
                WHERE status = 'failed' AND finished_at < now() - CAST(? AS INTEGER) * INTERVAL '1 second'", [$failedOlderThanSeconds]);
        }
        return $deleted;
    }

    private function notifyTrigger(): string
    {
        $dot = strpos($this->table, '.');
        return ($dot === false ? $this->table : substr($this->table, $dot + 1)) . '_notify';
    }

    private function notifyFunction(): string
    {
        $dot = strpos($this->table, '.');
        if ($dot === false) {
            return $this->table . '_notify';
        }
        return substr($this->table, 0, $dot) . '.' . substr($this->table, $dot + 1) . '_notify';
    }
}
