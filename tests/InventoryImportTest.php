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
    public function importsInventorySources(): void
    {
        $this->import->importSources([
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
            ['source_code' => 'us_warehouse', 'name' => 'US Warehouse', 'enabled' => 1, 'country_id' => 'US', 'postcode' => '10001'],
        ]);

        $this->assertEquals(
            [
                ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
                ['source_code' => 'us_warehouse', 'name' => 'US Warehouse', 'enabled' => 1, 'country_id' => 'US', 'postcode' => '10001'],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_source')
                    ->columns(['source_code', 'name', 'enabled', 'country_id', 'postcode'])
                    ->where(['source_code' => ['eu_warehouse', 'us_warehouse']])
                    ->order('source_code ASC')
            )
        );
    }

    #[Test]
    public function importsInventoryStocks(): void
    {
        $this->import->importStocks([
            ['stock_id' => 2, 'name' => 'EU Stock'],
            ['stock_id' => 3, 'name' => 'US Stock'],
        ]);

        $this->assertEquals(
            [
                ['stock_id' => 2, 'name' => 'EU Stock'],
                ['stock_id' => 3, 'name' => 'US Stock'],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_stock')
                    ->columns(['stock_id', 'name'])
                    ->where(['stock_id' => [2, 3]])
                    ->order('stock_id ASC')
            )
        );
    }

    #[Test]
    public function importsSourceStockLinksResolvingStockByIdAndName(): void
    {
        $this->seedWarehousesAndStocks();

        $this->import->importSourceStockLinks([
            ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1],
            ['stock_id' => 'US Stock', 'source_code' => 'us_warehouse', 'priority' => 2],
        ]);

        $this->assertEquals(
            [
                ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1],
                ['stock_id' => 3, 'source_code' => 'us_warehouse', 'priority' => 2],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_source_stock_link')
                    ->columns(['stock_id', 'source_code', 'priority'])
                    ->where(['stock_id' => [2, 3]])
                    ->order('stock_id ASC')
            )
        );
    }

    #[Test]
    public function importsSalesChannelsResolvingStockByIdAndName(): void
    {
        $this->seedWebsitesAndProducts();
        $this->seedWarehousesAndStocks();

        $this->import->importSalesChannels([
            ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 2],
            ['type' => 'website', 'code' => 'us_shop', 'stock_id' => 'US Stock'],
        ]);

        $this->assertEquals(
            [
                ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 2],
                ['type' => 'website', 'code' => 'us_shop', 'stock_id' => 3],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_stock_sales_channel')
                    ->columns(['type', 'code', 'stock_id'])
                    ->where(['code' => ['nl_shop', 'us_shop']])
                    ->order('code ASC')
            )
        );
    }

    #[Test]
    public function importsSourceItems(): void
    {
        $this->seedWebsitesAndProducts();
        $this->seedWarehousesAndStocks();

        $this->import->importSourceItems([
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 25, 'status' => 1],
            ['source_code' => 'us_warehouse', 'sku' => 'sku-1', 'quantity' => 40, 'status' => 1],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 0, 'status' => 0],
        ]);

        $this->assertEquals(
            [
                ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 25, 'status' => 1],
                ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 0, 'status' => 0],
                ['source_code' => 'us_warehouse', 'sku' => 'sku-1', 'quantity' => 40, 'status' => 1],
            ],
            $this->fetchSourceItems(['sku-1', 'sku-2'])
        );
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

        $this->assertEquals(
            [['sku' => 'sku-1', 'stock_id' => 1, 'qty' => 99, 'is_in_stock' => 0]],
            $this->fetchLegacyStockRows(['sku-1', 'sku-2'])
        );
    }

    #[Test]
    public function ignoresDefaultStockIdOneWhenImportingMsiStocks(): void
    {
        $this->import->importStocks([
            ['stock_id' => 1, 'name' => 'Overwritten Default Stock'],
            ['stock_id' => 2, 'name' => 'EU Stock'],
        ]);

        $this->assertEquals(
            [
                ['stock_id' => 1, 'name' => 'Default Stock'],
                ['stock_id' => 2, 'name' => 'EU Stock'],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_stock')
                    ->columns(['stock_id', 'name'])
                    ->where(['stock_id' => [1, 2]])
                    ->order('stock_id ASC')
            )
        );
    }

    #[Test]
    public function keepsDefaultSourceEnabledEvenWhenDisabledInInput(): void
    {
        $this->import->importSources([
            ['source_code' => 'default', 'name' => 'Default Source', 'enabled' => 0, 'country_id' => 'US', 'postcode' => '00000'],
        ]);

        $this->assertEquals(
            [['source_code' => 'default', 'enabled' => 1]],
            $this->fetchSelect(
                $this->sql->select('inventory_source')
                    ->columns(['source_code', 'enabled'])
                    ->where(['source_code' => 'default'])
            )
        );
    }

    #[Test]
    public function blocksCustomSourceLinkOnDefaultStockAndClampsNegativePriority(): void
    {
        $this->seedWarehousesAndStocks();

        $this->import->importSourceStockLinks([
            ['stock_id' => 1, 'source_code' => 'eu_warehouse', 'priority' => 1],
            ['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => -5],
        ]);

        $this->assertEquals(
            [['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 0]],
            $this->fetchSelect(
                $this->sql->select('inventory_source_stock_link')
                    ->columns(['stock_id', 'source_code', 'priority'])
                    ->where(['source_code' => 'eu_warehouse'])
                    ->order('stock_id ASC')
            )
        );
    }

    #[Test]
    public function normalizesNonZeroSourceItemStatusToOne(): void
    {
        $this->seedWebsitesAndProducts();
        $this->seedWarehousesAndStocks();

        $this->import->importSourceItems([
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 5, 'status' => 7],
            ['source_code' => 'eu_warehouse', 'sku' => 'sku-2', 'quantity' => 0, 'status' => 0],
        ]);

        $this->assertEquals(
            [
                ['sku' => 'sku-1', 'status' => 1],
                ['sku' => 'sku-2', 'status' => 0],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_source_item')
                    ->columns(['sku', 'status'])
                    ->where(['source_code' => 'eu_warehouse'])
                    ->order('sku ASC')
            )
        );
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

        $this->import->importSources([
            [
                'source_code' => 'eu_warehouse',
                'name' => 'EU Warehouse Renamed',
                'enabled' => 1,
                'country_id' => 'NL',
                'postcode' => '1012AB',
            ],
        ]);

        $this->assertEquals(
            [
                [
                    'name' => 'EU Warehouse Renamed',
                    'description' => 'Primary European hub',
                    'city' => 'Amsterdam',
                    'street' => 'Damrak 1',
                    'email' => 'ops@example.test',
                    'use_default_carrier_config' => 0,
                ],
            ],
            $this->fetchSelect(
                $this->sql->select('inventory_source')
                    ->columns(['name', 'description', 'city', 'street', 'email', 'use_default_carrier_config'])
                    ->where(['source_code' => 'eu_warehouse'])
            )
        );
    }

    #[Test]
    public function preservesPrimaryKeysOnRepeatedInventoryImport(): void
    {
        $this->seedWebsitesAndProducts();

        $run = function (): void {
            $this->import->importSources([
                ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
            ]);
            $this->import->importStocks([['stock_id' => 2, 'name' => 'EU Stock']]);
            $this->import->importSourceStockLinks([['stock_id' => 2, 'source_code' => 'eu_warehouse', 'priority' => 1]]);
            $this->import->importSalesChannels([['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 2]]);
            $this->import->importSourceItems([['source_code' => 'eu_warehouse', 'sku' => 'sku-1', 'quantity' => 10, 'status' => 1]]);
        };

        $linksSelect = $this->sql->select('inventory_source_stock_link')
            ->columns(['link_id', 'stock_id', 'source_code', 'priority'])
            ->order('link_id ASC');
        $itemsSelect = $this->sql->select('inventory_source_item')
            ->columns(['source_item_id', 'source_code', 'sku', 'status'])
            ->order('source_item_id ASC');

        $run();
        $initial = [
            'links' => $this->fetchSelect($linksSelect),
            'items' => $this->fetchSelect($itemsSelect),
        ];

        $run();

        $this->assertEquals(
            $initial,
            [
                'links' => $this->fetchSelect($linksSelect),
                'items' => $this->fetchSelect($itemsSelect),
            ]
        );
    }

    #[Test]
    public function ignoresSourceStockLinksWithUnknownStockOrSource(): void
    {
        $this->import->importSourceStockLinks([
            ['stock_id' => 999, 'source_code' => 'default', 'priority' => 1],
            ['stock_id' => 1, 'source_code' => 'missing_source', 'priority' => 1],
        ]);

        $this->assertEquals(
            [],
            $this->fetchSelect(
                $this->sql->select('inventory_source_stock_link')
                    ->where(static function (Where $where): void {
                        $where->equalTo('source_code', 'missing_source')
                            ->or->equalTo('stock_id', 999);
                    })
            )
        );
    }

    #[Test]
    public function ignoresSalesChannelsWithAdminOrUnknownWebsiteOrStock(): void
    {
        $this->seedWebsitesAndProducts();

        $this->import->importSalesChannels([
            ['type' => 'website', 'code' => 'admin', 'stock_id' => 1],
            ['type' => 'website', 'code' => 'non_existent_ws', 'stock_id' => 1],
            ['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 999],
        ]);

        $this->assertEquals(
            [['type' => 'website', 'code' => 'nl_shop', 'stock_id' => 1]],
            $this->fetchSelect(
                $this->sql->select('inventory_stock_sales_channel')
                    ->columns(['type', 'code', 'stock_id'])
                    ->where(['code' => ['admin', 'non_existent_ws', 'nl_shop']])
            )
        );
    }

    #[Test]
    public function ignoresSourceItemsWithUnknownSource(): void
    {
        $this->seedWebsitesAndProducts();

        $this->import->importSourceItems([
            ['source_code' => 'missing_source', 'sku' => 'sku-1', 'quantity' => 5, 'status' => 1],
        ]);

        $this->assertEquals(
            [],
            $this->fetchSelect(
                $this->sql->select('inventory_source_item')
                    ->where(['source_code' => 'missing_source'])
            )
        );
    }

    #[Test]
    public function syncsDefaultMsiSourceFromLegacyStockWhenSourceItemCsvIsAbsent(): void
    {
        $csvDir = TestDirectory::create();
        $csvFactory = new CsvFactory($csvDir->resolvePath(''));
        $this->writeCsv($csvFactory, 'product.csv', ['sku', 'type', 'set'], [
            ['sku' => 'legacy-sku', 'type' => 'simple', 'set' => 'Default'],
        ]);
        $this->writeCsv($csvFactory, 'stock.csv', ['sku', 'stock', 'in_stock', 'qty'], [
            ['sku' => 'legacy-sku', 'stock' => 1, 'in_stock' => 1, 'qty' => 7],
        ]);

        (new ImportFactory())->create($csvDir->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $this->assertEquals(
            [['source_code' => 'default', 'sku' => 'legacy-sku', 'quantity' => 7, 'status' => 1]],
            $this->fetchSourceItems(['legacy-sku'])
        );
    }

    #[Test]
    public function skipsDefaultMsiSyncFallbackWhenInventorySourceItemCsvIsPresent(): void
    {
        $csvDir = TestDirectory::create();
        $csvFactory = new CsvFactory($csvDir->resolvePath(''));
        $this->writeCsv($csvFactory, 'product.csv', ['sku', 'type', 'set'], [
            ['sku' => 'msi-sku', 'type' => 'simple', 'set' => 'Default'],
        ]);
        $this->writeCsv($csvFactory, 'stock.csv', ['sku', 'stock', 'in_stock', 'qty'], [
            ['sku' => 'msi-sku', 'stock' => 1, 'in_stock' => 1, 'qty' => 50],
        ]);
        $this->writeCsv($csvFactory, 'inventory_source.csv', ['source_code', 'name', 'enabled', 'country_id', 'postcode'], [
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
        ]);
        $this->writeCsv($csvFactory, 'inventory_source_item.csv', ['source_code', 'sku', 'quantity', 'status'], [
            ['source_code' => 'eu_warehouse', 'sku' => 'msi-sku', 'quantity' => 30, 'status' => 1],
        ]);

        (new ImportFactory())->create($csvDir->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $this->assertEquals(
            [
                'msi' => [['source_code' => 'eu_warehouse', 'sku' => 'msi-sku', 'quantity' => 30, 'status' => 1]],
                'legacy' => [['sku' => 'msi-sku', 'stock_id' => 1, 'qty' => 50, 'is_in_stock' => 1]],
            ],
            [
                'msi' => $this->fetchSourceItems(['msi-sku']),
                'legacy' => $this->fetchLegacyStockRows(['msi-sku']),
            ]
        );
    }

    private function seedWarehousesAndStocks(): void
    {
        $this->import->importSources([
            ['source_code' => 'eu_warehouse', 'name' => 'EU Warehouse', 'enabled' => 1, 'country_id' => 'NL', 'postcode' => '1012AB'],
            ['source_code' => 'us_warehouse', 'name' => 'US Warehouse', 'enabled' => 1, 'country_id' => 'US', 'postcode' => '10001'],
        ]);
        $this->import->importStocks([
            ['stock_id' => 2, 'name' => 'EU Stock'],
            ['stock_id' => 3, 'name' => 'US Stock'],
        ]);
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
     * @param list<string> $headers
     * @param list<array<string, mixed>> $rows
     */
    private function writeCsv(CsvFactory $csvFactory, string $fileName, array $headers, array $rows): void
    {
        $writer = $csvFactory->createWriter($fileName, $headers);
        foreach ($rows as $row) {
            $writer->write($row);
        }
    }

    /**
     * @param list<string> $skus
     * @return list<array<string, mixed>>
     */
    private function fetchSourceItems(array $skus): array
    {
        return $this->fetchSelect(
            $this->sql->select('inventory_source_item')
                ->columns(['source_code', 'sku', 'quantity' => new Expression('CAST(quantity AS SIGNED)'), 'status'])
                ->where(['sku' => $skus])
                ->order(['source_code ASC', 'sku ASC'])
        );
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
