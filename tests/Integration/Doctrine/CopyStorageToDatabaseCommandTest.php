<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Nowo\MaintenanceModeBundle\Infrastructure\Console\CopyStorageToDatabaseCommand;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\FilesystemMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Storage\FilesystemMaintenanceStateStorage;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;

#[Group('databases')]
final class CopyStorageToDatabaseCommandTest extends DatabaseTestCase
{
    public function testCopyIsIdempotent(): void
    {
        $sourceState   = new FilesystemMaintenanceStateStorage($this->baseDir . '/state.json');
        $sourceHistory = new FilesystemMaintenanceHistoryStorage($this->baseDir . '/history.jsonl');
        $sourceState->save((new MaintenanceState())->withEnabled(true)->withMessage('Upgrading'));
        $sourceHistory->append(new MaintenanceHistoryEntry('enabled', new DateTimeImmutable('2026-12-16T10:00:00+00:00'), 'ops'));
        $sourceHistory->append(new MaintenanceHistoryEntry('updated', new DateTimeImmutable('2026-12-16T10:05:00+00:00'), 'ops'));

        $state   = new DoctrineMaintenanceStateStorage($this->connection);
        $history = new DoctrineMaintenanceHistoryStorage($this->connection);
        $tester  = new CommandTester(new CopyStorageToDatabaseCommand($sourceState, $sourceHistory, $state, $history, new MaintenanceModeSchema(), $this->connection));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('State: copied.', $tester->getDisplay());
        self::assertStringContainsString('History: 2 entries copied.', $tester->getDisplay());
        self::assertSame('Upgrading', $state->load()->getMessage());
        self::assertSame(['updated', 'enabled'], array_map(static fn (MaintenanceHistoryEntry $e): string => $e->getAction(), $history->list()));

        // The database moved on; a second run copies nothing and overwrites nothing.
        $state->save($state->load()->withEnabled(false));
        $sourceHistory->append(new MaintenanceHistoryEntry('disabled', new DateTimeImmutable('2026-12-16T10:10:00+00:00')));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('State: already in the database', $tester->getDisplay());
        self::assertStringContainsString('History: already copied, or the database already has entries; nothing copied.', $tester->getDisplay());
        self::assertStringContainsString('Nothing to copy', $tester->getDisplay());
        self::assertFalse($state->load()->isEnabled());
        self::assertSame(2, $history->count());
    }

    public function testCreateTablesCreatesTheMissingOnes(): void
    {
        foreach ((new MaintenanceModeSchema())->tables() as $table) {
            $this->connection->executeStatement('DROP TABLE ' . $table);
        }

        $tester = new CommandTester(new CopyStorageToDatabaseCommand(
            new FilesystemMaintenanceStateStorage($this->baseDir . '/missing.json'),
            new FilesystemMaintenanceHistoryStorage($this->baseDir . '/missing.jsonl'),
            new DoctrineMaintenanceStateStorage($this->connection),
            new DoctrineMaintenanceHistoryStorage($this->connection),
            new MaintenanceModeSchema(),
            $this->connection,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['--create-tables' => true]));
        self::assertStringContainsString('Tables created: maintenance_mode_state, maintenance_mode_history.', $tester->getDisplay());
        self::assertStringContainsString('History: 0 entries copied.', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--create-tables' => true]));
        self::assertStringContainsString('Tables: all present.', $tester->getDisplay());
    }
}
