<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Doctrine;

use Doctrine\DBAL\Connection;
use Nowo\MaintenanceModeBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Fresh Doctrine backend tables for each test (SQLite file, or MAINTENANCE_MODE_TEST_DATABASE_URL in the Databases CI
 * job).
 */
abstract class DatabaseTestCase extends TestCase
{
    protected string $baseDir;

    protected Connection $connection;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/mm_db_' . uniqid('', true);
        mkdir($this->baseDir, 0777, true);
        $this->connection = TestDatabase::fresh($this->baseDir . '/maintenance.sqlite');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        (new Filesystem())->remove($this->baseDir);
    }
}
