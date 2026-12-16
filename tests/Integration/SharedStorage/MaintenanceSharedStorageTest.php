<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\SharedStorage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use Nowo\MaintenanceModeBundle\Service\MaintenanceManagerInterface;
use Nowo\MaintenanceModeBundle\Tests\Integration\Kernel\MaintenanceTestKernel;
use Nowo\MaintenanceModeBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

use function array_map;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Spec 298 (several pods): two kernels with their own directories share the Doctrine backend, each kept alive through
 * the `http_kernel` service (no services resetter, FrankenPHP worker mode with kernel reset off). Maintenance enabled on
 * one kernel is served by the other within `storage.state_cache.ttl` seconds (at most 5), and on the kernel that saved
 * it on its next request.
 */
#[Group('databases')]
final class MaintenanceSharedStorageTest extends TestCase
{
    private string $baseDir;

    /** @var array<string, mixed> */
    private array $params;

    /** @var list<MaintenanceTestKernel> */
    private array $kernels = [];

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/mm_pods_' . uniqid('', true);
        mkdir($this->baseDir, 0777, true);
        TestDatabase::fresh($this->baseDir . '/shared.sqlite')->close();
        $this->params = TestDatabase::params($this->baseDir . '/shared.sqlite');
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        $this->kernels = [];
        (new Filesystem())->remove($this->baseDir);
    }

    public function testMaintenanceEnabledOnOneKernelReachesTheOtherWithinTheTtl(): void
    {
        $podA = $this->kernel('PodA');
        $podB = $this->kernel('PodB');

        self::assertSame(200, $this->get($podA));
        self::assertSame(200, $this->get($podB));

        $this->manager($podA)->enable('Upgrading the database', 'ops');

        self::assertSame(503, $this->get($podA), 'The kernel that saved the change serves it on its next request.');

        $clockB = $this->clock($podB);
        $clockB->sleep(4);
        // Within the ttl pod B may still serve its last read; never longer.
        self::assertSame(200, $this->get($podB));
        $clockB->sleep(1);
        self::assertSame(503, $this->get($podB), 'After at most ttl (5 s) every kernel is in maintenance.');

        // The history is shared too, and pod B can end the maintenance for every pod.
        self::assertSame(['enable'], array_map(static fn (MaintenanceHistoryEntry $e): string => $e->getAction(), $this->manager($podB)->history()));
        $this->manager($podB)->disable('ops');
        self::assertSame(200, $this->get($podB));
        $this->clock($podA)->sleep(5);
        self::assertSame(200, $this->get($podA));
        self::assertSame(['disable', 'enable'], array_map(static fn (MaintenanceHistoryEntry $e): string => $e->getAction(), $this->manager($podA)->history()));
    }

    public function testZeroTtlReadsTheSharedStateOnEveryRequest(): void
    {
        $podA = $this->kernel('PodC', 0);
        $podB = $this->kernel('PodD', 0);

        self::assertSame(200, $this->get($podB));
        $this->manager($podA)->enable(null, 'ops');
        self::assertSame(503, $this->get($podB));
    }

    private function kernel(string $pod, ?int $ttl = null): MaintenanceTestKernel
    {
        $dir    = $this->baseDir . '/' . $pod;
        $params = $this->params;
        $kernel = new MaintenanceTestKernel($dir, [
            'storage' => [
                'backend'      => 'doctrine',
                'state_file'   => $dir . '/state.json',
                'history_file' => $dir . '/history.jsonl',
                'state_cache'  => ['ttl' => $ttl],
            ],
        ], true, static function (ContainerConfigurator $container) use ($params): void {
            $services = $container->services();
            $services->set('doctrine.dbal.default_connection', Connection::class)
                ->factory([DriverManager::class, 'getConnection'])
                ->args([$params])
                ->public();
            $services->set('clock', MockClock::class)->args(['2026-12-16 10:00:00'])->public();
        }, $pod);
        $kernel->boot();
        $this->kernels[] = $kernel;

        return $kernel;
    }

    private function get(MaintenanceTestKernel $kernel): int
    {
        $httpKernel = $kernel->getContainer()->get('http_kernel');
        self::assertInstanceOf(HttpKernelInterface::class, $httpKernel);
        $request  = Request::create('/');
        $response = $httpKernel->handle($request);
        if ($httpKernel instanceof TerminableInterface) {
            $httpKernel->terminate($request, $response);
        }

        return $response->getStatusCode();
    }

    private function manager(MaintenanceTestKernel $kernel): MaintenanceManagerInterface
    {
        $manager = $this->container($kernel)->get(MaintenanceManagerInterface::class);
        self::assertInstanceOf(MaintenanceManagerInterface::class, $manager);

        return $manager;
    }

    private function clock(MaintenanceTestKernel $kernel): MockClock
    {
        $clock = $this->container($kernel)->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    private function container(MaintenanceTestKernel $kernel): ContainerInterface
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }
}
