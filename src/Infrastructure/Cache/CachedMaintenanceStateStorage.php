<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Cache;

use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

use function is_array;

/**
 * State read of the maintenance request listener (since 1.19.0, `storage.state_cache`): the state is read from the
 * storage at most once per `ttl` seconds (at most 5), so a state saved on one pod reaches every pod within `ttl`.
 *
 * - With a PSR-6 pool (`storage.state_cache.pool`): one item, expiring after `ttl`; save() deletes it, so with a pool
 *   shared by every pod (Redis…) a change is seen by all of them on their next request.
 * - Without a pool: a memo of this worker, expiring after `ttl` by the clock; save() drops it. The memo is the only
 *   mutable state (bounded by `ttl`, never request data) and reset() clears it.
 *
 * Writes always go to the storage, and the manager's write paths read the storage directly (never this cache).
 * Every change the manager makes drops this cache on the host that made it ({@see invalidate()}).
 */
final class CachedMaintenanceStateStorage implements MaintenanceStateStorageInterface, ResetInterface
{
    public const CACHE_KEY = 'nowo_maintenance_mode.state';

    public const MAX_TTL = 5;

    private ?MaintenanceState $memo = null;

    private int $memoExpiresAt = 0;

    public function __construct(
        private readonly MaintenanceStateStorageInterface $inner,
        private readonly ClockInterface $clock,
        private readonly int $ttl = self::MAX_TTL,
        private readonly ?CacheItemPoolInterface $pool = null,
    ) {
    }

    public function load(): MaintenanceState
    {
        if ($this->ttl <= 0) {
            return $this->inner->load();
        }

        if ($this->pool instanceof CacheItemPoolInterface) {
            return $this->loadFromPool($this->pool);
        }

        $now = $this->clock->now()->getTimestamp();
        if ($this->memo instanceof MaintenanceState && $now < $this->memoExpiresAt) {
            return $this->memo;
        }

        $state = $this->inner->load();
        // @igor-ignore - Bounded memo of the shared maintenance state (expires after ttl ≤ 5 s); never request data.
        $this->memo          = $state;
        $this->memoExpiresAt = $now + $this->ttl;

        return $state;
    }

    public function save(MaintenanceState $state): void
    {
        $this->inner->save($state);
        $this->invalidate();
    }

    /**
     * Drops the cached state (memo and pool item). Listens to the manager's enabled / disabled / updated events, so the
     * host that saved a change serves it on its next request; the other hosts within `ttl` (at once with a shared pool).
     */
    public function invalidate(): void
    {
        $this->reset();
        $this->pool?->deleteItem(self::CACHE_KEY);
    }

    public function reset(): void
    {
        $this->memo          = null;
        $this->memoExpiresAt = 0;
    }

    private function loadFromPool(CacheItemPoolInterface $pool): MaintenanceState
    {
        $item   = $pool->getItem(self::CACHE_KEY);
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
