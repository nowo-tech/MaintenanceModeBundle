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
use function count;
use function implode;
use function sprintf;

use const PHP_INT_MAX;

/**
 * `nowo:maintenance-mode:storage:copy-to-database` (since 1.19.0): copies the state file and the history file into the
 * Doctrine backend tables, once. Idempotent: the state is copied only when the database has no state row, the history
 * only when the history table is empty (all entries in one transaction), so a second run copies nothing.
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

        $stateCopied = false;
        if (!$this->state->exists()) {
            $this->state->save($this->sourceState->load());
            $stateCopied = true;
        }
        $io->writeln($stateCopied ? 'State: copied.' : 'State: already in the database, left as it is.');

        $historyCopied = 0;
        if ($this->history->count() === 0) {
            $entries = array_reverse($this->sourceHistory->list(PHP_INT_MAX));
            $this->history->appendAll($entries);
            $historyCopied = count($entries);
            $io->writeln(sprintf('History: %d entries copied.', $historyCopied));
        } else {
            $io->writeln('History: the database already has entries, nothing copied.');
        }

        $io->success($stateCopied || $historyCopied > 0 ? 'Maintenance storage copied to the database.' : 'Nothing to copy: the database already holds the maintenance storage.');

        return Command::SUCCESS;
    }
}
