<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\DropTableIfExists;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class InventoryExportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private TestDirectory $exportDir;

    private CsvFactory $csvFactory;

    private InventoryExport $export;

    private InventoryImport $import;

    private StoreImport $storeImport;

    /** @var list<string> */
    private array $initialSequenceTables = [];

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->exportDir = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDir->resolvePath(''));
        $this->export = InventoryExport::createFromAdapter($this->connection, $this->csvFactory);
        $this->import = InventoryImport::createFromAdapter($this->connection);
        $this->storeImport = StoreImport::createFromAdapter($this->connection);
        $this->initialSequenceTables = $this->testDb->listTablesLike('/^sequence_/', $this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|sales_sequence_|inventory_)/', $this->connection),
            $this->connection
        );
    }

    protected function tearDown(): void
    {
        $sql = new Sql($this->connection);
        $currentSequenceTables = $this->testDb->listTablesLike('/^sequence_/', $this->connection);
        foreach (array_diff($currentSequenceTables, $this->initialSequenceTables) as $createdTable) {
            $this->connection->getDriver()->getConnection()->execute(
                $sql->buildSqlString(new DropTableIfExists($createdTable))
            );
        }

        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function exportsInventorySourcesToCsv(): void
    {
        $this->seedEuWarehouse();

        $this->export->exportSources();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('inventory_source.csv')),
            $this->logicalAnd(
                $this->containsEqual([
                    'source_code' => 'default',
                    'name' => 'Default Source',
                    'enabled' => '1',
                    'country_id' => 'US',
                    'postcode' => '00000',
                    'description' => 'Default Source',
                    'latitude' => '0.000000',
                    'longitude' => '0.000000',
                    'region_id' => '',
                    'region' => '',
                    'city' => '',
                    'street' => '',
                    'contact_name' => '',
                    'email' => '',
                    'phone' => '',
                    'fax' => '',
                    'use_default_carrier_config' => '1',
                ]),
                $this->containsEqual([
                    'source_code' => 'eu_warehouse',
                    'name' => 'EU Warehouse',
                    'enabled' => '1',
                    'country_id' => 'NL',
                    'postcode' => '1012AB',
                    'description' => '',
                    'latitude' => '',
                    'longitude' => '',
                    'region_id' => '',
                    'region' => '',
                    'city' => 'Amsterdam',
                    'street' => 'Damrak 1',
                    'contact_name' => '',
                    'email' => '',
                    'phone' => '',
                    'fax' => '',
                    'use_default_carrier_config' => '1',
                ])
            )
        );
    }

    #[Test]
    public function exportsInventoryStocksToCsv(): void
    {
        $this->import->importStocks([
            ['stock_id' => 2, 'name' => 'EU Stock'],
        ]);

        $this->export->exportStocks();

        $this->assertEquals(
            [
                ['stock_id' => '1', 'name' => 'Default Stock'],
                ['stock_id' => '2', 'name' => 'EU Stock'],
            ],
            iterator_to_array($this->csvFactory->createReader('inventory_stock.csv'))
        );
    }

    #[Test]
    public function exportsSourceStockLinksToCsv(): void
    {
        $this->seedEuWarehouse();
        $this->import->importStocks([['stock_id' => 2, 'name' => 'EU Stock']]);
        $this->import->importSourceStockLinks([
            ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1],
        ]);

        $this->export->exportSourceStockLinks();

        $this->assertEquals(
            [
                ['stock_id' => '1', 'source_code' => 'default', 'priority' => '1'],
                ['stock_id' => '2', 'source_code' => 'eu_warehouse', 'priority' => '1'],
            ],
            iterator_to_array($this->csvFactory->createReader('inventory_source_stock_link.csv'))
        );
    }

    #[Test]
    public function exportsSalesChannelsToCsv(): void
    {
        $this->storeImport->importStores(
            [['code' => 'eu_shop', 'name' => 'EU Shop', 'sort_order' => 10, 'default_group_code' => 'eu_group', 'is_default' => 0]],
            [['code' => 'eu_group', 'website_code' => 'eu_shop', 'name' => 'EU Group', 'root_category_id' => 2, 'default_store_code' => 'eu']],
            [['code' => 'eu', 'website_code' => 'eu_shop', 'group_code' => 'eu_group', 'name' => 'EU', 'sort_order' => 10, 'is_active' => 1]]
        );
        $this->import->importStocks([['stock_id' => 2, 'name' => 'EU Stock']]);
        $this->import->importSalesChannels([
            ['type' => 'website', 'code' => 'eu_shop', 'stock_id' => 2],
        ]);

        $this->export->exportSalesChannels();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('inventory_stock_sales_channel.csv')),
            $this->logicalAnd(
                $this->containsEqual(['type' => 'website', 'code' => 'base', 'stock_id' => '1']),
                $this->containsEqual(['type' => 'website', 'code' => 'eu_shop', 'stock_id' => '2'])
            )
        );
    }

    #[Test]
    public function exportsSourceItemsToCsv(): void
    {
        $this->seedEuWarehouse();
        $this->import->importSourceItems([
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-eu-1', 'quantity' => 12.5, 'status' => 1],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-eu-2', 'quantity' => 0, 'status' => 0],
        ]);

        $this->export->exportSourceItems();

        $this->assertEquals(
            [
                ['source_code' => 'eu_warehouse', 'sku' => 'sku-eu-1', 'quantity' => '12.5000', 'status' => '1'],
                ['source_code' => 'eu_warehouse', 'sku' => 'sku-eu-2', 'quantity' => '0.0000', 'status' => '0'],
            ],
            iterator_to_array($this->csvFactory->createReader('inventory_source_item.csv'))
        );
    }

    private function seedEuWarehouse(): void
    {
        $this->import->importSources([
            [
                'source_code' => 'eu_warehouse',
                'name' => 'EU Warehouse',
                'enabled' => 1,
                'country_id' => 'NL',
                'postcode' => '1012AB',
                'city' => 'Amsterdam',
                'street' => 'Damrak 1',
            ],
        ]);
    }
}
