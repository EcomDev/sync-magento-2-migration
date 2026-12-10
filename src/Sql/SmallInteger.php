<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Sql\Ddl\Column\Integer;

class SmallInteger extends Integer
{
    /** @var string */
    protected $type = 'SMALLINT';
}
