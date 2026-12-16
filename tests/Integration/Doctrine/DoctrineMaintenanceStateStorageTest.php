<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Exception;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

use function array_shift;
use function dirname;
use function trim;
use function usleep;

use const PHP_BINARY;

#[Group('databases')]
final class DoctrineMaintenanceStateStorageTest extends DatabaseTestCase
{
    public function testEmptyTableLoadsTheDefaultState(): void
    {
        $storage = new DoctrineMaintenanceStateStorage($this->connection);

        self::assertFalse($storage->exists());
        self::assertFalse($storage->load()->isEnabled());
    }

    public function testSaveThenLoadFromAnotherConnection(): void
    {
        $storage = new DoctrineMaintenanceStateStorage($this->connection);
        $state   = (new MaintenanceState())
            ->withEnabled(true)
            ->withMessage('Back soon')
            ->withActivatedAt(new DateTimeImmutable('2026-12-16T10:00:00+00:00'));

        $storage->save($state);
        // The same document again: an UPDATE that changes nothing (0 rows on MySQL) must not fail.
        $storage->save($state);

        self::assertTrue($storage->exists());
        $other = new DoctrineMaintenanceStateStorage($this->connection);
        self::assertSame($state->toArray(), $other->load()->toArray());

        $storage->save($state->withEnabled(false));
        self::assertFalse($other->load()->isEnabled());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . MaintenanceModeSchema::STATE_TABLE));
    }

    public function testCorruptedPayloadLoadsTheDefaultState(): void
    {
        $this->connection->insert(MaintenanceModeSchema::STATE_TABLE, ['id' => DoctrineMaintenanceStateStorage::ROW_ID, 'payload' => 'not json']);

        self::assertFalse((new DoctrineMaintenanceStateStorage($this->connection))->load()->isEnabled());
    }

    public function testTablePrefix(): void
    {
        $schema = new MaintenanceModeSchema('app_');
        self::assertSame(['app_maintenance_mode_state', 'app_maintenance_mode_history'], $schema->createMissingTables($this->connection));
        self::assertSame([], $schema->createMissingTables($this->connection));

        $storage = new DoctrineMaintenanceStateStorage($this->connection, $schema);
        $storage->save((new MaintenanceState())->withEnabled(true));

        self::assertTrue($storage->load()->isEnabled());
        self::assertFalse((new DoctrineMaintenanceStateStorage($this->connection))->exists());

        foreach ($schema->tables() as $table) {
            $this->connection->executeStatement('DROP TABLE ' . $table);
        }
    }

    /**
     * ZLK-L-1 / ZLK-v-L-1: pod B's first INSERT is still uncommitted while pod A saves (A, in its own process, blocks on
     * B's key). Once B commits, A's upsert ends as an update, with no error. On PostgreSQL the save before 1.19.0 (UPDATE,
     * INSERT, then UPDATE again on the unique violation, in one transaction) fails here: the unique violation aborts
     * the transaction (25P02), which is why the scenario matters.
     */
    public function testFirstSaveMeetsAnotherPodsUncommittedRow(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite has one writer: no two first saves in flight.');
        }

        self::assertSame('saved', $this->raceAgainstUncommittedRow('upsert'), 'A\'s save succeeds.');
        self::assertSame('A', (new DoctrineMaintenanceStateStorage($this->connection))->load()->getMessage(), 'A ended as an update over B.');

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement('DELETE FROM ' . MaintenanceModeSchema::STATE_TABLE);
            self::assertStringContainsString('25P02', $this->raceAgainstUncommittedRow('legacy'), 'The pre-1.19.0 save fails on PostgreSQL.');
        }
    }

    /**
     * @return string pod A's outcome: "saved" or "failed: …"
     */
    private function raceAgainstUncommittedRow(string $mode): string
    {
        $podB = TestDatabase::connect(TestDatabase::params(''));
        $podB->beginTransaction();
        $podB->insert(MaintenanceModeSchema::STATE_TABLE, ['id' => DoctrineMaintenanceStateStorage::ROW_ID, 'payload' => '{"message":"B"}']);

        $podA = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Support/save_state_child.php', $mode]);
        $podA->setTimeout(60);
        $podA->start();
        usleep(1_500_000); // A reaches B's key and waits.
        self::assertTrue($podA->isRunning(), 'A waits for B.');
        $podB->commit();
        $podB->close();
        $podA->wait();

        return trim($podA->getOutput() . $podA->getErrorOutput());
    }

    public function testSaveIfAbsentNeverOverwrites(): void
    {
        $storage = new DoctrineMaintenanceStateStorage($this->connection);

        self::assertTrue($storage->saveIfAbsent((new MaintenanceState())->withMessage('first')));
        self::assertFalse($storage->saveIfAbsent((new MaintenanceState())->withMessage('second')));
        self::assertSame('first', $storage->load()->getMessage());
    }

    public function testCopyWritesRethrowOtherFailures(): void
    {
        $runner = $this->failingRunner([TransientStorageFailure::fromPrevious(new RuntimeException('down'), 1), TransientStorageFailure::fromPrevious(new RuntimeException('down'), 1)]);
        foreach ([
            fn (): bool => (new DoctrineMaintenanceStateStorage($this->connection, new MaintenanceModeSchema(), $runner))->saveIfAbsent(new MaintenanceState()),
            fn (): ?int => (new DoctrineMaintenanceHistoryStorage($this->connection, new MaintenanceModeSchema(), $runner))->importOnce([]),
        ] as $write) {
            try {
                $write();
                self::fail('A failure other than the key is not "already there".');
            } catch (TransientStorageFailure) {
            }
        }
        self::assertSame(2, $runner->runs);
    }

    public function testADeadlockedFirstSaveIsReplayedOnce(): void
    {
        $runner  = $this->failingRunner([$this->deadlock()]);
        $storage = new DoctrineMaintenanceStateStorage($this->connection, new MaintenanceModeSchema(), $runner);

        $storage->save((new MaintenanceState())->withEnabled(true));

        self::assertSame(2, $runner->runs);
        self::assertTrue($storage->load()->isEnabled());
    }

    /**
     * ZLK-v-L-4: the failure already ended the caller's transaction; the decision uses what was true before the run.
     */
    public function testADeadlockThatEndedTheCallersTransactionIsNotReplayed(): void
    {
        $connection = $this->connection;
        $runner     = new class($connection, $this->deadlock()) implements TransactionRunnerInterface {
            public int $runs = 0;

            public function __construct(private readonly Connection $connection, private readonly TransientStorageFailure $failure)
            {
            }

            public function run(callable $operation): mixed
            {
                ++$this->runs;
                $this->connection->rollBack();

                throw $this->failure;
            }
        };
        $storage = new DoctrineMaintenanceStateStorage($connection, new MaintenanceModeSchema(), $runner);

        $connection->beginTransaction();
        try {
            $storage->save(new MaintenanceState());
            self::fail('No replay.');
        } catch (TransientStorageFailure) {
            self::assertSame(1, $runner->runs);
            self::assertFalse($connection->isTransactionActive());
        }
    }

    public function testOtherFailuresAndDeadlocksInsideACallersTransactionAreNotReplayed(): void
    {
        $runner  = $this->failingRunner([TransientStorageFailure::fromPrevious(new RuntimeException('lock wait timeout'), 1)]);
        $storage = new DoctrineMaintenanceStateStorage($this->connection, new MaintenanceModeSchema(), $runner);
        try {
            $storage->save(new MaintenanceState());
            self::fail('Not a deadlock: no replay.');
        } catch (TransientStorageFailure) {
            self::assertSame(1, $runner->runs);
        }

        $runner  = $this->failingRunner([$this->deadlock()]);
        $storage = new DoctrineMaintenanceStateStorage($this->connection, new MaintenanceModeSchema(), $runner);
        $this->connection->beginTransaction();
        try {
            $storage->save(new MaintenanceState());
            self::fail('Inside the caller\'s transaction: no replay.');
        } catch (TransientStorageFailure) {
            self::assertSame(1, $runner->runs);
        } finally {
            $this->connection->rollBack();
        }
    }

    private function deadlock(): TransientStorageFailure
    {
        return TransientStorageFailure::fromPrevious(new DeadlockException(new class('deadlock') extends Exception implements DriverException {
            public function getSQLState(): string
            {
                return '40001';
            }
        }, null), 1);
    }

    /**
     * @param list<TransientStorageFailure> $failures thrown by the first runs, in order
     */
    private function failingRunner(array $failures): FailingRunner
    {
        return new FailingRunner($failures);
    }
}

/**
 * @internal
 */
final class FailingRunner implements TransactionRunnerInterface
{
    public int $runs = 0;

    /**
     * @param list<TransientStorageFailure> $failures
     */
    public function __construct(private array $failures)
    {
    }

    public function run(callable $operation): mixed
    {
        ++$this->runs;
        $failure = array_shift($this->failures);
        if ($failure instanceof TransientStorageFailure) {
            throw $failure;
        }

        return $operation();
    }
}
