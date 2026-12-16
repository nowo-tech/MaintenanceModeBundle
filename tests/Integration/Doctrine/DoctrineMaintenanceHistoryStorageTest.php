<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\MockClock;

use function array_map;

#[Group('databases')]
final class DoctrineMaintenanceHistoryStorageTest extends DatabaseTestCase
{
    public function testAppendAndListNewestFirst(): void
    {
        $storage = new DoctrineMaintenanceHistoryStorage($this->connection);
        self::assertSame([], $storage->list());
        self::assertSame(0, $storage->count());

        $storage->append($this->entry('enabled', '10:00', ['source' => 'panel']));
        $storage->append($this->entry('disabled', '10:05'));
        self::assertNull($storage->importOnce([$this->entry('scheduled', '10:10')]), 'The table already has entries.');
        $storage->append($this->entry('scheduled', '10:10'));
        $storage->append($this->entry('enabled', '10:15'));

        self::assertSame(4, $storage->count());
        $list = $storage->list();
        self::assertSame(['enabled', 'scheduled', 'disabled', 'enabled'], array_map(static fn (MaintenanceHistoryEntry $e): string => $e->getAction(), $list));
        self::assertSame('ops', $list[3]->getActor());
        self::assertSame(['source' => 'panel'], $list[3]->getContext());
        self::assertSame('2026-12-16T10:00:00+00:00', $list[3]->toArray()['occurred_at']);

        self::assertCount(2, $storage->list(2));
        self::assertSame('enabled', $storage->list(1)[0]->getAction());
        self::assertSame([], $storage->list(0));
    }

    public function testUnreadableRowsAreSkipped(): void
    {
        $this->connection->insert(MaintenanceModeSchema::HISTORY_TABLE, ['action' => 'enabled', 'occurred_at' => '2026-12-16T10:00:00+00:00', 'payload' => 'not json']);
        $storage = new DoctrineMaintenanceHistoryStorage($this->connection);
        $storage->append($this->entry('disabled', '10:05'));

        self::assertSame(2, $storage->count());
        self::assertCount(1, $storage->list());
    }

    public function testImportOnceRunsOnceEvenAfterTheTableWasEmptied(): void
    {
        $storage = new DoctrineMaintenanceHistoryStorage($this->connection);
        self::assertSame(2, $storage->importOnce([$this->entry('enabled', '10:00'), $this->entry('disabled', '10:05')]));
        self::assertSame(['disabled', 'enabled'], array_map(static fn (MaintenanceHistoryEntry $e): string => $e->getAction(), $storage->list()));

        // A second run (or a concurrent one, which waits on the guard row and then finds it) copies nothing.
        $this->connection->executeStatement('DELETE FROM ' . MaintenanceModeSchema::HISTORY_TABLE);
        self::assertNull((new DoctrineMaintenanceHistoryStorage($this->connection))->importOnce([$this->entry('enabled', '10:00')]));
        self::assertSame(0, $storage->count());
    }

    public function testRetentionDeletesOlderEntriesOnAppend(): void
    {
        $clock   = new MockClock('2026-12-16T10:00:00+01:00');
        $storage = new DoctrineMaintenanceHistoryStorage($this->connection, maxAgeDays: 30, clock: $clock);
        $plain   = new DoctrineMaintenanceHistoryStorage($this->connection);
        $plain->append(new MaintenanceHistoryEntry('enabled', new DateTimeImmutable('2026-11-01T10:00:00+05:00'), 'ops'));
        $plain->append(new MaintenanceHistoryEntry('disabled', new DateTimeImmutable('2026-11-20T10:00:00-03:00'), 'ops'));
        self::assertSame(2, $storage->count());

        $storage->append(new MaintenanceHistoryEntry('updated', new DateTimeImmutable('2026-12-16T10:00:00+00:00'), 'ops'));
        self::assertSame(['updated', 'disabled'], array_map(static fn (MaintenanceHistoryEntry $e): string => $e->getAction(), $storage->list()));
        self::assertSame('2026-11-20T13:00:00+00:00', $this->connection->fetchOne('SELECT occurred_at FROM ' . MaintenanceModeSchema::HISTORY_TABLE . " WHERE action = 'disabled'"), 'Stored in UTC.');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function entry(string $action, string $time, array $context = []): MaintenanceHistoryEntry
    {
        return new MaintenanceHistoryEntry($action, new DateTimeImmutable('2026-12-16T' . $time . ':00+00:00'), 'ops', 'msg', $context);
    }
}
