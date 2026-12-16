<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\TransactionContract\TransactionRunnerInterface;
use PHPUnit\Framework\Attributes\Group;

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
     * Two pods save the first state at once: the second INSERT meets the primary key and becomes an UPDATE.
     */
    public function testConcurrentFirstSaveBecomesAnUpdate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('executeStatement')->willReturnOnConsecutiveCalls(0, 1);
        $connection->expects(self::once())->method('insert')->willThrowException(
            new UniqueConstraintViolationException(new class('duplicate key') extends Exception implements DriverException {
                public function getSQLState(): string
                {
                    return '23000';
                }
            }, null),
        );

        $runner = new class implements TransactionRunnerInterface {
            public int $runs = 0;

            public function run(callable $operation): mixed
            {
                ++$this->runs;

                return $operation();
            }
        };

        (new DoctrineMaintenanceStateStorage($connection, new MaintenanceModeSchema(), $runner))->save((new MaintenanceState())->withEnabled(true));

        self::assertSame(1, $runner->runs, 'The whole save is one write unit of the runner.');
    }
}
