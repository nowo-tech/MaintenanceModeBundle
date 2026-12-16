<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Unit\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchemaListener;
use PHPUnit\Framework\TestCase;

final class MaintenanceModeSchemaListenerTest extends TestCase
{
    public function testAddsTheTablesOnlyForTheConfiguredConnection(): void
    {
        $connection = $this->createStub(Connection::class);
        $listener   = new MaintenanceModeSchemaListener(new MaintenanceModeSchema('app_'), $connection);

        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($this->entityManager($connection), $schema));
        self::assertTrue($schema->hasTable('app_maintenance_mode_state'));
        self::assertTrue($schema->hasTable('app_maintenance_mode_history'));

        // Already present (a second pass): left as it is.
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($this->entityManager($connection), $schema));

        $other = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($this->entityManager($this->createStub(Connection::class)), $other));
        self::assertSame([], $other->getTables());
    }

    private function entityManager(Connection $connection): EntityManagerInterface
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        return $manager;
    }
}
