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

class ProductExtrasImportTest extends TestCase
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
            $this->testDb->listTablesLike('/^(store|catalog_product_|downloadable_|url_)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->import = ProductImport::createFromAdapter($this->connection);
        $this->productInfo = ProductInfoFactory::createFromAdapter($this->connection)
            ->withStoreMap(['us_en' => 'us_en', 'uk_en' => 'uk_en', 'eu_en' => 'eu_en'])
            ->create();

        $this->import->importProducts([
            ['sku' => 'simple-1', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'simple-2', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'simple-3', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'grouped-1', 'type' => 'grouped', 'set' => 'Default'],
            ['sku' => 'bundle-req', 'type' => 'bundle', 'set' => 'Default'],
            ['sku' => 'bundle-opt', 'type' => 'bundle', 'set' => 'Default'],
            ['sku' => 'ebook-1', 'type' => 'downloadable', 'set' => 'Default'],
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
    public function importsRelatedUpsellAndCrossSellLinksWithPosition(): void
    {
        $this->import->importProductLinks($this->defaultProductLinks());

        $this->assertSame(
            [
                ['product_sku' => 'simple-1', 'linked_product_sku' => 'simple-2', 'link_type' => 'relation', 'position' => 10, 'qty' => ''],
                ['product_sku' => 'simple-1', 'linked_product_sku' => 'simple-3', 'link_type' => 'up_sell', 'position' => 20, 'qty' => ''],
                ['product_sku' => 'simple-2', 'linked_product_sku' => 'simple-3', 'link_type' => 'cross_sell', 'position' => 5, 'qty' => ''],
            ],
            iterator_to_array($this->productInfo->fetchProductLinks($this->productCondition))
        );
    }

    #[Test]
    public function updatesProductLinkPositionsWithoutDuplicatingRows(): void
    {
        $this->import->importProductLinks($this->defaultProductLinks());

        $updated = $this->defaultProductLinks();
        $updated[0]['position'] = '15';
        $this->import->importProductLinks($updated);

        $links = iterator_to_array($this->productInfo->fetchProductLinks($this->productCondition));

        $this->assertEquals(
            ['count' => 3, 'first_position' => 15],
            ['count' => count($links), 'first_position' => $links[0]['position']]
        );
    }

    #[Test]
    public function importsAndUpdatesGroupedRelationsWithPositionAndQty(): void
    {
        $groupedLinks = [
            ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-1', 'position' => '10', 'qty' => '2'],
            ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-2', 'position' => '20', 'qty' => '3.5'],
        ];
        $this->import->importGroupedProductRelation($groupedLinks);

        $groupedLinks[0]['qty'] = '4';
        $this->import->importGroupedProductRelation($groupedLinks);

        $this->assertSame(
            [
                ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-1', 'position' => 10, 'qty' => 4.0],
                ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-2', 'position' => 20, 'qty' => 3.5],
            ],
            iterator_to_array($this->productInfo->fetchGroupedProductRelations($this->productCondition))
        );
    }

    #[Test]
    public function importsTwoColumnGroupedRelationsForBackwardCompatibility(): void
    {
        $this->import->importGroupedProductRelation([
            ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-3'],
        ]);

        $this->assertSame(
            [
                ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-3', 'position' => '', 'qty' => ''],
            ],
            iterator_to_array($this->productInfo->fetchGroupedProductRelations($this->productCondition))
        );
    }

    #[Test]
    public function exportsProductLinksAndGroupedRelationsToCsv(): void
    {
        $this->import->importProductLinks($this->defaultProductLinks());
        $this->import->importGroupedProductRelation([
            ['product_sku' => 'grouped-1', 'linked_product_sku' => 'simple-1', 'position' => '10', 'qty' => '2'],
        ]);

        $this->productExport->exportProductLinks('product_link.csv');
        $this->productExport->exportGroupedProductRelations('product_grouped_relation.csv');

        $this->assertEquals(
            ['links' => 3, 'grouped' => 1],
            [
                'links' => count(iterator_to_array($this->csvFactory->createReader('product_link.csv'))),
                'grouped' => count(iterator_to_array($this->csvFactory->createReader('product_grouped_relation.csv'))),
            ]
        );
    }

    #[Test]
    public function importsDirectPriceCustomOptionsWithLocalizedTitles(): void
    {
        $this->import->importCustomOptions($this->engravingCustomOptionRows());

        $this->assertSame(
            [
                [
                    'sku' => 'simple-1',
                    'option_key' => 'engraving',
                    'type' => 'field',
                    'is_require' => 0,
                    'sort_order' => 10,
                    'store' => '',
                    'title' => 'Engraving Text',
                    'price' => 15.0,
                    'price_type' => 'fixed',
                    'sku_suffix' => 'ENG',
                    'max_characters' => 40,
                    'file_extension' => '',
                    'image_size_x' => '',
                    'image_size_y' => '',
                ],
                [
                    'sku' => 'simple-1',
                    'option_key' => 'engraving',
                    'type' => 'field',
                    'is_require' => 0,
                    'sort_order' => 10,
                    'store' => 'eu_en',
                    'title' => 'Gravurtext',
                    'price' => '',
                    'price_type' => '',
                    'sku_suffix' => 'ENG',
                    'max_characters' => 40,
                    'file_extension' => '',
                    'image_size_x' => '',
                    'image_size_y' => '',
                ],
            ],
            iterator_to_array($this->productInfo->fetchCustomOptions($this->productCondition))
        );
    }

    #[Test]
    public function updatesExistingCustomOptionsWithoutDuplicatingRows(): void
    {
        $this->import->importCustomOptions($this->engravingCustomOptionRows());

        $updated = $this->engravingCustomOptionRows();
        $updated[0]['price'] = '17.50';
        $this->import->importCustomOptions($updated);

        $options = iterator_to_array($this->productInfo->fetchCustomOptions($this->productCondition));

        $this->assertEquals(
            ['count' => 2, 'first_price' => 17.5],
            ['count' => count($options), 'first_price' => $options[0]['price']]
        );
    }

    #[Test]
    public function importsAndUpdatesSelectCustomOptionValuesWithLocalizedTitles(): void
    {
        $this->import->importCustomOptions($this->giftWrapCustomOptionRows());
        $this->import->importCustomOptionValues($this->giftWrapOptionValueRows());

        $updated = $this->giftWrapOptionValueRows();
        $updated[0]['price'] = '6.50';
        $this->import->importCustomOptionValues($updated);

        $this->assertSame(
            [
                [
                    'sku' => 'simple-1',
                    'option_key' => 'gift_wrap',
                    'value_key' => 'standard_box',
                    'sort_order' => 10,
                    'store' => '',
                    'title' => 'Standard Box',
                    'price' => 6.5,
                    'price_type' => 'fixed',
                    'sku_suffix' => 'WRAP-STD',
                ],
                [
                    'sku' => 'simple-1',
                    'option_key' => 'gift_wrap',
                    'value_key' => 'standard_box',
                    'sort_order' => 10,
                    'store' => 'eu_en',
                    'title' => 'Standardbox',
                    'price' => '',
                    'price_type' => '',
                    'sku_suffix' => 'WRAP-STD',
                ],
            ],
            iterator_to_array($this->productInfo->fetchCustomOptionValues($this->productCondition))
        );
    }

    #[Test]
    public function preservesBundleRequiredOptionsFlagWhenAddingOptionalCustomOption(): void
    {
        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-req',
                'option_key' => 'cpu',
                'type' => 'select',
                'required' => '1',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Processor',
            ],
        ]);

        $this->import->importCustomOptions([
            [
                'sku' => 'bundle-req',
                'option_key' => 'gift_note',
                'type' => 'area',
                'is_require' => '0',
                'sort_order' => '10',
                'store' => 'admin',
                'title' => 'Gift Note',
                'price' => '0',
                'price_type' => 'fixed',
            ],
        ]);

        $this->assertSame(
            ['bundle-req' => ['has_options' => 1, 'required_options' => 1]],
            $this->fetchProductOptionFlags(['bundle-req'])
        );
    }

    #[Test]
    public function setsRequiredOptionsFlagWhenAddingRequiredCustomOptionToOptionalBundle(): void
    {
        $this->import->importBundleOptions([
            [
                'sku' => 'bundle-opt',
                'option_key' => 'extra',
                'type' => 'checkbox',
                'required' => '0',
                'position' => '1',
                'store' => 'admin',
                'title' => 'Optional Extra',
            ],
        ]);

        $this->import->importCustomOptions([
            [
                'sku' => 'bundle-opt',
                'option_key' => 'calibration_cert',
                'type' => 'field',
                'is_require' => '1',
                'sort_order' => '10',
                'store' => 'admin',
                'title' => 'Calibration Name',
                'price' => '25.00',
                'price_type' => 'fixed',
            ],
        ]);

        $this->assertSame(
            ['bundle-opt' => ['has_options' => 1, 'required_options' => 1]],
            $this->fetchProductOptionFlags(['bundle-opt'])
        );
    }

    #[Test]
    public function exportsCustomOptionsAndValuesToCsv(): void
    {
        $this->import->importCustomOptions($this->giftWrapCustomOptionRows());
        $this->import->importCustomOptionValues($this->giftWrapOptionValueRows());

        $this->productExport->exportCustomOptions('product_custom_option.csv');
        $this->productExport->exportCustomOptionValues('product_custom_option_value.csv');

        $this->assertEquals(
            ['options' => 1, 'values' => 2],
            [
                'options' => count(iterator_to_array($this->csvFactory->createReader('product_custom_option.csv'))),
                'values' => count(iterator_to_array($this->csvFactory->createReader('product_custom_option_value.csv'))),
            ]
        );
    }

    #[Test]
    public function importsDownloadableLinksWithLocalizedTitlesAndWebsitePrices(): void
    {
        $this->import->importDownloadableLinks($this->defaultDownloadableLinkRows());

        $exportedLinks = iterator_to_array($this->productInfo->fetchDownloadableLinks($this->productCondition));

        $this->assertEquals(
            [
                ['store' => '', 'title' => 'Barista Handbook (PDF)', 'price' => 19.99, 'website' => ''],
                ['store' => 'eu_en', 'title' => 'Barista Handbuch (PDF)', 'price' => '', 'website' => ''],
                ['store' => '', 'title' => 'Barista Handbook (PDF)', 'price' => 17.99, 'website' => 'eu'],
            ],
            array_map(
                static fn (array $row): array => [
                    'store' => $row['store'],
                    'title' => $row['title'],
                    'price' => $row['price'],
                    'website' => $row['website'],
                ],
                $exportedLinks
            )
        );
    }

    #[Test]
    public function updatesDownloadableLinkPricesWithoutDuplicatingRows(): void
    {
        $this->import->importDownloadableLinks($this->defaultDownloadableLinkRows());
        $initialPriceIds = $this->fetchDownloadablePriceIds();

        $updated = $this->defaultDownloadableLinkRows();
        $updated[2]['price'] = '16.50';
        $this->import->importDownloadableLinks($updated);

        $exportedLinks = iterator_to_array($this->productInfo->fetchDownloadableLinks($this->productCondition));

        $this->assertEquals(
            ['price_ids' => $initialPriceIds, 'eu_price' => 16.5],
            ['price_ids' => $this->fetchDownloadablePriceIds(), 'eu_price' => $exportedLinks[2]['price']]
        );
    }

    #[Test]
    public function setsRequiredOptionsFlagForDownloadableProductPurchasedSeparately(): void
    {
        $this->import->importProductData([
            ['sku' => 'ebook-1', 'attribute' => 'links_purchased_separately', 'store' => 'admin', 'value' => '1'],
        ]);

        $this->import->importDownloadableLinks($this->defaultDownloadableLinkRows());

        $this->assertSame(
            ['ebook-1' => ['has_options' => 1, 'required_options' => 1]],
            $this->fetchProductOptionFlags(['ebook-1'])
        );
    }

    #[Test]
    public function exportsDownloadableLinksToCsv(): void
    {
        $this->import->importDownloadableLinks($this->defaultDownloadableLinkRows());

        $this->productExport->exportDownloadableLinks('product_downloadable_link.csv');

        $this->assertCount(3, iterator_to_array($this->csvFactory->createReader('product_downloadable_link.csv')));
    }

    /**
     * @return list<array<string, string>>
     */
    private function defaultProductLinks(): array
    {
        return [
            ['product_sku' => 'simple-1', 'linked_product_sku' => 'simple-2', 'link_type' => 'related', 'position' => '10'],
            ['product_sku' => 'simple-1', 'linked_product_sku' => 'simple-3', 'link_type' => 'upsell', 'position' => '20'],
            ['product_sku' => 'simple-2', 'linked_product_sku' => 'simple-3', 'link_type' => 'crosssell', 'position' => '5'],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function engravingCustomOptionRows(): array
    {
        return [
            [
                'sku' => 'simple-1',
                'option_key' => 'engraving',
                'type' => 'field',
                'is_require' => '0',
                'sort_order' => '10',
                'store' => 'admin',
                'title' => 'Engraving Text',
                'price' => '15.00',
                'price_type' => 'fixed',
                'sku_suffix' => 'ENG',
                'max_characters' => '40',
            ],
            [
                'sku' => 'simple-1',
                'option_key' => 'engraving',
                'type' => 'field',
                'is_require' => '0',
                'sort_order' => '10',
                'store' => 'eu_en',
                'title' => 'Gravurtext',
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function giftWrapCustomOptionRows(): array
    {
        return [
            [
                'sku' => 'simple-1',
                'option_key' => 'gift_wrap',
                'type' => 'drop_down',
                'is_require' => '1',
                'sort_order' => '20',
                'store' => 'admin',
                'title' => 'Gift Wrapping',
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function giftWrapOptionValueRows(): array
    {
        return [
            [
                'sku' => 'simple-1',
                'option_key' => 'gift_wrap',
                'value_key' => 'standard_box',
                'sort_order' => '10',
                'store' => 'admin',
                'title' => 'Standard Box',
                'price' => '5.00',
                'price_type' => 'fixed',
                'sku_suffix' => 'WRAP-STD',
            ],
            [
                'sku' => 'simple-1',
                'option_key' => 'gift_wrap',
                'value_key' => 'standard_box',
                'sort_order' => '10',
                'store' => 'eu_en',
                'title' => 'Standardbox',
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function defaultDownloadableLinkRows(): array
    {
        return [
            [
                'sku' => 'ebook-1',
                'link_key' => 'chapter_1',
                'sort_order' => '10',
                'store' => 'admin',
                'title' => 'Barista Handbook (PDF)',
                'price' => '19.99',
                'number_of_downloads' => '5',
                'is_shareable' => '2',
                'link_type' => 'url',
                'link_url' => 'https://downloads.example.com/barista-handbook.pdf',
                'sample_type' => 'url',
                'sample_url' => 'https://downloads.example.com/barista-sample.pdf',
                'website' => '',
            ],
            [
                'sku' => 'ebook-1',
                'link_key' => 'chapter_1',
                'sort_order' => '10',
                'store' => 'eu_en',
                'title' => 'Barista Handbuch (PDF)',
                'price' => '',
                'number_of_downloads' => '5',
                'is_shareable' => '2',
                'link_type' => 'url',
                'link_url' => 'https://downloads.example.com/barista-handbook.pdf',
                'website' => '',
            ],
            [
                'sku' => 'ebook-1',
                'link_key' => 'chapter_1',
                'sort_order' => '10',
                'store' => 'admin',
                'title' => 'Barista Handbook (PDF)',
                'price' => '17.99',
                'number_of_downloads' => '5',
                'is_shareable' => '2',
                'link_type' => 'url',
                'link_url' => 'https://downloads.example.com/barista-handbook.pdf',
                'website' => 'eu',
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

    /**
     * @return list<int>
     */
    private function fetchDownloadablePriceIds(): array
    {
        $select = $this->sql->select('downloadable_link_price')
            ->columns(['price_id'])
            ->order('price_id ASC');

        return array_map(
            static fn (array $row): int => (int)$row['price_id'],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }
}
