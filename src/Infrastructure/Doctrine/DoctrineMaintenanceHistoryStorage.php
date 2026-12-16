<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceHistoryStorageInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;

use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * {@see MaintenanceHistoryStorageInterface} on the `maintenance_mode_history` table (since 1.19.0): one INSERT per entry,
 * so concurrent appends from several pods never lose one; list() returns the newest first (highest id). Plain DBAL
 * statements; never the host's entity manager. Stateless.
 */
final readonly class DoctrineMaintenanceHistoryStorage implements MaintenanceHistoryStorageInterface
{
    private TransactionRunnerInterface $runner;

    public function __construct(
        private Connection $connection,
        private MaintenanceModeSchema $schema = new MaintenanceModeSchema(),
        ?TransactionRunnerInterface $runner = null,
    ) {
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
    }

    public function append(MaintenanceHistoryEntry $entry): void
    {
        $this->runner->run(function () use ($entry): void {
            $this->insert($entry);
        });
    }

    /**
     * Appends every entry, oldest first, in one transaction (the copy command): all of them or none.
     *
     * @param list<MaintenanceHistoryEntry> $entries
     */
    public function appendAll(array $entries): void
    {
        $this->runner->run(function () use ($entries): void {
            foreach ($entries as $entry) {
                $this->insert($entry);
            }
        });
    }

    public function count(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $this->schema->historyTable());
    }

    public function list(int $limit = 50): array
    {
        if ($limit < 1) {
            return [];
        }

        $sql  = $this->connection->getDatabasePlatform()->modifyLimitQuery('SELECT payload FROM ' . $this->schema->historyTable() . ' ORDER BY id DESC', $limit);
        $rows = $this->connection->fetchFirstColumn($sql);

        $entries = [];
        foreach ($rows as $payload) {
            $data = is_string($payload) ? json_decode($payload, true) : null;
            if (!is_array($data)) {
                continue;
            }

            /* @var array<string, mixed> $data */
            $entries[] = MaintenanceHistoryEntry::fromArray($data);
        }

        return $entries;
    }

    private function insert(MaintenanceHistoryEntry $entry): void
    {
        $data = $entry->toArray();
        $this->connection->insert($this->schema->historyTable(), [
            'action'      => $data['action'],
            'occurred_at' => $data['occurred_at'],
            'payload'     => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }
}
