<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Unit\Infrastructure;

use Doctrine\DBAL\DriverManager;
use Nowo\MaintenanceModeBundle\Infrastructure\Cache\CachedMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

    public function testPoolKeyIsNamespacedByTheStorage(): void
    {
        $pool  = new ArrayAdapter();
        $first = new CachedMaintenanceStateStorage($this->inner(), new MockClock(), 5, $pool, 'doctrine:default:');
        $other = new InMemoryStateStorage();
        $other->save((new MaintenanceState())->withEnabled(true));
        $second = new CachedMaintenanceStateStorage($other, new MockClock(), 5, $pool, 'doctrine:default:app_');

        self::assertFalse($first->load()->isEnabled());
        self::assertTrue($second->load()->isEnabled(), 'Two storages sharing one pool never read each other.');
        self::assertNotSame($first->cacheKey(), $second->cacheKey());
        self::assertStringStartsWith(CachedMaintenanceStateStorage::CACHE_KEY . '.', $first->cacheKey());
        self::assertSame(CachedMaintenanceStateStorage::CACHE_KEY, (new CachedMaintenanceStateStorage($this->inner()))->cacheKey());
    }

    /**
     * ZLK-v-L-3: same connection name and prefix, different databases: different keys; credentials never matter.
     */
    public function testTheDatabaseIdentityIsHashedIntoTheKey(): void
    {
        $key = fn (array $params): string => (new CachedMaintenanceStateStorage($this->inner(), null, 5, new ArrayAdapter(), 'doctrine:default:', DriverManager::getConnection($params)))->cacheKey();

        $app1 = ['driver' => 'pdo_sqlite', 'path' => '/srv/app1/data.db'];
        $app2 = ['driver' => 'pdo_sqlite', 'path' => '/srv/app2/data.db'];
        self::assertNotSame($key($app1), $key($app2));
        self::assertSame($key($app1), $key($app1 + ['user' => 'other', 'password' => 'other']));
        self::assertNotSame($key($app1), (new CachedMaintenanceStateStorage($this->inner(), null, 5, new ArrayAdapter(), 'doctrine:default:'))->cacheKey());

        self::assertSame('pdo_pgsql||db1|5432|app|||', CachedMaintenanceStateStorage::databaseIdentity(['driver' => 'pdo_pgsql', 'host' => 'db1', 'port' => 5432, 'dbname' => 'app', 'password' => 'never']));
        self::assertSame('pdo_mysql||primary|||||', CachedMaintenanceStateStorage::databaseIdentity(['driver' => 'pdo_mysql', 'primary' => ['host' => 'primary', 'password' => 'never'], 'replica' => [['host' => 'replica']]]));
    }

    public function testAFailedReadIsRethrownForOneSecondWithoutReadingAgain(): void
    {
        $inner       = $this->inner();
        $inner->fail = true;
        $clock       = new MockClock('2026-12-16 10:00:00');
        $cached      = new CachedMaintenanceStateStorage($inner, $clock, 5);

        foreach ([1, 1] as $expectedLoads) {
            try {
                $cached->load();
                self::fail('The storage is down.');
            } catch (RuntimeException) {
                self::assertSame($expectedLoads, $inner->loads);
            }
        }

        $clock->sleep(1);
        $inner->fail = false;
        self::assertFalse($cached->load()->isEnabled(), 'After one second the storage is read again.');
        self::assertSame(2, $inner->loads);
    }

    public function testWithoutAClockTheSystemClockIsUsed(): void
    {
        $inner  = $this->inner();
        $cached = new CachedMaintenanceStateStorage($inner, null, 5);

        $cached->load();
        $cached->load();

        self::assertSame(1, $inner->loads);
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

    public bool $fail = false;

    public function load(): MaintenanceState
    {
        ++$this->loads;
        if ($this->fail) {
            throw new RuntimeException('database down');
        }

        return $this->state;
    }

    public function save(MaintenanceState $state): void
    {
        $this->state = $state;
    }
}
