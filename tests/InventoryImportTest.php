<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\DropTableIfExists;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class InventoryImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private InventoryImport $import;

    private StoreImport $storeImport;

    private ProductImport $productImport;

    /** @var list<string> */
    private array $initialSequenceTables = [];

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);
        $this->import = InventoryImport::createFromAdapter($this->connection);
        $this->storeImport = StoreImport::createFromAdapter($this->connection);
        $this->productImport = ProductImport::createFromAdapter($this->connection);
        $this->initialSequenceTables = $this->testDb->listTablesLike('/^sequence_/', $this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|sales_sequence_|catalog_product_|cataloginventory_|inventory_)/', $this->connection),
            $this->connection
        );
    }

    protected function tearDown(): void
    {
        $currentSequenceTables = $this->testDb->listTablesLike('/^sequence_/', $this->connection);
        foreach (array_diff($currentSequenceTables, $this->initialSequenceTables) as $createdTable) {
            $this->connection->getDriver()->getConnection()->execute(
                $this->sql->buildSqlString(new DropTableIfExists($createdTable))
            );
        }

        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsSourcesStocksLinksSalesChannelsAndSourceItems(): void
    {
        $this->seedWebsitesAndProducts();

        $this->import->importSources([
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
            ['source_code' => 'us_warehouse', 'name' => 'US Warehouse', 'enabled' => 1, 'country_id' => 'US', 'postcode' => '10001'],
        ]);
        $this->import->importStocks([
            ['stock_id' => 2, 'name' => 'EU Stock'],
            ['stock_id' => 3, 'name' => 'US Stock'],
        ]);
        $this->import->importSourceStockLinks([
            ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1],
            ['stock_id' => 'US Stock', 'source_code' => 'us_warehouse', 'priority' => 2],
        ]);
        $this->import->importSalesChannels([
            ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 2],
            ['type' => 'website', 'code' => 'us_shop', 'stock_id' => 'US Stock'],
        ]);
        $this->import->importSourceItems([
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 25, 'status' => 1],
            ['source_code' => 'us_warehouse', 'sku' => 'sku-1', 'quantity' => 40, 'status' => 1],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 0, 'status' => 0],
        ]);

        $sources = $this->fetchSelect(
            $this->sql->select('inventory_source')
                ->columns(['source_code', 'name', 'enabled', 'country_id', 'postcode'])
                ->where(['source_code' => ['eu_warehouse', 'us_warehouse']])
                ->order('source_code ASC')
        );
        $this->assertSame([
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
            ['source_code' => 'us_warehouse', 'name' => 'US Warehouse', 'enabled' => 1, 'country_id' => 'US', 'postcode' => '10001'],
        ], $sources);

        $stocks = $this->fetchSelect(
            $this->sql->select('inventory_stock')
                ->columns(['stock_id', 'name'])
                ->where(['stock_id' => [2, 3]])
                ->order('stock_id ASC')
        );
        $this->assertSame([
            ['stock_id' => 2, 'name' => 'EU Stock'],
            ['stock_id' => 3, 'name' => 'US Stock'],
        ], $stocks);

        $links = $this->fetchSelect(
            $this->sql->select('inventory_source_stock_link')
                ->columns(['stock_id', 'source_code', 'priority'])
                ->where(['stock_id' => [2, 3]])
                ->order('stock_id ASC')
        );
        $this->assertSame([
            ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1],
            ['stock_id' => 3, 'source_code' => 'us_warehouse', 'priority' => 2],
        ], $links);

        $channels = $this->fetchSelect(
            $this->sql->select('inventory_stock_sales_channel')
                ->columns(['type', 'code', 'stock_id'])
                ->where(['code' => ['nl_shop', 'us_shop']])
                ->order('code ASC')
        );
        $this->assertSame([
            ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 2],
            ['type' => 'website', 'code' => 'us_shop', 'stock_id' => 3],
        ], $channels);

        $items = $this->fetchSelect(
            $this->sql->select('inventory_source_item')
                ->columns(['source_code', 'sku', 'quantity' => new Expression('CAST(quantity AS SIGNED)'), 'status'])
                ->where(['sku' => ['sku-1', 'sku-2']])
                ->order(['source_code ASC', 'sku ASC'])
        );
        $this->assertSame([
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 25, 'status' => 1],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 0, 'status' => 0],
            ['source_code' => 'us_warehouse', 'sku' => 'sku-1', 'quantity' => 40, 'status' => 1],
        ], $items);
    }

    #[Test]
    public function doesNotModifyCatalogInventoryStockItemOnSourceItemImport(): void
    {
        $this->seedWebsitesAndProducts();

        $this->productImport->importStock([
            ['sku' => 'sku-1', 'stock' => 1, 'qty' => 99, 'in_stock' => 0],
        ], false);

        $this->import->importSources([
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
        ]);
        $this->import->importSourceItems([
            ['source_code' => 'default', 'sku' => 'sku-1', 'quantity' => 42, 'status' => 1],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 15, 'status' => 1],
        ]);

        $this->assertSame([
            ['sku' => 'sku-1', 'stock_id' => 1, 'qty' => 99, 'is_in_stock' => 0],
        ], $this->fetchLegacyStockRows(['sku-1', 'sku-2']));
    }

    #[Test]
    public function ignoresDefaultStockIdOneWhenImportingMsiStocks(): void
    {
        $this->import->importStocks([
            ['stock_id' => 1, 'name' => 'Overwritten Default Stock'],
            ['stock_id' => 2, 'name' => 'EU Stock'],
        ]);

        $stocks = $this->fetchSelect(
            $this->sql->select('inventory_stock')
                ->columns(['stock_id', 'name'])
                ->where(['stock_id' => [1, 2]])
                ->order('stock_id ASC')
        );
        $this->assertSame([
            ['stock_id' => 1, 'name' => 'Default Stock'],
            ['stock_id' => 2, 'name' => 'EU Stock'],
        ], $stocks);
    }

    #[Test]
    public function enforcesMsiGuardrailsForDefaultSourceLinksPriorityAndStatus(): void
    {
        $this->seedWebsitesAndProducts();

        $this->import->importSources([
            ['source_code' => 'default', 'name' => 'Default Source', 'enabled' => 0, 'country_id' => 'US', 'postcode' => '00000'],
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
        ]);
        $this->import->importStocks([
            ['stock_id' => 2, 'name' => 'EU Stock'],
        ]);
        $this->import->importSourceStockLinks([
            ['stock_id' => 1, 'source_code' => 'eu_warehouse', 'priority' => 1],
            ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => -5],
        ]);
        $this->import->importSourceItems([
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 5, 'status' => 7],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 0, 'status' => 0],
        ]);

        $defaultSource = $this->fetchSelect(
            $this->sql->select('inventory_source')
                ->columns(['source_code', 'enabled'])
                ->where(['source_code' => 'default'])
        );
        $this->assertSame([['source_code' => 'default', 'enabled' => 1]], $defaultSource);

        $defaultStockLinks = $this->fetchSelect(
            $this->sql->select('inventory_source_stock_link')
                ->columns(['stock_id', 'source_code'])
                ->where(['stock_id' => 1, 'source_code' => 'eu_warehouse'])
        );
        $this->assertSame([], $defaultStockLinks);

        $customStockLinks = $this->fetchSelect(
            $this->sql->select('inventory_source_stock_link')
                ->columns(['stock_id', 'source_code', 'priority'])
                ->where(['stock_id' => 2, 'source_code' => 'eu_warehouse'])
        );
        $this->assertSame([['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 0]], $customStockLinks);

        $items = $this->fetchSelect(
            $this->sql->select('inventory_source_item')
                ->columns(['sku', 'status'])
                ->where(['source_code' => 'eu_warehouse'])
                ->order('sku ASC')
        );
        $this->assertSame([
            ['sku' => 'sku-1', 'status' => 1],
            ['sku' => 'sku-2', 'status' => 0],
        ], $items);
    }

    #[Test]
    public function importsOptionalSourceColumnsAndPreservesThemOnMinimalCsvUpdate(): void
    {
        $this->import->importSources([
            [
                'source_code' => 'eu_warehouse',
                'name' => 'EU Warehouse',
                'enabled' => 1,
                'country_id' => 'NL',
                'postcode' => '1012AB',
                'description' => 'Primary European hub',
                'latitude' => '52.370216',
                'longitude' => '4.895168',
                'region_id' => '',
                'region' => 'Noord-Holland',
                'city' => 'Amsterdam',
                'street' => 'Damrak 1',
                'contact_name' => 'Logistics Team',
                'email' => 'ops@example.test',
                'phone' => '+31201234567',
                'fax' => '',
                'use_default_carrier_config' => 0,
            ],
        ]);

        // Updating with a legacy 5-column CSV must not wipe optional columns
        $this->import->importSources([
            [
                'source_code' => 'eu_warehouse',
                'name' => 'EU Warehouse Renamed',
                'enabled' => 1,
                'country_id' => 'NL',
                'postcode' => '1012AB',
            ],
        ]);

        $rows = $this->fetchSelect(
            $this->sql->select('inventory_source')
                ->columns(['name', 'description', 'city', 'street', 'email', 'use_default_carrier_config'])
                ->where(['source_code' => 'eu_warehouse'])
        );
        $this->assertSame([
            [
                'name' => 'EU Warehouse Renamed',
                'description' => 'Primary European hub',
                'city' => 'Amsterdam',
                'street' => 'Damrak 1',
                'email' => 'ops@example.test',
                'use_default_carrier_config' => 0,
            ],
        ], $rows);
    }

    #[Test]
    public function preservesPrimaryKeysOnRepeatedInventoryImport(): void
    {
        $this->seedWebsitesAndProducts();

        $run = function (): void {
            $this->import->importSources([
                ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
            ]);
            $this->import->importStocks([
                ['stock_id' => 2, 'name' => 'EU Stock'],
            ]);
            $this->import->importSourceStockLinks([
                ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1],
            ]);
            $this->import->importSalesChannels([
                ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 2],
            ]);
            $this->import->importSourceItems([
                ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 10, 'status' => 1],
            ]);
        };

        $linksSelect = $this->sql->select('inventory_source_stock_link')
            ->columns(['link_id', 'stock_id', 'source_code', 'priority'])
            ->order('link_id ASC');
        $itemsSelect = $this->sql->select('inventory_source_item')
            ->columns(['source_item_id', 'source_code', 'sku', 'status'])
            ->order('source_item_id ASC');

        $run();
        $firstLinks = $this->fetchSelect($linksSelect);
        $firstItems = $this->fetchSelect($itemsSelect);

        $run();

        $this->assertSame($firstLinks, $this->fetchSelect($linksSelect));
        $this->assertSame($firstItems, $this->fetchSelect($itemsSelect));
    }

    #[Test]
    public function ignoresUnknownWebsitesSourcesAndStocks(): void
    {
        $this->seedWebsitesAndProducts();

        $this->import->importSourceStockLinks([
            ['stock_id' => 999, 'source_code' => 'default', 'priority' => 1],
            ['stock_id' => 1, 'source_code' => 'missing_source', 'priority' => 1],
        ]);
        $this->import->importSalesChannels([
            ['type' => 'website', 'code' => 'admin', 'stock_id' => 1],
            ['type' => 'website', 'code' => 'non_existent_ws', 'stock_id' => 1],
            ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 999],
        ]);
        $this->import->importSourceItems([
            ['source_code' => 'missing_source', 'sku' => 'sku-1', 'quantity' => 5, 'status' => 1],
        ]);

        $invalidLinks = $this->fetchSelect(
            $this->sql->select('inventory_source_stock_link')
                ->where(static function (Where $where): void {
                    $where->equalTo('source_code', 'missing_source')
                        ->or->equalTo('stock_id', 999);
                })
        );
        $this->assertSame([], $invalidLinks);

        $invalidChannels = $this->fetchSelect(
            $this->sql->select('inventory_stock_sales_channel')
                ->where(['code' => ['admin', 'non_existent_ws']])
        );
        $this->assertSame([], $invalidChannels);

        $nlChannel = $this->fetchSelect(
            $this->sql->select('inventory_stock_sales_channel')
                ->columns(['type', 'code', 'stock_id'])
                ->where(['code' => 'nl_shop'])
        );
        $this->assertSame([['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 1]], $nlChannel);

        $invalidItems = $this->fetchSelect(
            $this->sql->select('inventory_source_item')
                ->where(['source_code' => 'missing_source'])
        );
        $this->assertSame([], $invalidItems);
    }

    #[Test]
    public function usesDefaultMsiSyncFallbackOnlyWhenInventorySourceItemCsvIsAbsent(): void
    {
        // Case 1: Only stock.csv present -> syncs both cataloginventory_stock_item and default MSI source
        $legacyDir = TestDirectory::create();
        $legacyCsv = new CsvFactory($legacyDir->resolvePath(''));
        $productWriter = $legacyCsv->createWriter('product.csv', ['sku', 'type', 'set']);
        $productWriter->write(['sku' => 'legacy-sku', 'type' => 'simple', 'set' => 'Default']);
        unset($productWriter);
        $stockWriter = $legacyCsv->createWriter('stock.csv', ['sku', 'stock', 'in_stock', 'qty']);
        $stockWriter->write(['sku' => 'legacy-sku', 'stock' => 1, 'in_stock' => 1, 'qty' => 7]);
        unset($stockWriter);

        (new ImportFactory())->create($legacyDir->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $this->assertSame(
            [['source_code' => 'default', 'sku' => 'legacy-sku', 'quantity' => 7, 'status' => 1]],
            $this->fetchSelect(
                $this->sql->select('inventory_source_item')
                    ->columns(['source_code', 'sku', 'quantity' => new Expression('CAST(quantity AS SIGNED)'), 'status'])
                    ->where(['sku' => 'legacy-sku'])
            )
        );

        // Case 2: Both stock.csv and inventory_source_item.csv present -> does NOT duplicate into default source
        $msiDir = TestDirectory::create();
        $msiCsv = new CsvFactory($msiDir->resolvePath(''));
        $productWriter = $msiCsv->createWriter('product.csv', ['sku', 'type', 'set']);
        $productWriter->write(['sku' => 'msi-sku', 'type' => 'simple', 'set' => 'Default']);
        unset($productWriter);
        $stockWriter = $msiCsv->createWriter('stock.csv', ['sku', 'stock', 'in_stock', 'qty']);
        $stockWriter->write(['sku' => 'msi-sku', 'stock' => 1, 'in_stock' => 1, 'qty' => 50]);
        unset($stockWriter);
        $sourceWriter = $msiCsv->createWriter('inventory_source.csv', ['source_code', 'name', 'enabled', 'country_id', 'postcode']);
        $sourceWriter->write(['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB']);
        unset($sourceWriter);
        $itemWriter = $msiCsv->createWriter('inventory_source_item.csv', ['source_code', 'sku', 'quantity', 'status']);
        $itemWriter->write(['source_code' => 'eu_warehouse', 'sku' => 'msi-sku', 'quantity' => 30, 'status' => 1]);
        unset($itemWriter);

        (new ImportFactory())->create($msiDir->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $this->assertSame(
            [['source_code' => 'eu_warehouse', 'sku' => 'msi-sku', 'quantity' => 30, 'status' => 1]],
            $this->fetchSelect(
                $this->sql->select('inventory_source_item')
                    ->columns(['source_code', 'sku', 'quantity' => new Expression('CAST(quantity AS SIGNED)'), 'status'])
                    ->where(['sku' => 'msi-sku'])
            )
        );
        $this->assertSame(
            [['sku' => 'msi-sku', 'stock_id' => 1, 'qty' => 50, 'is_in_stock' => 1]],
            $this->fetchLegacyStockRows(['msi-sku'])
        );
    }

    private function seedWebsitesAndProducts(): void
    {
        $this->storeImport->importStores(
            [
                ['code' => 'nl_shop', 'name' => 'NL Shop', 'sort_order' => 10, 'default_group_code' => 'nl_group', 'is_default' => 0],
                ['code' => 'us_shop', 'name' => 'US Shop', 'sort_order' => 20, 'default_group_code' => 'us_group', 'is_default' => 0],
            ],
            [
                ['code' => 'nl_group', 'website_code' => 'nl_shop', 'name' => 'NL Group', 'root_category_id' => 2, 'default_store_code' => 'nl'],
                ['code' => 'us_group', 'website_code' => 'us_shop', 'name' => 'US Group', 'root_category_id' => 2, 'default_store_code' => 'us'],
            ],
            [
                ['code' => 'nl', 'website_code' => 'nl_shop', 'group_code' => 'nl_group', 'name' => 'Dutch', 'sort_order' => 10, 'is_active' => 1],
                ['code' => 'us', 'website_code' => 'us_shop', 'group_code' => 'us_group', 'name' => 'English', 'sort_order' => 10, 'is_active' => 1],
            ]
        );

        $this->productImport->importProducts([
            ['sku' => 'sku-1', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'sku-2', 'type' => 'simple', 'set' => 'Default'],
        ]);
    }

    /**
     * @param list<string> $skus
     * @return list<array<string, mixed>>
     */
    private function fetchLegacyStockRows(array $skus): array
    {
        $select = $this->sql->select(['stock' => 'cataloginventory_stock_item'])
            ->columns([
                'stock_id',
                'qty' => new Expression('CAST(stock.qty AS SIGNED)'),
                'is_in_stock',
            ])
            ->join(
                ['product' => 'catalog_product_entity'],
                'product.entity_id = stock.product_id',
                ['sku']
            )
            ->where(['product.sku' => $skus])
            ->order('product.sku ASC');

        return array_map(
            static fn (array $row): array => [
                'sku' => (string)$row['sku'],
                'stock_id' => (int)$row['stock_id'],
                'qty' => (int)$row['qty'],
                'is_in_stock' => (int)$row['is_in_stock'],
            ],
            $this->fetchSelect($select)
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSelect(Select $select): array
    {
        return array_values(iterator_to_array(
            $this->sql->prepareStatementForSqlObject($select)->execute()
        ));
    }
}
