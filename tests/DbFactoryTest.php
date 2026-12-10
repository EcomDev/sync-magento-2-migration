<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DbFactoryTest extends TestCase
{
    private DbFactory $factory;

    private TestDb $testDb;

    protected function setUp(): void
    {
        $this->factory = new DbFactory();
        $this->testDb = new TestDb($this->factory);
    }

    #[Test]
    public function createsDatabaseConnection(): void
    {
        $connection = $this->createConnection();
        $this->assertInstanceOf(Adapter::class, $connection);
    }

    #[Test]
    public function executesDatabaseQuery(): void
    {
        $this->assertEquals(
            [['1+1' => 2]],
            iterator_to_array($this->createConnection()->query('SELECT 1+1')->execute())
        );
    }

    private function createConnection(): Adapter
    {
        $settings = $this->testDb->getSampleDataSettings();
        return $this->factory->createConnection(
            $settings->host,
            $settings->user,
            $settings->password,
            $settings->database
        );
    }
}
