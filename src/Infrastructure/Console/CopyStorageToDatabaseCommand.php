<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Console;

use Doctrine\DBAL\Connection;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceHistoryStorageInterface;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_reverse;
use function implode;
use function sprintf;

use const PHP_INT_MAX;

/**
 * `nowo:maintenance-mode:storage:copy-to-database` (since 1.19.0): copies the state file and the history file into the
 * Doctrine backend tables, once. Idempotent and safe when several pods run it at once: the state is inserted only when
 * the database has no state row (never overwritten), and the history is imported in one transaction guarded by a row
 * of the state table ({@see DoctrineMaintenanceHistoryStorage::COPY_GUARD_ID}), only when the history table is empty,
 * so it is never copied twice.
 */
final class CopyStorageToDatabaseCommand extends Command
{
    public const NAME = 'nowo:maintenance-mode:storage:copy-to-database';

    public function __construct(
        private readonly MaintenanceStateStorageInterface $sourceState,
        private readonly MaintenanceHistoryStorageInterface $sourceHistory,
        private readonly DoctrineMaintenanceStateStorage $state,
        private readonly DoctrineMaintenanceHistoryStorage $history,
        private readonly MaintenanceModeSchema $schema,
        private readonly Connection $connection,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Copies the maintenance state and history files into the database tables (idempotent).')
            ->addOption('create-tables', null, InputOption::VALUE_NONE, 'Create the missing tables first (hosts without migrations).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('create-tables') === true) {
            $created = $this->schema->createMissingTables($this->connection);
            $io->writeln($created === [] ? 'Tables: all present.' : sprintf('Tables created: %s.', implode(', ', $created)));
        }

        $stateCopied = $this->state->saveIfAbsent($this->sourceState->load());
        $io->writeln($stateCopied ? 'State: copied.' : 'State: already in the database, left as it is.');

        $historyCopied = $this->history->importOnce(array_reverse($this->sourceHistory->list(PHP_INT_MAX)));
        $io->writeln($historyCopied === null
            ? 'History: already copied, or the database already has entries; nothing copied.'
            : sprintf('History: %d entries copied.', $historyCopied));

        $io->success($stateCopied || $historyCopied > 0 ? 'Maintenance storage copied to the database.' : 'Nothing to copy: the database already holds the maintenance storage.');

        return Command::SUCCESS;
    }
}
