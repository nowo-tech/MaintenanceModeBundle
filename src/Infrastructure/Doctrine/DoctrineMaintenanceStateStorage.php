<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Throwable;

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
 * save() is one upsert statement ({@see PlatformUpsert}) in transaction-doctrine's runner (REQ-RUNTIME-003), so two
 * first saves racing never abort a transaction (PostgreSQL 25P02); the last save wins, as with the JSON file. A MySQL /
 * MariaDB deadlock between them is replayed once. Any other lock conflict or a lost connection surfaces as a
 * TransientStorageFailure. Stateless.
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

    /**
     * Inserts the state only when no state row exists (the copy command): false when one was there, or when a
     * concurrent run inserted it first. Never overwrites a state.
     */
    public function saveIfAbsent(MaintenanceState $state): bool
    {
        $payload = json_encode($state->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            $this->runner->run(function () use ($payload): void {
                $this->connection->insert($this->schema->stateTable(), ['id' => self::ROW_ID, 'payload' => $payload]);
            });
        } catch (Throwable $failure) {
            if (!$failure instanceof UniqueConstraintViolationException) {
                throw $failure;
            }

            return false;
        }

        return true;
    }

    public function save(MaintenanceState $state): void
    {
        $payload   = json_encode($state->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $operation = function () use ($payload): void {
            PlatformUpsert::execute($this->connection, $this->schema->stateTable(), ['id' => self::ROW_ID], ['payload' => $payload]);
        };

        // Read before the first run: after a failure the driver may already have ended the caller's transaction.
        $inCallerTransaction = $this->connection->isTransactionActive();

        try {
            $this->runner->run($operation);
        } catch (TransientStorageFailure $failure) {
            // Two first saves racing on MySQL / MariaDB can deadlock on the key gap: the server rolled this one back
            // and it is safe to replay once, unless it ran inside a caller's transaction (that one is lost too).
            if ($inCallerTransaction || !$this->isDeadlock($failure)) {
                throw $failure;
            }

            $this->runner->run($operation);
        }
    }

    private function isDeadlock(Throwable $failure): bool
    {
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof DeadlockException) {
                return true;
            }
        }

        return false;
    }
}
