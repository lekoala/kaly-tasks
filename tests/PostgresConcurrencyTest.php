<?php

declare(strict_types=1);

namespace Kaly\Tasks\Tests;

use DateTimeImmutable;
use Kaly\Tasks\EncodedTask;
use Kaly\Tasks\Tests\Engine\OnPostgres;

final class PostgresConcurrencyTest extends ConcurrencyTestCase
{
    use OnPostgres;

    public function testMultiQueueReservationSkipsLockedRowsInGlobalOrder(): void
    {
        $store = $this->store();
        $due = new DateTimeImmutable('2000-01-01 UTC');
        $store->push(new EncodedTask('excluded', 'other', '{}'), $due->modify('-2 seconds'));
        $store->push(new EncodedTask('locked', 'mail', '{}'), $due->modify('-1 second'));
        $store->push(new EncodedTask('first', 'mail', '{}'), $due);
        $store->push(new EncodedTask('second', 'reports', '{}'), $due);
        $store->push(new EncodedTask('future', 'reports', '{}'), new DateTimeImmutable('2100-01-01 UTC'));

        $locker = $this->engine()->connect();
        $locker->beginTransaction();
        try {
            $locker->exec('SELECT id FROM ' . self::TABLE . " WHERE name = 'locked' FOR UPDATE");
            $queues = ['reports', 'empty', 'mail', 'mail'];
            $this->assertSame('first', $store->reserve($queues, 'owner-a', 60)?->name);
            $this->assertSame('second', $store->reserve($queues, 'owner-b', 60)?->name);
            $this->assertNull($store->reserve($queues, 'owner-c', 60));
        } finally {
            $locker->rollBack();
        }

        $this->assertSame('locked', $store->reserve($queues, 'owner-d', 60)?->name);
    }
}
