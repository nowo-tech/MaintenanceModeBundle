<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Unit\Infrastructure;

use Nowo\MaintenanceModeBundle\Infrastructure\Cache\CachedMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class CachedMaintenanceStateStorageTest extends TestCase
{
    public function testMemoIsReusedWithinTheTtlAndReadAgainAfterIt(): void
    {
        $inner  = $this->inner();
        $clock  = new MockClock('2026-12-16 10:00:00');
        $cached = new CachedMaintenanceStateStorage($inner, $clock, 5);

        self::assertFalse($cached->load()->isEnabled());
        $inner->save((new MaintenanceState())->withEnabled(true)); // another pod
        $clock->sleep(4);
        self::assertFalse($cached->load()->isEnabled(), 'Within the ttl the memo is served.');
        $clock->sleep(1);
        self::assertTrue($cached->load()->isEnabled(), 'After ttl seconds the storage is read again.');
        self::assertSame(2, $inner->loads);
    }

    public function testSaveInvalidateAndResetDropTheMemo(): void
    {
        $inner  = $this->inner();
        $cached = new CachedMaintenanceStateStorage($inner, new MockClock('2026-12-16 10:00:00'), 5);

        $cached->load();
        $cached->save((new MaintenanceState())->withEnabled(true));
        self::assertTrue($cached->load()->isEnabled());

        $inner->save(new MaintenanceState());
        $cached->invalidate();
        self::assertFalse($cached->load()->isEnabled());

        $inner->save((new MaintenanceState())->withEnabled(true));
        $cached->reset();
        self::assertTrue($cached->load()->isEnabled());
    }

    public function testZeroTtlReadsTheStorageEveryTime(): void
    {
        $inner  = $this->inner();
        $cached = new CachedMaintenanceStateStorage($inner, new MockClock(), 0, new ArrayAdapter());

        $cached->load();
        $cached->load();

        self::assertSame(2, $inner->loads);
    }

    public function testPoolItemIsSharedAndDroppedOnSave(): void
    {
        $pool  = new ArrayAdapter();
        $inner = $this->inner();
        $podA  = new CachedMaintenanceStateStorage($inner, new MockClock(), 5, $pool);
        $podB  = new CachedMaintenanceStateStorage($inner, new MockClock(), 5, $pool);

        self::assertFalse($podA->load()->isEnabled());
        self::assertFalse($podB->load()->isEnabled());
        self::assertSame(1, $inner->loads, 'The second pod is served by the shared pool item.');

        $podA->save((new MaintenanceState())->withEnabled(true)->withMessage('Upgrading'));
        $state = $podB->load();
        self::assertTrue($state->isEnabled(), 'A shared pool reaches every pod at once.');
        self::assertSame('Upgrading', $state->getMessage());
    }

    private function inner(): MaintenanceStateStorageInterface&InMemoryStateStorage
    {
        return new InMemoryStateStorage();
    }
}

/**
 * @internal
 */
final class InMemoryStateStorage implements MaintenanceStateStorageInterface
{
    public int $loads = 0;

    private MaintenanceState $state;

    public function __construct()
    {
        $this->state = new MaintenanceState();
    }

    public function load(): MaintenanceState
    {
        ++$this->loads;

        return $this->state;
    }

    public function save(MaintenanceState $state): void
    {
        $this->state = $state;
    }
}
