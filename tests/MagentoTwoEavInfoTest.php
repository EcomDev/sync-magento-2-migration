<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MagentoTwoEavInfoTest extends TestCase
{
    private MagentoEavInfo $info;

    protected function setUp(): void
    {
        $this->info = MagentoEavInfo::createFromAdapter((new TestDb())->createSampleDataConnection());
    }

    #[Test]
    public function fetchesMappingOfEntityTypes(): void
    {
        $this->assertThat(
            $this->info->fetchEntityTypes(),
            $this->logicalAnd(
                $this->arrayHasKey('catalog_product'),
                $this->arrayHasKey('catalog_category'),
                $this->arrayHasKey('order'),
                $this->arrayHasKey('invoice'),
                $this->containsOnlyInt()
            )
        );
    }

    #[Test]
    public function fetchesBasicProductAttributeInformation(): void
    {
        $attributes = $this->info->fetchProductAttributes();

        $this->assertThat(
            $attributes,
            $this->logicalAnd(
                $this->arrayHasKey('name'),
                $this->arrayHasKey('description'),
                $this->arrayHasKey('url_key'),
                $this->containsEqual(['name' => 'Product Name', 'code' => 'name', 'type' => 'varchar', 'input' => 'text']),
                $this->containsEqual(['name' => 'Description', 'code' => 'description', 'type' => 'text', 'input' => 'textarea']),
                $this->containsEqual(['name' => 'URL Key', 'code' => 'url_key', 'type' => 'varchar', 'input' => 'text'])
            )
        );
    }

    #[Test]
    public function fetchesBasicCategoryAttributeInformation(): void
    {
        $attributes = $this->info->fetchCategoryAttributes();
        $ids = $this->info->fetchAttributeIds('catalog_category', ['name', 'description', 'landing_page']);

        $this->assertThat(
            $attributes,
            $this->logicalAnd(
                $this->arrayHasKey('name'),
                $this->arrayHasKey('description'),
                $this->arrayHasKey('landing_page'),
                $this->containsEqual(['id' => $ids['name'], 'code' => 'name', 'type' => 'varchar', 'input' => 'text']),
                $this->containsEqual(['id' => $ids['description'], 'code' => 'description', 'type' => 'text', 'input' => 'textarea']),
                $this->containsEqual(['id' => $ids['landing_page'], 'code' => 'landing_page', 'type' => 'int', 'input' => 'select'])
            )
        );
    }

    #[Test]
    public function filtersCategoryAttributesByCode(): void
    {
        $attributeCodes = array_keys($this->info->fetchCategoryAttributes(['name', 'landing_page']));

        $this->assertThat(
            $attributeCodes,
            $this->logicalAnd(
                $this->containsEqual('name'),
                $this->containsEqual('landing_page'),
                $this->logicalNot($this->containsEqual('description'))
            )
        );
    }

    #[Test]
    public function returnsExtendedAttributesInformationForStandardAttributes(): void
    {
        $this->assertEquals(
            [
                'name' => [
                    'scope' => 'store',
                    'input' => 'text',
                    'default' => '',
                    'option' => 0,
                    'unique' => 0,
                    'required' => 1,
                    'validation' => 'validate-length maximum-length-255',
                    'searchable' => 1,
                    'layered' => 0,
                    'layered_search' => 0,
                    'promotion' => 0,
                    'product_list' => 1,
                    'product_page' => 0,
                    'sortable' => 1,
                    'advanced_search' => 1,
                    'comparable' => 0,
                    'apply_to' => '',
                    'html' => 0,
                    'position' => 0,
                    'additional_data' => ''
                ],
                'description' => [
                    'scope' => 'store',
                    'input' => 'textarea',
                    'option' => 0,
                    'default' => '',
                    'unique' => 0,
                    'required' => 0,
                    'validation' => '',
                    'searchable' => 1,
                    'layered' => 0,
                    'layered_search' => 0,
                    'promotion' => 0,
                    'product_list' => 0,
                    'product_page' => 0,
                    'sortable' => 0,
                    'advanced_search' => 1,
                    'comparable' => 1,
                    'apply_to' => '',
                    'html' => 1,
                    'position' => 0,
                    'additional_data' => ''
                ]
            ],
            iterator_to_array($this->info->fetchProductAttributeConfiguration(['name', 'description']))
        );
    }

    #[Test]
    public function ignoresProductAttributesFromOutput(): void
    {
        $attributeCodes = array_keys($this->info->fetchProductAttributes(['name', 'description']));

        $this->assertThat($attributeCodes, $this->logicalAnd(
            $this->logicalNot($this->containsEqual('name')),
            $this->logicalNot($this->containsEqual('description')),
            $this->containsEqual('url_key')
        ));
    }

    #[Test]
    public function exportsSingleSelectOptions(): void
    {
        $config = iterator_to_array($this->info->fetchProductAttributeConfiguration(['color']));
        $this->assertArrayHasKey('color', $config);
        $this->assertSame('global', $config['color']['scope']);
        $this->assertSame(1, $config['color']['option']);
        $this->assertSame(1, $config['color']['layered']);
        $this->assertNotSame('', $config['color']['additional_data']);
    }

    #[Test]
    public function exportsSystemOptionAttributeAsNonOption(): void
    {
        $this->assertEquals(
            [
                'visibility' => [
                    'scope' => 'store',
                    'input' => 'select',
                    'default' => '4',
                    'option' => 0,
                    'unique' => 0,
                    'required' => 0,
                    'validation' => '',
                    'searchable' => 0,
                    'layered' => 0,
                    'layered_search' => 0,
                    'promotion' => 0,
                    'product_list' => 0,
                    'product_page' => 0,
                    'sortable' => 0,
                    'advanced_search' => 0,
                    'comparable' => 0,
                    'apply_to' => '',
                    'html' => 0,
                    'position' => 0,
                    'additional_data' => ''
                ]
            ],
            iterator_to_array($this->info->fetchProductAttributeConfiguration(['visibility']))
        );
    }

    #[Test]
    public function fetchesMapOfStoreAndWebsiteCodesFromSampleData(): void
    {
        $this->assertArrayHasKey('default', $this->info->fetchStoreMap());
        $this->assertArrayHasKey('base', $this->info->fetchDirectWebsiteMap());
        $this->assertArrayHasKey('main_website_store', $this->info->fetchGroupMap());
    }

    #[Test]
    public function fetchesDefaultAttributeSet(): void
    {
        $this->assertEquals(
            [
                'catalog_product' => 4,
                'catalog_category' => 3
            ],
            $this->info->fetchDefaultEntityAttributeSet('catalog_product', 'catalog_category')
        );
    }

    #[Test]
    public function detectsExistingAndMissingBaseTablesViaInformationSchema(): void
    {
        $this->assertTrue($this->info->hasTable('catalog_product_entity'));
        $this->assertFalse($this->info->hasTable('non_existent_migration_table'));
    }
}
