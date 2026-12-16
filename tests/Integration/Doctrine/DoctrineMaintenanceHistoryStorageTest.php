<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use PHPUnit\Framework\Attributes\Group;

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
        $storage->appendAll([$this->entry('scheduled', '10:10'), $this->entry('enabled', '10:15')]);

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

    /**
     * @param array<string, mixed> $context
     */
    private function entry(string $action, string $time, array $context = []): MaintenanceHistoryEntry
    {
        return new MaintenanceHistoryEntry($action, new DateTimeImmutable('2026-12-16T' . $time . ':00+00:00'), 'ops', 'msg', $context);
    }
}
