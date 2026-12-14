# Changelog

## Unreleased

- **Breaking:** `TaskStore` now covers dispatch and worker operations.
  Type administration code against `TaskStoreAdmin` for failed-task management,
  statistics and purge. All built-in stores implement both interfaces.
  `schema()` remains available on each built-in store for its own migrations.
- **Breaking:** the worker's `IdleWaiter` protocol and
  `PostgresTaskStore::nextDueInMs()` are internal. Configure PostgreSQL
  notifications through `PostgresNotifyWaiter::fromDsn()`.
- PostgreSQL reserves across multiple queues with one indexed lookup per queue.
  It picks the earliest unlocked candidate by availability and ID in a single
  statement. The notification waiter uses the same index to find the next
  scheduled task. Existing PostgreSQL queues already have the required index.
- Run CI weekly with freshly resolved dependencies and include an experimental
  PHP 8.6 build. Fix the PHPUnit mock expectation for recent PHPStan versions.
- Use kaly-di 0.7 in tests and examples, move development tasks from Composer
  scripts to the root `Makefile`, and keep the tree compatible with current
  Mago tooling.

## 0.8.0 - 2026-11-19

- Add opt-in PostgreSQL `LISTEN/NOTIFY` support for low-latency workers. Pass a
  `PostgresNotifyWaiter` as the optional `Worker` `waiter` argument to wake on
  commit instead of sleeping for `WorkerOptions::$sleepMs`. An idle task can
  start in milliseconds rather than up to a second later.
- Add `PostgresTaskStore::notificationSchema()` and
  `dropNotificationSchema()` for migrations. They install or remove an
  `AFTER INSERT OR UPDATE` trigger on the task table, without changing the
  table or its indexes. `notificationChannel()` hashes the table name into a
  channel, so schema separators cannot collide and applications sharing a
  database do not wake each other, and `notificationsEnabled()` reports whether
  the trigger is installed.
- Add `PostgresTaskStore::nextDueInMs()`: the waiter uses it to wake at the
  next `available_at`, so deferred tasks, retries and multi-queue workers do
  not wait for the fallback.
- Add the `IdleWaiter` contract (`start()`, `wait()`, `stop()`, `close()`) and
  `PostgresNotifyWaiter::fromDsn()`. The waiter owns a dedicated listener
  connection, a five second fallback, a 250 ms blocking slice and notification
  draining, so a burst does not cost one reservation per commit.
- `Worker::stop()` interrupts an idle wait, and SIGTERM latency is bounded by
  the waiter's slice. `stopWhenEmpty` disables the waiter; `sleepMs` is
  ignored when one is present.
- The trigger notifies only after commit, and only when a row is inserted as
  pending, becomes pending, or changes `available_at`/`queue` while pending.
  Rollbacks, deduplicated inserts and `complete()` send nothing; `release()`
  and lease recovery do.
- `pg_notify()` cannot run in a prepared transaction: installing the trigger
  makes `PREPARE TRANSACTION` fail for a transaction that inserts, releases,
  recovers or manually retries a task. Applications using two-phase commit (XA)
  must enqueue outside the prepared transaction or leave the trigger uninstalled.
- A lost listener logs a warning and forces one poll. If the reconnect fails,
  the worker keeps polling at the waiter's fallback pace instead of stopping,
  and retries the subscription on the next wait. The initial subscription
  follows the same rule, so a listener that is momentarily unavailable does not
  prevent the worker from processing tasks. The first wait after a successful
  (re)subscription also forces a poll, so a task committed while unsubscribed is
  not delayed by the fallback.
- `notificationsEnabled()` checks that the trigger exists and is enabled
  (`tgenabled` in `O` or `A`), so a disabled trigger is reported as missing.
- The listener is not part of the application connection pool. With
  transaction-pooling PgBouncer, use a direct or session connection: LISTEN
  does not survive transaction pooling.
- Add `bench/` to reproduce the latency, reservation and statement
  measurements against a local or remote PostgreSQL, and `bench/RESULTS.md`
  for the current reference numbers.

## 0.7.0 - 2026-11-16

- Add `TaskSequenceDispatcher::sequence([...], notBefore: ...)`, implemented by
  `DatabaseTaskDispatcher`, for durable linear sequences on PostgreSQL, SQLite
  and MySQL. Every step is encoded before insertion; the deadline applies to the
  first step. Each successor keeps its queue and starts with fresh attempts.
  Returns `true` for a new insertion or `false` for a deduplicated submission,
  subject to the application's transaction commit.
- **Breaking:** all three stores require a nullable `chain` column, including
  for ordinary tasks. Add `chain JSON` on PostgreSQL, `chain TEXT` on SQLite or
  `chain LONGTEXT` on MySQL; `schema()` only creates new tables. Migrate first,
  upgrade every worker, then enable sequence producers. Old workers can discard
  continuations. Existing rows with `chain = NULL` need no payload migration.
- **Breaking:** PostgreSQL and SQLite stores now require `TransactionalConnection`,
  as MySQL already did. PDO, Doctrine and Cycle adapters already implement it;
  custom connections must implement the pinned, top-level transaction callback.
- **Breaking:** `TaskStore::complete()` must atomically finish the owned step
  and insert its successor, clearing the completed row's continuation. Custom
  stores must persist the flat list in `EncodedTask::$chain` and return its raw
  JSON in `ReservedTask::$chain`, without decoding during reservation. The public
  `Kaly\Tasks\Store\TaskChain` codec encodes and decodes continuations. Steps
  cannot carry deduplication keys or nested continuations.
- Only the first sequence step may deduplicate; its retained key skips the
  entire new submission without replacing the original continuation. The key is
  freed when that first row is purged, even if successors remain active. Later
  deduplicated steps are rejected by the dispatcher before calling the store,
  and by SQL stores for direct insertions.
- Retries, expired-lease recovery and terminal failures retain continuations.
  `retryFailed()` resumes the failed step; deleting or purging it abandons the
  remaining sequence. Business effects still require idempotence.
- The worker validates continuation JSON before invoking the current task.
  Malformed data fails that task without blocking unrelated work, preserving
  the raw JSON for repair before manual retry. Direct completion also rejects
  malformed continuations. Storage and settlement errors still stop the worker.
- MySQL rejects queue names exceeding 255 bytes before insertion, for the first
  step as well as continuations, independently of the SQL strict mode.

## 0.6.0 - 2026-11-14

- **Breaking:** depend on `lekoala/kaly-contracts` `^1.0` instead of
  `lekoala/kaly`. The interfaces keep their namespace (`Kaly\Task\*`), so no
  import or binding changes, and Kaly Tasks no longer follows Kaly minor
  releases. The contracts conflict with Kaly below 0.7. In a Kaly application,
  first update the application's `composer.json` constraints to
  `lekoala/kaly: ^0.7` and `lekoala/kaly-tasks: ^0.6`, then upgrade both together
  with `composer update lekoala/kaly lekoala/kaly-tasks --with-all-dependencies`.
  `composer update` alone does not change the application's version constraints.
- **Breaking:** `Worker` takes an invoker closure instead of `Kaly\Di\Injector`:
  `Closure(callable&object): mixed`, which calls each decoded task with its
  services. With kaly-di, replace `$injector` by `$injector->invoke(...)`.
  Without a container, tasks without services can use
  `static fn(object $task) => $task()`. The invoker is required.
- **Breaking:** `lekoala/kaly-di` is no longer required; it moves to
  `require-dev` and `suggest`. Applications using the Injector keep it through
  their own Kaly dependency or require it directly.
- **Breaking:** `PermanentFailure` and `RetryLater` extend `RuntimeException`
  instead of `Kaly\Ex`, so task failures do not depend on the Kaly framework.
  Catch them by their own class.

## 0.5.0 - 2026-11-14

- Add `Kaly\Tasks\PermanentFailure`: thrown by a running task, it fails the task
  at once, whatever attempts remain.
- Add `Kaly\Tasks\RetryLater`: thrown by a running task, it delays the next
  attempt by the given seconds. The delay replaces the backoff and is not capped
  by `maxDelay`; the task still fails once it exhausts `maxAttempts`. Delays
  outside 0–2147483647 are rejected when the exception is built.
- Add an optional execution wrapper, `Worker::__construct(around: ...)`, called
  with a `Kaly\Tasks\TaskRun` (id, name, queue, attempt, max attempts, decoded
  task) and the invocation. It must run the task exactly once; any exception
  it throws counts as a task failure. It wraps the invocation only, not
  reservation, decoding or settlement.
- **Breaking:** `ReservedTask` carries the task `queue`, after `name`. Custom
  stores must return it from `reserve()`. No schema change.
- Worker log context includes the queue.
- Document retention as a setup step, long tasks and timeout limits, rolling
  deploys of payload changes, and recurring tasks dispatched from several hosts.

## 0.4.0 - 2026-11-13

- Add `WorkerOptions::$prioritizeQueues`. When enabled, the worker reserves
  from each queue in the given order and takes the first available task, so
  earlier queues have strict priority and can starve later ones. Disabled by
  default: each store keeps its current selection policy. No store, SQL or
  schema change.
- A logger that throws no longer changes a task outcome, stops the worker loop
  or prevents the hard timeout from ending the process. Store failures still
  propagate.
- **Breaking:** `TaskStore` requires `stats(?string $queue = null): TaskStats`;
  custom stores must implement it.
- Add `Kaly\Tasks\Store\TaskStats` and queue statistics on all three stores:
  ready, scheduled (retries included), running (expired leases included), failed
  and the oldest pending availability. One aggregate statement per call using
  the store clock, with dates floored to whole UTC seconds. No schema change.
- Document dispatch failure outcomes, lease expiry versus loss of ownership,
  and a versioned-reminder recipe for moving scheduled work without a cancel
  or reschedule API.

## 0.3.0 - 2026-10-26

- **Breaking:** require Kaly `^0.6` for the `ScheduledTaskDispatcher` capability.
  `DatabaseTaskDispatcher` implements it and remains usable as `TaskDispatcher`.
- **Breaking:** `TaskStore::push()` accepts `?DateTimeImmutable $notBefore = null`;
  update custom stores. Deduplicated insertions preserve the existing deadline
  and payload. Scheduling requires no schema migration or additional scheduler.
- Add optional `?DateTimeImmutable $notBefore` to database task dispatch for
  scheduled execution on PostgreSQL, MySQL and SQLite. Dates are normalized to
  UTC; PostgreSQL and MySQL preserve microseconds, while SQLite rounds up to
  whole seconds. SQL time remains authoritative for queue operations.
- Add `MysqlTaskStore` for MySQL 8.0.16+ and Aurora MySQL v3 writer endpoints,
  with short `FOR UPDATE SKIP LOCKED` reservations, UTC database timestamps,
  verbatim payloads and SHA-256 deduplication keys. Queue names and owners are
  limited to 255 bytes. Add MySQL integration, concurrency and transaction
  tests, and a MySQL service to Compose and CI. Reservations poll queues in
  shuffled order through the pending index, preserving availability ordering
  within each queue without locking all ready tasks during a filesort.
- Add `TransactionalConnection`, implemented by PDO, Doctrine and Cycle.
  Its callback runs on a pinned primary connection and commits before returning;
  existing transactions are refused for reservation. Dispatch still joins the
  application's transaction. Existing `Connection` implementations remain valid
  for PostgreSQL and SQLite; MySQL requires `TransactionalConnection`.
- Cycle parameters preserve integer and null types, including MySQL `LIMIT`
  parameters.

## 0.2.0 - 2026-10-23

- **Breaking:** both stores reject NUL bytes in task names, queue names,
  deduplication keys and owner tokens with `InvalidArgumentException` before
  SQL runs. This prevents silent PostgreSQL truncation from dropping distinct
  tasks as duplicates, changing routing or accepting a different owner token.
  SQLite users with NUL bytes in these fields must migrate them before
  upgrading. NUL characters in JSON payloads remain supported.
- Storage failures while settling an undecodable task now propagate and stop
  the worker, without attempting another settlement.
- Decoding rejects non-finite floats, including overflowed JSON numbers in
  nested arrays. Invalid enum backing types consistently raise
  `UnexpectedValueException`.

- **Breaking:** task payloads must be JSON objects, even without constructor
  parameters. Such tasks now encode as `{}`; migrate any stored `[]` payloads
  to `{}` before upgrading.
- **Breaking:** `TaskStore` now requires `schema()` and `deleteFailed()`;
  custom implementations must add them. `failed()` rows include `created_at`
  and `finished_at` as integer Unix timestamps in whole seconds.
- Retry policies reject non-finite multipliers and delays above the SQL integer
  limit. Worker options reject leases above that limit and empty queue names;
  stores also reject empty queue names at reservation.
- Failed tasks can be individually deleted, freeing their deduplication key.
  Documented deduplication results, error retention on retry and running tests
  without PostgreSQL.

## 0.1.0 — 2026-10-16

- `Kaly\Tasks\DatabaseTaskDispatcher` implements `Kaly\Task\TaskDispatcher` on
  a SQL store: a task dispatched on the application connection joins the
  current transaction (transactional outbox), a dedicated database keeps the
  queue out of the application schema.
- `Kaly\Tasks\TaskRegistry` whitelists persistable task types under stable
  names and stores their constructor data as validated JSON. Decoding checks
  every stored value against its declared type, whatever the `strict_types`
  mode, and arrays nested deeper than the JSON limit, recursive ones included,
  are rejected at dispatch. `deduplicateBy` names a non-nullable `string` or
  `int` parameter.
- `Kaly\Tasks\Store\PostgresTaskStore` reserves with `FOR UPDATE SKIP LOCKED`,
  with leases, owner tokens, bounded exponential retries, deduplication keys,
  failed tasks and purge. Payloads are stored as `JSON`, not `JSONB`, so the
  stored text is kept verbatim (key order, `\u0000`). Out-of-range leases,
  delays, limits and retentions are rejected before reaching SQL, and so are
  table names too long for distinct index names. Errors are stored as valid
  UTF-8, bounded to 4 KiB.
- `Kaly\Tasks\Store\SqliteTaskStore` gives the same guarantees on one host:
  a reservation is a single `UPDATE … RETURNING`, so workers run tasks in
  parallel while SQLite serializes the short writes. Requires SQLite 3.38
  through pdo_sqlite: `DoctrineConnection` refuses the `sqlite3` driver, as
  ext-sqlite3 runs a statement again when its rows are fetched (PHP bugs
  #64531 and #81376).
- `Kaly\Tasks\Worker` runs tasks through the Kaly Injector, recovers expired
  leases, recycles itself and handles signals and hard timeouts with
  ext-pcntl. The attempt budget is checked before a task is rebuilt, and the
  rebuild runs under the timeout. A failure, retry or completion settled after
  the lease was lost is logged as a warning.
- Connections for PDO, Doctrine DBAL and Cycle. Every statement runs on the
  primary: the Cycle write driver, the primary of a Doctrine primary/replica
  connection.
