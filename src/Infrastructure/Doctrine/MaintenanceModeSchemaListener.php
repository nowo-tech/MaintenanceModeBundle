<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * ORM `postGenerateSchema` listener (since 1.19.0): adds the Doctrine backend tables to the schema the ORM generates for
 * the entity manager on the configured connection, so `doctrine:migrations:diff` / `doctrine:schema:update` create them
 * and never propose to drop them. Registered only with `storage.backend: doctrine` and doctrine/orm installed.
 */
final readonly class MaintenanceModeSchemaListener
{
    public function __construct(
        private MaintenanceModeSchema $schema,
        private Connection $connection,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        if ($args->getEntityManager()->getConnection() !== $this->connection) {
            return;
        }

        $this->schema->defineSchema($args->getSchema());
    }
}
