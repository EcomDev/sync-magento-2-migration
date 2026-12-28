<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class BundleProductImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private ProductImport $import;

    private ProductInfo $productInfo;

    private SelectConditionGenerator $productCondition;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    private ProductExport $productExport;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);
        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|catalog_product_|url_)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->import = ProductImport::createFromAdapter($this->connection);
        $this->productInfo = ProductInfoFactory::createFromAdapter($this->connection)
            ->withStoreMap(['us_en' => 'us_en', 'uk_en' => 'uk_en', 'eu_en' => 'eu_en'])
            ->create();

        $this->import->importProducts([
            ['sku' => 'bundle-1', 'type' => 'bundle', 'set' => 'Default'],
            ['sku' => 'bundle-2', 'type' => 'bundle', 'set' => 'Default'],
            ['sku' => 'child-1', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'child-2', 'type' => 'simple', 'set' => 'Default'],
        ]);

        $this->productCondition = TableRangeConditionGeneratorFactory::createFromAdapter($this->connection)
            ->createForTable('catalog_product_entity', 'entity_id');
        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
        $this->productExport = new ProductExport($this->productInfo, $this->productCondition, $this->csvFactory);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsBundleOptionsWithLocalizedStoreTitles(): void
    {
        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Processor',
            ],
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'eu_en',
                'title' => 'Prozessor',
            ],
        ]);

        $this->assertSame(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'type' => 'select',
                    'required' => 1,
                    'position' => 1,
                    'store' => '',
                    'title' => 'Processor',
                ],
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'type' => 'select',
                    'required' => 1,
                    'position' => 1,
                    'store' => 'eu_en',
                    'title' => 'Prozessor',
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleOptions($this->productCondition))
        );
    }

    #[Test]
    public function updatesExistingBundleOptionsWithoutDuplicatingRows(): void
    {
        $this->importDefaultCpuBundleOption();

        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'type' => 'radio',
                'required' => '1',
                'position' => '2',
                'store' => 'admin',
                'title' => 'Updated Processor',
            ],
        ]);

        $this->assertSame(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'type' => 'radio',
                    'required' => 1,
                    'position' => 2,
                    'store' => '',
                    'title' => 'Updated Processor',
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleOptions($this->productCondition))
        );
    }

    #[Test]
    public function importsBundleSelectionsAndParentChildRelations(): void
    {
        $this->importDefaultCpuBundleOption();

        $this->import->importBundleSelections($this->defaultCpuSelections());

        $this->assertEquals(
            [
                'selections' => [
                    [
                        'sku' => 'bundle-1',
                        'option_key' => 'cpu',
                        'child_sku' => 'child-1',
                        'position' => 1,
                        'is_default' => 1,
                        'selection_price_type' => 0,
                        'selection_price_value' => 110.0,
                        'selection_qty' => 1.0,
                        'selection_can_change_qty' => 0,
                    ],
                    [
                        'sku' => 'bundle-1',
                        'option_key' => 'cpu',
                        'child_sku' => 'child-2',
                        'position' => 2,
                        'is_default' => 0,
                        'selection_price_type' => 0,
                        'selection_price_value' => 150.0,
                        'selection_qty' => 1.0,
                        'selection_can_change_qty' => 1,
                    ],
                ],
                'relation_count' => 2,
            ],
            [
                'selections' => iterator_to_array($this->productInfo->fetchBundleSelections($this->productCondition)),
                'relation_count' => count($this->fetchRelationRows()),
            ]
        );
    }

    #[Test]
    public function updatesExistingBundleSelectionsWithoutDuplicatingRows(): void
    {
        $this->importDefaultCpuBundleOption();
        $this->import->importBundleSelections($this->defaultCpuSelections());

        $updated = $this->defaultCpuSelections();
        $updated[0]['selection_price_value'] = '125.50';
        $this->import->importBundleSelections($updated);

        $selections = iterator_to_array($this->productInfo->fetchBundleSelections($this->productCondition));

        $this->assertEquals(
            ['count' => 2, 'first_price' => 125.5],
            ['count' => count($selections), 'first_price' => $selections[0]['selection_price_value']]
        );
    }

    #[Test]
    public function importsWebsiteScopedBundleSelectionPrices(): void
    {
        $this->importDefaultCpuBundleOption();
        $this->import->importBundleSelections($this->defaultCpuSelections());

        $this->import->importBundleSelectionPrices([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'child_sku' => 'child-1',
                'website' => 'eu',
                'selection_price_type' => '0',
                'selection_price_value' => '99.50',
            ],
        ]);

        $this->assertSame(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'child_sku' => 'child-1',
                    'website' => 'eu',
                    'selection_price_type' => 0,
                    'selection_price_value' => 99.5,
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleSelectionPrices($this->productCondition))
        );
    }

    #[Test]
    public function computesRequiredOptionsFlagFromBundleOptionDefinitions(): void
    {
        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Processor',
            ],
            [
                'sku' => 'bundle-2',
                'option_key' => 'accessory',
                'type' => 'checkbox',
                'required' => '0',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Optional Accessory',
            ],
        ]);

        $this->assertSame(
            [
                'bundle-1' => ['has_options' => 1, 'required_options' => 1],
                'bundle-2' => ['has_options' => 1, 'required_options' => 0],
            ],
            $this->fetchProductOptionFlags(['bundle-1', 'bundle-2'])
        );
    }

    #[Test]
    public function stripsDecimalPricesFromDynamicBundleWhilePreservingBundleFlags(): void
    {
        $this->import->importProductData([
            ['sku' => 'bundle-1', 'attribute' => 'price_type', 'store' => 'admin', 'value' => '0'],
            ['sku' => 'bundle-1', 'attribute' => 'sku_type', 'store' => 'admin', 'value' => '0'],
            ['sku' => 'bundle-1', 'attribute' => 'weight_type', 'store' => 'admin', 'value' => '0'],
            ['sku' => 'bundle-1', 'attribute' => 'price_view', 'store' => 'admin', 'value' => '0'],
            ['sku' => 'bundle-1', 'attribute' => 'price', 'store' => 'admin', 'value' => '999.99'],
            ['sku' => 'bundle-1', 'attribute' => 'special_price', 'store' => 'eu_en', 'value' => '899.99'],
        ]);

        $attributes = $this->fetchAttributesForSku('bundle-1');

        $this->assertSame(
            [
                ['sku' => 'bundle-1', 'attribute' => 'price_type', 'value' => '0', 'store' => ''],
                ['sku' => 'bundle-1', 'attribute' => 'sku_type', 'value' => '0', 'store' => ''],
                ['sku' => 'bundle-1', 'attribute' => 'weight_type', 'value' => '0', 'store' => ''],
                ['sku' => 'bundle-1', 'attribute' => 'price_view', 'value' => '0', 'store' => ''],
            ],
            $attributes
        );
    }

    #[Test]
    public function preservesDecimalPricesForFixedPriceBundle(): void
    {
        $this->import->importProductData([
            ['sku' => 'bundle-2', 'attribute' => 'price_type', 'store' => 'admin', 'value' => '1'],
            ['sku' => 'bundle-2', 'attribute' => 'price', 'store' => 'admin', 'value' => '499.00'],
            ['sku' => 'bundle-2', 'attribute' => 'special_price', 'store' => 'admin', 'value' => '449.00'],
        ]);

        $attributes = $this->fetchAttributesForSku('bundle-2');

        $this->assertEquals(
            [
                ['sku' => 'bundle-2', 'attribute' => 'price_type', 'value' => '1', 'store' => ''],
                ['sku' => 'bundle-2', 'attribute' => 'price', 'value' => '499.000000', 'store' => ''],
                ['sku' => 'bundle-2', 'attribute' => 'special_price', 'value' => '449.000000', 'store' => ''],
            ],
            $attributes
        );
    }

    #[Test]
    public function exportsBundleOptionsSelectionsAndSelectionPricesToCsv(): void
    {
        $this->importDefaultCpuBundleOption();
        $this->import->importBundleSelections($this->defaultCpuSelections());
        $this->import->importBundleSelectionPrices([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'child_sku' => 'child-1',
                'website' => 'eu',
                'selection_price_type' => '0',
                'selection_price_value' => '99.50',
            ],
        ]);

        $this->productExport->exportBundleOptions('product_bundle_option.csv');
        $this->productExport->exportBundleSelections('product_bundle_selection.csv');
        $this->productExport->exportBundleSelectionPrices('product_bundle_selection_price.csv');

        $this->assertEquals(
            ['options' => 1, 'selections' => 2, 'selection_prices' => 1],
            [
                'options' => count(iterator_to_array($this->csvFactory->createReader('product_bundle_option.csv'))),
                'selections' => count(iterator_to_array($this->csvFactory->createReader('product_bundle_selection.csv'))),
                'selection_prices' => count(iterator_to_array($this->csvFactory->createReader('product_bundle_selection_price.csv'))),
            ]
        );
    }

    #[Test]
    public function preservesAdminTitleOnStoreOnlyBundleOptionDelta(): void
    {
        $this->importDefaultCpuBundleOption();

        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'eu_en',
                'title' => 'Prozessor',
            ],
        ]);

        $this->assertSame(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'type' => 'select',
                    'required' => 1,
                    'position' => 1,
                    'store' => '',
                    'title' => 'Processor',
                ],
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'type' => 'select',
                    'required' => 1,
                    'position' => 1,
                    'store' => 'eu_en',
                    'title' => 'Prozessor',
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleOptions($this->productCondition))
        );
    }

    #[Test]
    public function matchesBundleOptionKeyCaseInsensitivelyAndSupportsZeroKey(): void
    {
        $this->importDefaultCpuBundleOption();

        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-1',
                'option_key' => 'CPU',
                'type' => 'radio',
                'required' => '1',
                'position' => '2',
                'store' => 'admin',
                'title' => 'Case Updated Processor',
            ],
            [
                'sku' => 'bundle-2',
                'option_key' => '0',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Zero Key Option',
            ],
        ]);

        $this->assertSame(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'cpu',
                    'type' => 'radio',
                    'required' => 1,
                    'position' => 2,
                    'store' => '',
                    'title' => 'Case Updated Processor',
                ],
                [
                    'sku' => 'bundle-2',
                    'option_key' => '0',
                    'type' => 'select',
                    'required' => 1,
                    'position' => 1,
                    'store' => '',
                    'title' => 'Zero Key Option',
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleOptions($this->productCondition))
        );
    }

    #[Test]
    public function resolvesNativeBundleOptionIdAndDefaultsCanChangeQtyToZeroOnSelectionImport(): void
    {
        $optionId = $this->insertNativeBundleOption('bundle-1');

        $this->import->importBundleSelections([
            [
                'sku' => 'bundle-1',
                'option_key' => 'option_' . $optionId,
                'child_sku' => 'child-1',
                'position' => '1',
                'is_default' => '1',
                'selection_price_type' => '0',
                'selection_price_value' => '110',
                'selection_qty' => '1',
            ],
        ]);

        $this->assertEquals(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'option_' . $optionId,
                    'child_sku' => 'child-1',
                    'position' => 1,
                    'is_default' => 1,
                    'selection_price_type' => 0,
                    'selection_price_value' => 110.0,
                    'selection_qty' => 1.0,
                    'selection_can_change_qty' => 0,
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleSelections($this->productCondition))
        );
    }

    #[Test]
    public function resolvesNativeBundleOptionIdOnSelectionPriceImport(): void
    {
        $optionId = $this->insertNativeBundleOption('bundle-1');
        $this->import->importBundleSelections([
            [
                'sku' => 'bundle-1',
                'option_key' => 'option_' . $optionId,
                'child_sku' => 'child-1',
                'position' => '1',
                'is_default' => '1',
                'selection_price_type' => '0',
                'selection_price_value' => '110',
                'selection_qty' => '1',
            ],
        ]);

        $this->import->importBundleSelectionPrices([
            [
                'sku' => 'bundle-1',
                'option_key' => 'option_' . $optionId,
                'child_sku' => 'child-1',
                'website' => 'eu',
                'selection_price_type' => '0',
                'selection_price_value' => '95.00',
            ],
        ]);

        $this->assertEquals(
            [
                [
                    'sku' => 'bundle-1',
                    'option_key' => 'option_' . $optionId,
                    'child_sku' => 'child-1',
                    'website' => 'eu',
                    'selection_price_type' => 0,
                    'selection_price_value' => 95.0,
                ],
            ],
            iterator_to_array($this->productInfo->fetchBundleSelectionPrices($this->productCondition))
        );
    }

    #[Test]
    public function stripsDecimalPricesFromBundleWithoutPriceTypeAttribute(): void
    {
        $this->import->importProductData([
            ['sku' => 'bundle-1', 'attribute' => 'price', 'store' => 'admin', 'value' => '999.99'],
            ['sku' => 'bundle-1', 'attribute' => 'special_price', 'store' => 'eu_en', 'value' => '899.99'],
        ]);

        $this->assertSame([], $this->fetchAttributesForSku('bundle-1'));
    }

    private function importDefaultCpuBundleOption(): void
    {
        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Processor',
            ],
        ]);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function defaultCpuSelections(): array
    {
        return [
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'child_sku' => 'child-1',
                'position' => '1',
                'is_default' => '1',
                'selection_price_type' => '0',
                'selection_price_value' => '110',
                'selection_qty' => '1',
                'selection_can_change_qty' => '0',
            ],
            [
                'sku' => 'bundle-1',
                'option_key' => 'cpu',
                'child_sku' => 'child-2',
                'position' => '2',
                'is_default' => '0',
                'selection_price_type' => '0',
                'selection_price_value' => '150',
                'selection_qty' => '1',
                'selection_can_change_qty' => '1',
            ],
        ];
    }

    /**
     * @param string[] $skus
     * @return array<string, array{has_options: int, required_options: int}>
     */
    private function fetchProductOptionFlags(array $skus): array
    {
        $select = $this->sql->select('catalog_product_entity')
            ->columns(['sku', 'has_options', 'required_options'])
            ->where(['sku' => $skus])
            ->order('sku ASC');

        $flags = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $flags[(string)$row['sku']] = [
                'has_options' => (int)$row['has_options'],
                'required_options' => (int)$row['required_options'],
            ];
        }

        return $flags;
    }

    private function insertNativeBundleOption(string $sku): int
    {
        return (int)$this->sql->prepareStatementForSqlObject(
            $this->sql->insert('catalog_product_bundle_option')->values([
                'parent_id' => $this->fetchEntityIdBySku($sku),
                'required' => 1,
                'position' => 1,
                'type' => 'select',
            ])
        )->execute()->getGeneratedValue();
    }

    private function fetchEntityIdBySku(string $sku): int
    {
        $select = $this->sql->select('catalog_product_entity')
            ->columns(['entity_id'])
            ->where(['sku' => $sku]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['entity_id'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchAttributesForSku(string $sku): array
    {
        $result = [];
        foreach ($this->productInfo->fetchProductAttributes($this->productCondition) as $row) {
            if ($row['sku'] === $sku && $row['attribute'] !== 'entity_id') {
                $result[] = $row;
            }
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRelationRows(): array
    {
        $select = $this->sql->select('catalog_product_relation')
            ->columns(['parent_id', 'child_id']);

        return iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute());
    }
}
