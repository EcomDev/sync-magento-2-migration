<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ExportFactoryTest extends TestCase
{
    private MagentoExportFactory $factory;

    private TestDirectory $testDirectory;

    private TestDb $testDb;

    protected function setUp(): void
    {
        $this->factory = new MagentoExportFactory();
        $this->testDirectory = TestDirectory::create();
        $this->testDb = new TestDb();
    }

    #[Test]
    public function createdTargetExportDirectory(): void
    {
        $directory = $this->testDirectory->resolvePath('export-target/dir');

        $this->factory->create($directory, $this->testDb->createSampleDataConnection());

        $this->assertDirectoryExists($directory);
    }
}
