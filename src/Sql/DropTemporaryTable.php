<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Sql\Ddl\DropTable;

class DropTemporaryTable extends DropTable
{
    /** @var array<string, string> */
    protected $specifications = [
        self::TABLE => 'DROP TEMPORARY TABLE %1$s',
    ];
}
