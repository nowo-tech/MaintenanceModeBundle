<?php

declare(strict_types=1);

/*
 * Pod A of DoctrineMaintenanceStateStorageTest's uncommitted-row race, in its own process (its statements block until
 * the test commits pod B). Argument: "upsert" (the 1.19.0 save) or "legacy" (UPDATE, INSERT, on a unique violation
 * UPDATE again, in one transaction: the save before ZLK-L-1). Prints "saved", or "failed: <exception>".
 */

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Model\MaintenanceState;
use Nowo\MaintenanceModeBundle\Tests\Support\TestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$connection = TestDatabase::connect(TestDatabase::params(''));
$table      = (new MaintenanceModeSchema())->stateTable();
$payload    = (string) json_encode((new MaintenanceState())->withEnabled(true)->withMessage('A')->toArray());

try {
    if (($argv[1] ?? '') === 'legacy') {
        $connection->beginTransaction();
        if ($connection->update($table, ['payload' => $payload], ['id' => DoctrineMaintenanceStateStorage::ROW_ID]) === 0) {
            try {
                $connection->insert($table, ['id' => DoctrineMaintenanceStateStorage::ROW_ID, 'payload' => $payload]);
            } catch (UniqueConstraintViolationException) {
                $connection->update($table, ['payload' => $payload], ['id' => DoctrineMaintenanceStateStorage::ROW_ID]);
            }
        }
        $connection->commit();
    } else {
        (new DoctrineMaintenanceStateStorage($connection))->save((new MaintenanceState())->withEnabled(true)->withMessage('A'));
    }
    echo 'saved';
} catch (Throwable $failure) {
    echo 'failed: ' . $failure::class . ': ' . $failure->getMessage();
}
