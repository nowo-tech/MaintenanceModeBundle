<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;

use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * {@see MaintenanceStateStorageInterface} on one database row (`maintenance_mode_state`, id `default`), shared by every
 * host and pod that uses the same database (since 1.19.0). Plain DBAL statements; never the host's entity manager.
 *
 * save() is one write unit in transaction-doctrine's runner (REQ-RUNTIME-003): an UPDATE, and an INSERT when the row does
 * not exist yet; a concurrent first INSERT is caught on the primary key and becomes the UPDATE (the last save wins, as
 * with the JSON file). A lock conflict or lost connection surfaces as a TransientStorageFailure. Stateless.
 */
final readonly class DoctrineMaintenanceStateStorage implements MaintenanceStateStorageInterface
{
    public const ROW_ID = 'default';

    private TransactionRunnerInterface $runner;

    public function __construct(
        private Connection $connection,
        private MaintenanceModeSchema $schema = new MaintenanceModeSchema(),
        ?TransactionRunnerInterface $runner = null,
    ) {
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
    }

    public function load(): MaintenanceState
    {
        $payload = $this->connection->fetchOne('SELECT payload FROM ' . $this->schema->stateTable() . ' WHERE id = ?', [self::ROW_ID]);
        $data    = is_string($payload) ? json_decode($payload, true) : null;

        /* @var array<string, mixed>|null $data */
        return is_array($data) ? MaintenanceState::fromArray($data) : new MaintenanceState();
    }

    /**
     * Whether a state row exists (the copy command never overwrites one).
     */
    public function exists(): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM ' . $this->schema->stateTable() . ' WHERE id = ?', [self::ROW_ID]) !== false;
    }

    public function save(MaintenanceState $state): void
    {
        $payload = json_encode($state->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $table   = $this->schema->stateTable();

        $this->runner->run(function () use ($table, $payload): void {
            // MySQL counts an UPDATE that changes nothing as 0 rows: the INSERT then meets the key and the UPDATE runs again.
            if ($this->connection->executeStatement('UPDATE ' . $table . ' SET payload = ? WHERE id = ?', [$payload, self::ROW_ID]) > 0) {
                return;
            }

            try {
                $this->connection->insert($table, ['id' => self::ROW_ID, 'payload' => $payload]);
            } catch (UniqueConstraintViolationException) {
                $this->connection->executeStatement('UPDATE ' . $table . ' SET payload = ? WHERE id = ?', [$payload, self::ROW_ID]);
            }
        });
    }
}
