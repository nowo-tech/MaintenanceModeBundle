<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceHistoryStorageInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function array_map;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * {@see MaintenanceHistoryStorageInterface} on the `maintenance_mode_history` table (since 1.19.0): one INSERT per entry,
 * so concurrent appends from several pods never lose one; list() returns the newest first (highest id). With
 * `storage.history.max_age_days`, each append then prunes the older entries in a separate, best-effort step (after the
 * INSERT committed): the ids found by the indexed `occurred_at` column are deleted by primary key, so a prune never
 * locks a gap a concurrent INSERT needs, and a prune that fails (lock timeout, deadlock) is logged and retried by the
 * next append, never failing the append. Plain DBAL
 * statements; never the host's entity manager. Stateless.
 */
final readonly class DoctrineMaintenanceHistoryStorage implements MaintenanceHistoryStorageInterface
{
    /** Row of the state table that records the history import of the copy command. */
    public const COPY_GUARD_ID = 'history_copied';

    /** Entries deleted at most per prune. */
    public const PRUNE_BATCH = 500;

    private TransactionRunnerInterface $runner;

    private ClockInterface $clock;

    /**
     * @param int|null $maxAgeDays `storage.history.max_age_days`: entries older than this are deleted with each append
     */
    public function __construct(
        private Connection $connection,
        private MaintenanceModeSchema $schema = new MaintenanceModeSchema(),
        ?TransactionRunnerInterface $runner = null,
        private ?int $maxAgeDays = null,
        ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
        $this->clock  = $clock ?? new NativeClock();
    }

    public function append(MaintenanceHistoryEntry $entry): void
    {
        $this->runner->run(function () use ($entry): void {
            $this->insert($entry);
        });

        if ($this->maxAgeDays !== null) {
            $this->prune($this->maxAgeDays);
        }
    }

    /**
     * Deletes the entries older than the retention, at most {@see PRUNE_BATCH} per call, by primary key. Best effort.
     */
    private function prune(int $maxAgeDays): void
    {
        $cutoff = self::utc($this->clock->now()->modify(sprintf('-%d days', $maxAgeDays)));
        $table  = $this->schema->historyTable();

        try {
            $this->runner->run(function () use ($table, $cutoff): void {
                $sql = $this->connection->getDatabasePlatform()->modifyLimitQuery('SELECT id FROM ' . $table . ' WHERE occurred_at < ? ORDER BY id', self::PRUNE_BATCH);
                $ids = array_map(intval(...), $this->connection->fetchFirstColumn($sql, [$cutoff]));
                if ($ids !== []) {
                    $this->connection->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
                }
            });
        } catch (Throwable $failure) {
            $this->logger?->warning('MaintenanceMode: history retention prune failed; the next entry retries it.', ['exception' => $failure]);
        }
    }

    /**
     * `occurred_at` column value: UTC, so string order is time order (retention, any database).
     */
    public static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /**
     * The copy command's history import (since 1.19.0), at most once per database: in one transaction, it inserts the
     * guard row {@see COPY_GUARD_ID} into the state table (a concurrent run waits on that key, then finds it), and
     * appends every entry, oldest first, only when the history table is still empty.
     *
     * @param list<MaintenanceHistoryEntry> $entries
     *
     * @return int|null the entries copied; null when a run already did it, or the table already had entries
     */
    public function importOnce(array $entries): ?int
    {
        try {
            return $this->runner->run(function () use ($entries): ?int {
                $this->connection->insert($this->schema->stateTable(), ['id' => self::COPY_GUARD_ID, 'payload' => '{}']);
                if ($this->count() > 0) {
                    return null;
                }
                foreach ($entries as $entry) {
                    $this->insert($entry);
                }

                return count($entries);
            });
        } catch (Throwable $failure) {
            if (!$failure instanceof UniqueConstraintViolationException) {
                throw $failure;
            }

            return null;
        }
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
            'occurred_at' => self::utc($entry->getOccurredAt()),
            'payload'     => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }
}
