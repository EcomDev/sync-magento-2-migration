<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Sql;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SampleDataEndToEndTest extends TestCase
{
    private const array SNAPSHOT_TABLE_PREFIXES = [
        'store',
        'core_config_data',
        'directory_currency_rate',
        'tax_',
        'customer_',
        'eav_',
        'catalog_',
        'cataloginventory_',
        'url_',
        'inventory_',
        'sales_sequence_',
        'cms_',
        'downloadable_',
        'rating',
        'review',
    ];

    private const array METRIC_TABLES = [
        'store_website' => 'website_id',
        'store_group' => 'group_id',
        'store' => 'store_id',
        'core_config_data' => 'config_id',
        'directory_currency_rate' => 'rate',
        'tax_class' => 'class_id',
        'tax_calculation_rate' => 'tax_calculation_rate_id',
        'tax_calculation_rule' => 'tax_calculation_rule_id',
        'tax_calculation' => 'tax_calculation_id',
        'customer_group' => 'customer_group_id',
        'eav_attribute' => 'attribute_id',
        'catalog_eav_attribute' => 'attribute_id',
        'eav_attribute_option' => 'option_id',
        'eav_attribute_option_value' => 'value_id',
        'catalog_category_entity' => 'entity_id',
        'cms_block' => 'block_id',
        'cms_page' => 'page_id',
        'catalog_product_entity' => 'entity_id',
        'catalog_product_entity_tier_price' => 'value_id',
        'catalog_product_link' => 'link_id',
        'catalog_product_option' => 'option_id',
        'catalog_product_bundle_option' => 'option_id',
        'catalog_product_bundle_option_value' => 'value_id',
        'catalog_product_bundle_selection' => 'selection_id',
        'catalog_product_super_attribute' => 'product_super_attribute_id',
        'catalog_product_super_link' => 'link_id',
        'catalog_product_relation' => 'parent_id',
        'downloadable_link' => 'link_id',
        'cataloginventory_stock_item' => 'item_id',
        'inventory_stock' => 'stock_id',
        'inventory_source_stock_link' => 'link_id',
        'inventory_source_item' => 'source_item_id',
        'rating' => 'rating_id',
        'rating_option' => 'option_id',
        'rating_store' => 'rating_id',
        'review' => 'review_id',
        'review_detail' => 'detail_id',
        'review_store' => 'review_id',
        'rating_option_vote' => 'value',
        'rating_option_vote_aggregated' => 'percent_approved',
        'review_entity_summary' => 'rating_summary',
    ];

    private static ?TestDirectory $exportDir = null;

    private static ?CsvFactory $exportedCsvFactory = null;

    private TestDb $testDb;

    private Adapter $targetConnection;

    private Sql $targetSql;

    private ImportFactory $importFactory;

    public static function setUpBeforeClass(): void
    {
        $testDb = new TestDb();
        self::$exportDir = TestDirectory::create();
        self::$exportedCsvFactory = new CsvFactory(self::$exportDir->resolvePath(''));

        $export = (new MagentoExportFactory())->create(
            self::$exportDir->resolvePath(''),
            $testDb->createSampleDataConnection()
        );
        $export->exportAll();
    }

    public static function tearDownAfterClass(): void
    {
        self::$exportedCsvFactory = null;
        self::$exportDir = null;
    }

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->targetConnection = $this->testDb->createMagentoTwoConnection();
        $this->targetSql = new Sql($this->targetConnection);
        $this->importFactory = new ImportFactory();
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function exportsSampleDataBundleOptionsAndSelections(): void
    {
        $bundleOptions = iterator_to_array(self::$exportedCsvFactory->createReader('product_bundle_option.csv'));
        $bundleSelections = iterator_to_array(self::$exportedCsvFactory->createReader('product_bundle_selection.csv'));

        $this->assertEquals(
            ['options' => 4, 'selections' => 8, 'first_sku' => '24-WG080'],
            [
                'options' => count($bundleOptions),
                'selections' => count($bundleSelections),
                'first_sku' => $bundleOptions[0]['sku'],
            ]
        );
    }

    #[Test]
    public function excludesEnvironmentBaseUrlsFromExportedSampleDataConfig(): void
    {
        $exportedPaths = array_column(
            iterator_to_array(self::$exportedCsvFactory->createReader('config.csv')),
            'path'
        );

        $this->assertThat(
            $exportedPaths,
            $this->logicalAnd(
                $this->logicalNot($this->containsEqual('web/unsecure/base_url')),
                $this->logicalNot($this->containsEqual('web/secure/base_url'))
            )
        );
    }

    #[Test]
    public function exportsSampleDataInventoryConfigurationAndSourceItems(): void
    {
        $sources = iterator_to_array(self::$exportedCsvFactory->createReader('inventory_source.csv'));
        $stocks = iterator_to_array(self::$exportedCsvFactory->createReader('inventory_stock.csv'));
        $links = iterator_to_array(self::$exportedCsvFactory->createReader('inventory_source_stock_link.csv'));
        $channels = iterator_to_array(self::$exportedCsvFactory->createReader('inventory_stock_sales_channel.csv'));
        $sourceItems = iterator_to_array(self::$exportedCsvFactory->createReader('inventory_source_item.csv'));

        $this->assertEquals(
            [
                'source_code' => 'default',
                'stock_id' => '1',
                'link_source' => 'default',
                'channel_code' => 'base',
                'has_sample_items' => true,
            ],
            [
                'source_code' => $sources[0]['source_code'],
                'stock_id' => $stocks[0]['stock_id'],
                'link_source' => $links[0]['source_code'],
                'channel_code' => $channels[0]['code'],
                'has_sample_items' => count($sourceItems) > 2000,
            ]
        );
    }

    #[Test]
    public function importsExportedSampleDataCatalogIdempotently(): void
    {
        $this->testDb->createSnapshot(
            $this->testDb->listTablesByPrefixes(self::SNAPSHOT_TABLE_PREFIXES, $this->targetConnection),
            $this->targetConnection
        );

        $this->createSampleDataImporter()->importAll();
        $firstRunMetrics = $this->captureDatabaseMetrics($this->targetSql);

        $this->createSampleDataImporter()->importAll();
        $secondRunMetrics = $this->captureDatabaseMetrics($this->targetSql);

        $sourceSql = new Sql($this->testDb->createSampleDataConnection());

        $this->assertEquals(
            [
                'product_types' => [
                    'bundle' => 1,
                    'configurable' => 147,
                    'grouped' => 1,
                    'simple' => 1891,
                ],
                'has_root_children' => true,
                'metrics_match_first_run' => true,
                'core_source_models' => $this->fetchCoreSourceModels($sourceSql),
                'bundle_options' => $this->fetchTableCount($sourceSql, 'catalog_product_bundle_option'),
                'bundle_selections' => $this->fetchTableCount($sourceSql, 'catalog_product_bundle_selection'),
                'inventory_source_items' => $this->fetchTableCount($sourceSql, 'inventory_source_item'),
                'reviews' => $this->fetchTableCount($sourceSql, 'review'),
            ],
            [
                'product_types' => $this->fetchProductTypeCounts($this->targetSql),
                'has_root_children' => $this->fetchRootCategoryChildrenCount($this->targetSql) > 0,
                'metrics_match_first_run' => $firstRunMetrics === $secondRunMetrics,
                'core_source_models' => $this->fetchCoreSourceModels($this->targetSql),
                'bundle_options' => $secondRunMetrics['catalog_product_bundle_option']['count'],
                'bundle_selections' => $secondRunMetrics['catalog_product_bundle_selection']['count'],
                'inventory_source_items' => $secondRunMetrics['inventory_source_item']['count'],
                'reviews' => $secondRunMetrics['review']['count'],
            ]
        );
    }

    private function createSampleDataImporter(): Import
    {
        return $this->importFactory->create(
            self::$exportDir->resolvePath(''),
            $this->testDb->createCleanConnectionPool()
        );
    }

    /**
     * @return array<string, int>
     */
    private function fetchProductTypeCounts(Sql $sql): array
    {
        $select = $sql->select('catalog_product_entity')
            ->columns(['type_id', 'count' => new Expression('COUNT(*)')])
            ->group('type_id')
            ->order('type_id ASC');

        $counts = [];
        foreach ($sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $counts[(string)$row['type_id']] = (int)$row['count'];
        }

        return $counts;
    }

    private function fetchRootCategoryChildrenCount(Sql $sql): int
    {
        $select = $sql->select('catalog_category_entity')
            ->columns(['children_count'])
            ->where(['entity_id' => 2]);

        $row = $sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['children_count'];
    }

    private function fetchTableCount(Sql $sql, string $table): int
    {
        $select = $sql->select($table)
            ->columns(['count' => new Expression('COUNT(*)')]);

        $row = $sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['count'];
    }

    /**
     * @return array<string, ?string>
     */
    private function fetchCoreSourceModels(Sql $sql): array
    {
        $select = $sql->select(['attribute' => 'eav_attribute'])
            ->columns(['attribute_code', 'source_model'])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where([
                'entity_type.entity_type_code' => 'catalog_product',
                'attribute.attribute_code' => ['status', 'visibility', 'tax_class_id'],
            ])
            ->order('attribute.attribute_code ASC');

        $sourceModels = [];
        foreach ($sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $sourceModels[(string)$row['attribute_code']] = $row['source_model'] !== null
                ? (string)$row['source_model']
                : null;
        }

        return $sourceModels;
    }

    /**
     * @return array<string, array{count: int, checksum: int}>
     */
    private function captureDatabaseMetrics(Sql $sql): array
    {
        $platform = $sql->getAdapter()->getPlatform();
        $metrics = [];

        foreach (self::METRIC_TABLES as $table => $primaryKey) {
            $quotedPrimaryKey = $platform->quoteIdentifier($primaryKey);
            $select = $sql->select($table)
                ->columns([
                    'count' => new Expression('COUNT(*)'),
                    'checksum' => new Expression(sprintf('COALESCE(SUM(%s), 0)', $quotedPrimaryKey)),
                ]);

            $row = $sql->prepareStatementForSqlObject($select)->execute()->current();
            $this->assertIsArray($row);

            $metrics[$table] = [
                'count' => (int)$row['count'],
                'checksum' => (int)$row['checksum'],
            ];
        }

        return $metrics;
    }
}
