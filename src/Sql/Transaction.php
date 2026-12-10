<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Adapter\Driver\ConnectionInterface;
use Laminas\Db\Sql\Sql;

final class Transaction
{
    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(Sql|ConnectionInterface $target, callable $callback): mixed
    {
        $connection = $target instanceof Sql
            ? $target->getAdapter()->getDriver()->getConnection()
            : $target;

        $connection->beginTransaction();
        try {
            $result = $callback();
            $connection->commit();
            return $result;
        } catch (\Throwable $exception) {
            $connection->rollback();
            throw $exception;
        }
    }
}
