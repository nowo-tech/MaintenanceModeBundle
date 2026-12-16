<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Cache;

use Doctrine\DBAL\Connection;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function hash;
use function implode;
use function is_array;
use function is_scalar;

/**
 * State read of the maintenance request listener (since 1.19.0, `storage.state_cache`): the state is read from the
 * storage at most once per `ttl` seconds (at most 5), so a state saved on one pod reaches every pod within `ttl`.
 *
 * - With a PSR-6 pool (`storage.state_cache.pool`): one item per storage (the key is namespaced by a hash of the
 *   connection and table prefix, or of the state file), expiring after `ttl`; save() deletes it, so with a pool shared
 *   by every pod (Redis…) a change is seen by all of them on their next request.
 * - Without a pool: a memo of this worker, expiring after `ttl` by the clock; save() drops it.
 * - A failed read (database down) is remembered for {@see FAILURE_TTL} second and rethrown without reading again, so
 *   an outage does not cost one query per request; the listener still applies `storage.on_error` (fail closed by
 *   default).
 *
 * The memo and the failure are the only mutable state (bounded, never request data); reset() clears them. Writes always
 * go to the storage, and the manager's write paths read the storage directly (never this cache). Every change the
 * manager makes drops this cache in the worker that made it ({@see invalidate()}); the other workers, on this host or
 * another, see it within `ttl`.
 */
final class CachedMaintenanceStateStorage implements MaintenanceStateStorageInterface, ResetInterface
{
    public const CACHE_KEY = 'nowo_maintenance_mode.state';

    public const MAX_TTL = 5;

    /** Seconds a failed read is rethrown without reading the storage again. */
    public const FAILURE_TTL = 1;

    private readonly ClockInterface $clock;

    private readonly string $key;

    private ?MaintenanceState $memo = null;

    private int $memoExpiresAt = 0;

    private ?Throwable $failure = null;

    private int $failureExpiresAt = 0;

    /**
     * @param ClockInterface|null $clock system clock when null (a host without a clock service)
     * @param string $namespace what identifies the storage (connection + table prefix, or the state file): two storages
     *                          sharing one pool never read each other's state
     * @param Connection|null $connection the Doctrine backend's connection: its database identity (driver, host, port,
     *                                    database or file; never the credentials) is hashed into the key too, so two
     *                                    apps with the same connection name and prefix on different databases differ
     */
    public function __construct(
        private readonly MaintenanceStateStorageInterface $inner,
        ?ClockInterface $clock = null,
        private readonly int $ttl = self::MAX_TTL,
        private readonly ?CacheItemPoolInterface $pool = null,
        string $namespace = '',
        ?Connection $connection = null,
    ) {
        $this->clock = $clock ?? new NativeClock();
        if ($connection instanceof Connection) {
            $namespace .= '|' . self::databaseIdentity($connection->getParams());
        }
        $this->key = $namespace === '' ? self::CACHE_KEY : self::CACHE_KEY . '.' . hash('xxh128', $namespace);
    }

    /**
     * Driver, host, port, database name, file or socket of the connection parameters (the primary of a primary /
     * replica connection). Never the user or the password.
     *
     * @param array<array-key, mixed> $params
     */
    public static function databaseIdentity(array $params): string
    {
        if (isset($params['primary']) && is_array($params['primary'])) {
            $params = $params['primary'] + $params;
        }

        $parts = [];
        foreach (['driver', 'driverClass', 'host', 'port', 'dbname', 'path', 'unix_socket', 'memory'] as $name) {
            $value   = $params[$name] ?? null;
            $parts[] = is_scalar($value) ? (string) $value : '';
        }

        return implode('|', $parts);
    }

    public function cacheKey(): string
    {
        return $this->key;
    }

    public function load(): MaintenanceState
    {
        if ($this->ttl <= 0) {
            return $this->inner->load();
        }

        $now = $this->clock->now()->getTimestamp();
        if ($this->failure instanceof Throwable && $now < $this->failureExpiresAt) {
            throw $this->failure;
        }

        try {
            return $this->pool instanceof CacheItemPoolInterface ? $this->loadFromPool($this->pool) : $this->loadFromMemo($now);
        } catch (Throwable $failure) {
            // @igor-ignore - Negative cache of a storage failure (1 s); never request data.
            $this->failure          = $failure;
            $this->failureExpiresAt = $now + self::FAILURE_TTL;

            throw $failure;
        }
    }

    public function save(MaintenanceState $state): void
    {
        $this->inner->save($state);
        $this->invalidate();
    }

    /**
     * Drops the cached state (memo, failure and pool item). Listens to the manager's enabled / disabled / updated
     * events, so the worker that saved a change serves it on its next request.
     */
    public function invalidate(): void
    {
        $this->reset();
        $this->pool?->deleteItem($this->key);
    }

    public function reset(): void
    {
        $this->memo             = null;
        $this->memoExpiresAt    = 0;
        $this->failure          = null;
        $this->failureExpiresAt = 0;
    }

    private function loadFromMemo(int $now): MaintenanceState
    {
        if ($this->memo instanceof MaintenanceState && $now < $this->memoExpiresAt) {
            return $this->memo;
        }

        $state = $this->inner->load();
        // @igor-ignore - Bounded memo of the shared maintenance state (expires after ttl ≤ 5 s); never request data.
        $this->memo          = $state;
        $this->memoExpiresAt = $now + $this->ttl;

        return $state;
    }

    private function loadFromPool(CacheItemPoolInterface $pool): MaintenanceState
    {
        $item   = $pool->getItem($this->key);
        $cached = $item->isHit() ? $item->get() : null;
        if (is_array($cached)) {
            /* @var array<string, mixed> $cached */
            return MaintenanceState::fromArray($cached);
        }

        $state = $this->inner->load();
        $pool->save($item->set($state->toArray())->expiresAfter($this->ttl));

        return $state;
    }
}
