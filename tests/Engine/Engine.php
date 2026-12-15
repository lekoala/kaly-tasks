<?php

declare(strict_types=1);

namespace Kaly\Tasks\Tests\Engine;

use DateTimeImmutable;
use Kaly\Tasks\Connection\TransactionalConnection;
use Kaly\Tasks\Store\MysqlTaskStore;
use Kaly\Tasks\Store\PostgresTaskStore;
use Kaly\Tasks\Store\SqliteTaskStore;
use PDO;

/**
 * A database the suites run against. Everything engine-specific in the tests
 * lives here.
 */
interface Engine
{
    /**
     * Opens a new handle on the test database.
     */
    public function connect(): PDO;

    public function store(TransactionalConnection $connection, string $table): MysqlTaskStore|PostgresTaskStore|SqliteTaskStore;

    /**
     * Drops and creates the task table.
     */
    public function reset(PDO $pdo, string $table): void;

    /**
     * Moves every lease, availability and finish time into the past.
     */
    public function age(PDO $pdo, string $table, int $seconds): void;

    /**
     * Pins SQL time for the lifetime of this test connection.
     *
     * @return array{now: DateTimeImmutable, nextTick: DateTimeImmutable}
     */
    public function pinClock(PDO $pdo): array;

    /**
     * Arguments for a worker process to rebuild this engine.
     *
     * @return list<string>
     */
    public function arguments(): array;

    public function cleanUp(): void;
}
