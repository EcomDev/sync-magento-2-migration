<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Adapter\Platform\Mysql;
use Laminas\Db\Sql\TableIdentifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DropTableTest extends TestCase
{
    private Mysql $platform;

    protected function setUp(): void
    {
        $this->platform = new Mysql();
    }

    #[Test]
    public function generatesDropTableIfExistsSql(): void
    {
        $dropTable = new DropTableIfExists('sample_table');

        $this->assertSame('DROP TABLE IF EXISTS `sample_table`', $dropTable->getSqlString($this->platform));
    }

    #[Test]
    public function generatesDropTemporaryTableSql(): void
    {
        $dropTable = new DropTemporaryTable('temp_table');

        $this->assertSame('DROP TEMPORARY TABLE `temp_table`', $dropTable->getSqlString($this->platform));
    }

    #[Test]
    public function generatesDropTemporaryTableIfExistsSql(): void
    {
        $dropTable = new DropTemporaryTableIfExists('temp_table');

        $this->assertSame('DROP TEMPORARY TABLE IF EXISTS `temp_table`', $dropTable->getSqlString($this->platform));
    }

    #[Test]
    public function supportsSchemaQualifiedTableIdentifier(): void
    {
        $dropTable = new DropTemporaryTableIfExists(new TableIdentifier('sample_table', 'magento'));

        $this->assertSame(
            'DROP TEMPORARY TABLE IF EXISTS `magento`.`sample_table`',
            $dropTable->getSqlString($this->platform)
        );
    }
}
