<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MySQL2JSONL\Import\ImportMode;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StoreExportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    private StoreExport $export;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^store/', $this->connection),
            $this->connection
        );

        $this->testDb->importFixture(__DIR__ . '/fixture/store-export', ImportMode::Update, $this->connection);

        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
        $this->export = StoreExport::createFromAdapter($this->connection, $this->csvFactory);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function exportsWebsitesWithDefaultGroupCodeExcludingAdmin(): void
    {
        $this->export->exportWebsites();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('store_website.csv')),
            $this->logicalAnd(
                $this->containsEqual([
                    'code' => 'de_shop',
                    'name' => 'Germany Shop',
                    'sort_order' => '15',
                    'default_group_code' => 'de_group',
                    'is_default' => '0',
                ]),
                $this->callback(
                    static fn (array $rows): bool => !in_array('admin', array_column($rows, 'code'), true)
                )
            )
        );
    }

    #[Test]
    public function exportsStoreGroupsWithWebsiteAndDefaultStoreCodes(): void
    {
        $this->export->exportGroups();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('store_group.csv')),
            $this->containsEqual([
                'code' => 'de_group',
                'website_code' => 'de_shop',
                'name' => 'Germany Store',
                'root_category_id' => '2',
                'default_store_code' => 'de',
            ])
        );
    }

    #[Test]
    public function exportsStoresWithWebsiteAndGroupCodesExcludingAdmin(): void
    {
        $this->export->exportStores();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('store.csv')),
            $this->logicalAnd(
                $this->containsEqual([
                    'code' => 'de',
                    'website_code' => 'de_shop',
                    'group_code' => 'de_group',
                    'name' => 'Deutsch',
                    'sort_order' => '10',
                    'is_active' => '1',
                ]),
                $this->callback(
                    static fn (array $rows): bool => !in_array('admin', array_column($rows, 'code'), true)
                )
            )
        );
    }
}
