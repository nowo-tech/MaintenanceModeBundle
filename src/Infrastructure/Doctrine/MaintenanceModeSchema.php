<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;

/**
 * Tables of the Doctrine storage backend (since 1.19.0), both with the configured `storage.doctrine.table_prefix`:
 *
 * - `maintenance_mode_state`: one row (id `default`) holding the {@see MaintenanceState}
 *   as JSON, the same document as the JSON state file;
 * - `maintenance_mode_history`: one row per history entry, auto-increment id (newest = highest id), the entry as JSON.
 *
 * Stateless.
 */
final readonly class MaintenanceModeSchema
{
    public const STATE_TABLE = 'maintenance_mode_state';

    public const HISTORY_TABLE = 'maintenance_mode_history';

    public function __construct(
        private string $tablePrefix = '',
    ) {
    }

    public function stateTable(): string
    {
        return $this->tablePrefix . self::STATE_TABLE;
    }

    public function historyTable(): string
    {
        return $this->tablePrefix . self::HISTORY_TABLE;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [$this->stateTable(), $this->historyTable()];
    }

    /**
     * Adds the missing tables to a schema (the ORM schema listener, {@see createMissingTables()}).
     */
    public function defineSchema(Schema $schema): void
    {
        if (!$schema->hasTable($this->stateTable())) {
            $table = $schema->createTable($this->stateTable());
            $table->addColumn('id', Types::STRING, ['length' => 32]);
            $table->addColumn('payload', Types::TEXT);
            $table->setPrimaryKey(['id']);
        }

        if (!$schema->hasTable($this->historyTable())) {
            $table = $schema->createTable($this->historyTable());
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
            $table->addColumn('action', Types::STRING, ['length' => 64]);
            $table->addColumn('occurred_at', Types::STRING, ['length' => 32]);
            $table->addColumn('payload', Types::TEXT);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['occurred_at'], $this->historyOccurredAtIndex());
        }
    }

    /**
     * Index of the history retention (prune by `occurred_at`); at most 52 characters with the longest prefix.
     */
    public function historyOccurredAtIndex(): string
    {
        return $this->tablePrefix . 'maintenance_mode_hist_at_idx';
    }

    /**
     * Creates the tables that do not exist yet on that connection (the copy command's `--create-tables`, tests).
     * Hosts with migrations get them from `doctrine:migrations:diff` instead ({@see MaintenanceModeSchemaListener}).
     *
     * @return list<string> the tables created
     */
    public function createMissingTables(Connection $connection): array
    {
        $platform = $connection->getDatabasePlatform();
        $schema   = new Schema();
        $this->defineSchema($schema);
        $manager = $connection->createSchemaManager();

        $created = [];
        foreach ($this->tables() as $name) {
            if ($manager->tablesExist([$name])) {
                continue;
            }
            foreach ($platform->getCreateTableSQL($schema->getTable($name)) as $statement) {
                $connection->executeStatement($statement);
            }
            $created[] = $name;
        }

        return $created;
    }
}
