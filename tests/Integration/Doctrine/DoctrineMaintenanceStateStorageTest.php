<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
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

use function array_shift;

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
     * ZLK-L-1: pod B saved the first state while pod A's transaction was open. A's save meets the key and leaves its
     * transaction usable (PostgreSQL aborts a transaction on a failed INSERT: 25P02).
     */
    public function testFirstSaveInsideAnOpenTransactionMeetsAnotherPodsRow(): void
    {
        $other = TestDatabase::connect(TestDatabase::params($this->baseDir . '/maintenance.sqlite'));
        $podA  = new DoctrineMaintenanceStateStorage($this->connection);

        $this->connection->beginTransaction();
        self::assertFalse($podA->load()->isEnabled());
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // SQLite has one writer: pod B's row is there before A writes.
            $this->connection->rollBack();
            (new DoctrineMaintenanceStateStorage($other))->save((new MaintenanceState())->withMessage('B'));
            $this->connection->beginTransaction();
        } else {
            (new DoctrineMaintenanceStateStorage($other))->save((new MaintenanceState())->withMessage('B'));
        }

        $podA->save((new MaintenanceState())->withEnabled(true)->withMessage('A'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . MaintenanceModeSchema::STATE_TABLE), 'The transaction is still usable.');
        $this->connection->commit();

        self::assertSame('A', (new DoctrineMaintenanceStateStorage($other))->load()->getMessage());
        $other->close();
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
