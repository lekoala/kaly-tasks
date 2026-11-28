<?php

declare(strict_types=1);

use Kaly\Tasks\Connection\PdoConnection;

require __DIR__ . '/bootstrap.php';

$pdo = benchConnect();
$store = benchStore(new PdoConnection($pdo));
foreach ($store->schema() as $statement) {
    $pdo->exec(str_replace('CREATE TABLE ', 'CREATE TEMP TABLE ', $statement));
}

$table = 'pg_temp.' . BENCH_TABLE;
$pdo->exec("INSERT INTO {$table} (queue, name, payload, available_at)
    SELECT CASE WHEN n % 100 = 0 THEN 'sparse' ELSE 'queue-' || (n % 10) END,
        'bench.task', '{}', now() - n * INTERVAL '1 millisecond'
    FROM generate_series(1, 300000) AS rows(n)");
$pdo->exec("ANALYZE {$table}");

foreach ([
    'single' => ['queue-1'],
    'multiple' => ['queue-1', 'queue-2', 'queue-3'],
    'sparse' => ['empty', 'sparse'],
    'empty' => ['empty', 'missing'],
] as $scenario => $queues) {
    $timings = [];
    for ($i = 0; $i < 200; $i++) {
        $start = hrtime(true);
        $task = $store->reserve($queues, 'bench', 60);
        $timings[] = (hrtime(true) - $start) / 1_000_000;
        $matches = $scenario === 'empty' ? $task === null : $task !== null && in_array($task->queue, $queues, true);
        if (!$matches) {
            throw new RuntimeException("Unexpected reservation result for {$scenario}");
        }
    }
    sort($timings);
    printf("%-10s p50 %7.3f ms   p95 %7.3f ms\n", $scenario, $timings[99], $timings[189]);
}
