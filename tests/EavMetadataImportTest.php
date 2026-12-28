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

class EavMetadataImportTest extends TestCase
{
    private MagentoEavInfo $eavInfo;

    private EavMetadataImport $import;

    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();

        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);
        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|eav_|catalog_eav)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->import = EavMetadataImport::createFromAdapter($this->connection);

        $this->eavInfo = MagentoEavInfo::createFromAdapter($this->connection);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsNewProductAttribute(): void
    {
        $this->import->importAttributes(
            [
                [
                    'name' => 'Base Cost',
                    'code' => 'base_cost',
                    'type' => 'decimal',
                    'input' => 'text',
                    'scope' => 'global',
                    'option' => '0',
                    'default' => '',
                    'unique' => '0',
                    'required' => '1',
                    'validation' => 'validate-zero-or-greater',
                    'searchable' => '0',
                    'advanced_search' => '0',
                    'layered' => '0',
                    'layered_search' => '0',
                    'promotion' => '1',
                    'product_list' => '0',
                    'product_page' => '0',
                    'sortable' => '0',
                    'comparable' => '0',
                    'apply_to' => '',
                    'html' => '0',
                    'position' => '2',
                ],
            ]
        );

        $actualAttribute = $this->fetchAttributeInfo('base_cost');

        $this->assertEquals(
            [
                'name' => 'Base Cost',
                'code' => 'base_cost',
                'type' => 'decimal',
                'input' => 'text',
                'scope' => 'global',
                'option' => '0',
                'default' => '',
                'unique' => '0',
                'required' => '1',
                'validation' => 'validate-zero-or-greater',
                'searchable' => '0',
                'advanced_search' => '0',
                'layered' => '0',
                'layered_search' => '0',
                'promotion' => '1',
                'product_list' => '0',
                'product_page' => '0',
                'sortable' => '0',
                'comparable' => '0',
                'apply_to' => '',
                'html' => '0',
                'position' => '2',
                'additional_data' => '',
            ],
            $actualAttribute
        );
    }

    #[Test]
    public function updatesExistingAttribute(): void
    {
        $this->import->importAttributes(
            [
                [
                    'name' => 'Name',
                    'code' => 'name',
                    'type' => 'varchar',
                    'input' => 'text',
                    'scope' => 'global',
                    'option' => '0',
                    'default' => '',
                    'unique' => '0',
                    'required' => '1',
                    'validation' => 'validate-alphanum',
                    'searchable' => '0',
                    'advanced_search' => '0',
                    'layered' => '0',
                    'layered_search' => '0',
                    'promotion' => '1',
                    'product_list' => '0',
                    'product_page' => '0',
                    'sortable' => '0',
                    'comparable' => '0',
                    'apply_to' => 'simple,configurable,bundle',
                    'html' => '0',
                    'position' => '99',
                ],
            ]
        );

        $actualAttribute = $this->fetchAttributeInfo('name');

        $this->assertEquals(
            [
                'name' => 'Name',
                'code' => 'name',
                'type' => 'varchar',
                'input' => 'text',
                'scope' => 'global',
                'option' => '0',
                'default' => '',
                'unique' => '0',
                'required' => '1',
                'validation' => 'validate-alphanum',
                'searchable' => '0',
                'advanced_search' => '0',
                'layered' => '0',
                'layered_search' => '0',
                'promotion' => '1',
                'product_list' => '0',
                'product_page' => '0',
                'sortable' => '0',
                'comparable' => '0',
                'apply_to' => 'simple,configurable,bundle',
                'html' => '0',
                'position' => '99',
                'additional_data' => '',
            ],
            $actualAttribute
        );
    }

    #[Test]
    public function importsMultipleOptionAttribute(): void
    {
        $this->createMultipleOptionAttributes();

        $this->assertEquals(
            [
                [
                    'name' => 'choose_length',
                    'code' => 'choose_lenght',
                    'type' => 'int',
                    'input' => 'select',
                    'scope' => 'global',
                    'option' => '1',
                    'default' => '',
                    'unique' => '0',
                    'required' => '0',
                    'validation' => '',
                    'searchable' => '0',
                    'advanced_search' => '1',
                    'layered' => '0',
                    'layered_search' => '0',
                    'promotion' => '1',
                    'product_list' => '0',
                    'product_page' => '0',
                    'sortable' => '0',
                    'comparable' => '0',
                    'apply_to' => '',
                    'html' => '0',
                    'position' => '0',
                    'additional_data' => '',
                ],
                [
                    'name' => 'Percolator Type',
                    'code' => 'choose_percolator_type',
                    'type' => 'varchar',
                    'input' => 'multiselect',
                    'scope' => 'global',
                    'option' => '1',
                    'default' => '',
                    'unique' => '0',
                    'required' => '0',
                    'validation' => '',
                    'searchable' => '0',
                    'advanced_search' => '1',
                    'layered' => '1',
                    'layered_search' => '1',
                    'promotion' => '0',
                    'product_list' => '0',
                    'product_page' => '1',
                    'sortable' => '0',
                    'comparable' => '1',
                    'apply_to' => '',
                    'html' => '0',
                    'position' => '2',
                    'additional_data' => '',
                ],
            ],
            [
                $this->fetchAttributeInfo('choose_lenght'),
                $this->fetchAttributeInfo('choose_percolator_type'),
            ]
        );
    }

    #[Test]
    public function createsNewAttributeSetBasedOnDefaultAttributeset(): void
    {
        $this->createMultipleOptionAttributes();

        $this->import->importAttributeSets([
            ['set' => 'Pipe', 'group' => 'Pipe Attributes', 'attribute' => 'choose_percolator_type'],
            ['set' => 'Pipe', 'group' => 'Pipe Attributes', 'attribute' => 'choose_lenght'],
            ['set' => 'Bongs', 'group' => 'Bong Attributes', 'attribute' => 'choose_percolator_type'],
            ['set' => 'Bongs', 'group' => 'Bong Attributes', 'attribute' => 'choose_lenght'],
        ]);

        $this->assertEquals(
            [
                ['set' => 'Default', 'group' => 'Product Details', 'attribute' => 'name'],
                ['set' => 'Pipe', 'group' => 'Product Details', 'attribute' => 'name'],
                ['set' => 'Pipe', 'group' => 'Pipe Attributes', 'attribute' => 'choose_percolator_type'],
                ['set' => 'Pipe', 'group' => 'Pipe Attributes', 'attribute' => 'choose_lenght'],
                ['set' => 'Bongs', 'group' => 'Product Details', 'attribute' => 'name'],
                ['set' => 'Bongs', 'group' => 'Bong Attributes', 'attribute' => 'choose_percolator_type'],
                ['set' => 'Bongs', 'group' => 'Bong Attributes', 'attribute' => 'choose_lenght'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeSets(['name', 'choose_percolator_type', 'choose_lenght']))
        );
    }


    #[Test]
    public function propagatesCreatedAttributeSetGroupsIntoChildAttributeSet(): void
    {
        $this->createMultipleOptionAttributes();

        $this->import->importAttributeSets([
            ['set' => 'Default', 'group' => 'Shipping Limitations', 'attribute' => 'choose_lenght'],
            ['set' => 'Pipe', 'group' => 'Shipping Limitations', 'attribute' => 'choose_percolator_type'],
            ['set' => 'Bongs', 'group' => 'Shipping Limitations', 'attribute' => 'choose_percolator_type']
        ]);

        $this->assertEquals(
            [
                ['set' => 'Default', 'group' => 'Shipping Limitations', 'attribute' => 'choose_lenght'],
                ['set' => 'Pipe', 'group' => 'Shipping Limitations', 'attribute' => 'choose_lenght'],
                ['set' => 'Pipe', 'group' => 'Shipping Limitations', 'attribute' => 'choose_percolator_type'],
                ['set' => 'Bongs', 'group' => 'Shipping Limitations', 'attribute' => 'choose_lenght'],
                ['set' => 'Bongs', 'group' => 'Shipping Limitations', 'attribute' => 'choose_percolator_type'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeSets(['choose_percolator_type', 'choose_lenght']))
        );
    }

    #[Test]
    public function createsNewAttributeOptions(): void
    {
        $this->createMultipleOptionAttributes();

        $this->import->importAttributeOptions([
            ['attribute' => 'choose_lenght', 'option' => 'Option A', 'position' => 1],
            ['attribute' => 'choose_lenght', 'option' => 'Option B', 'position' => 2],
            ['attribute' => 'choose_percolator_type', 'option' => 'Option D', 'position' => 10],
            ['attribute' => 'choose_percolator_type', 'option' => 'Option C', 'position' => 20],
        ]);

        $attributeOptions = $this->eavInfo->fetchAttributeOptions(
            'catalog_product',
            ['choose_lenght', 'choose_percolator_type']
        );

        $this->assertEquals(
            [
                'choose_lenght' => [
                    'Option A',
                    'Option B'
                ],
                'choose_percolator_type' => [
                    'Option D',
                    'Option C'
                ]
            ],
            [
                'choose_lenght' => array_values($attributeOptions['choose_lenght']),
                'choose_percolator_type' => array_values($attributeOptions['choose_percolator_type']),
            ]
        );
    }

    #[Test]
    public function importsLocalizedAttributeLabels(): void
    {
        $this->import->importAttributeLabels([
            ['attribute' => 'color', 'store' => 'eu_en', 'label' => 'Farbe'],
            ['attribute' => 'color', 'store' => 'uk_en', 'label' => 'Colour'],
        ]);

        $this->assertSame(
            [
                ['attribute' => 'color', 'store' => 'eu_en', 'label' => 'Farbe'],
                ['attribute' => 'color', 'store' => 'uk_en', 'label' => 'Colour'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeLabels(['color']))
        );
    }

    #[Test]
    public function updatesExistingLocalizedAttributeLabels(): void
    {
        $this->import->importAttributeLabels([
            ['attribute' => 'color', 'store' => 'eu_en', 'label' => 'Farbe'],
        ]);

        $this->import->importAttributeLabels([
            ['attribute' => 'color', 'store' => 'eu_en', 'label' => 'Farbton'],
        ]);

        $this->assertSame(
            [
                ['attribute' => 'color', 'store' => 'eu_en', 'label' => 'Farbton'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeLabels(['color']))
        );
    }

    #[Test]
    public function importsLocalizedAttributeOptionLabels(): void
    {
        $this->import->importAttributeOptions([
            ['attribute' => 'color', 'option' => 'Black', 'position' => '1'],
        ]);

        $this->import->importAttributeOptionLabels([
            ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Schwarz'],
        ]);

        $this->assertSame(
            [
                ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Schwarz'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeOptionLabels(['color']))
        );
    }

    #[Test]
    public function updatesExistingLocalizedAttributeOptionLabels(): void
    {
        $this->import->importAttributeOptions([
            ['attribute' => 'color', 'option' => 'Black', 'position' => '1'],
        ]);
        $this->import->importAttributeOptionLabels([
            ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Schwarz'],
        ]);

        $this->import->importAttributeOptionLabels([
            ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Tiefschwarz'],
        ]);

        $this->assertSame(
            [
                ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Tiefschwarz'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeOptionLabels(['color']))
        );
    }

    #[Test]
    public function importsAttributeOptionSwatches(): void
    {
        $this->import->importAttributeOptions([
            ['attribute' => 'color', 'option' => 'Black', 'position' => '1'],
        ]);

        $this->import->importAttributeOptionSwatches([
            ['attribute' => 'color', 'option' => 'Black', 'swatch_type' => '1', 'value' => '#000000'],
        ]);

        $this->assertSame(
            [
                ['attribute' => 'color', 'option' => 'Black', 'swatch_type' => 1, 'value' => '#000000'],
            ],
            iterator_to_array($this->eavInfo->fetchAttributeOptionSwatches(['color']))
        );
    }

    #[Test]
    public function preservesCoreAttributeSourceModelAndExistingAdditionalDataOnUpdate(): void
    {
        $beforeSourceModel = $this->fetchRawAttributeColumn('visibility', 'source_model');
        $this->assertNotNull($beforeSourceModel);

        $swatchJson = '{"swatch_input_type":"visual","update_product_preview_image":"1","use_product_image_for_swatch":"0"}';
        $colorAttributeId = $this->eavInfo->fetchAllProductAttributeIds()['color'];
        $update = $this->sql->update('catalog_eav_attribute')
            ->set(['additional_data' => $swatchJson])
            ->where(['attribute_id' => $colorAttributeId]);
        $this->sql->prepareStatementForSqlObject($update)->execute();

        $visibilityConfig = current(iterator_to_array($this->eavInfo->fetchProductAttributeConfiguration(['visibility'])));
        $colorConfig = current(iterator_to_array($this->eavInfo->fetchProductAttributeConfiguration(['color'])));
        unset($colorConfig['additional_data']);

        $this->import->importAttributes([
            ['name' => 'Visibility', 'code' => 'visibility', 'type' => 'int'] + $visibilityConfig,
            ['name' => 'Color', 'code' => 'color', 'type' => 'int'] + $colorConfig,
        ]);

        $this->assertEquals(
            [
                'visibility_source_model' => $beforeSourceModel,
                'color_additional_data' => $swatchJson,
            ],
            [
                'visibility_source_model' => $this->fetchRawAttributeColumn('visibility', 'source_model'),
                'color_additional_data' => $this->fetchAttributeInfo('color')['additional_data'],
            ]
        );
    }

    #[Test]
    public function assignsBackendModelForMultiselectAttribute(): void
    {
        $this->createMultipleOptionAttributes();

        $this->assertEquals(
            'Magento\\Eav\\Model\\Entity\\Attribute\\Backend\\ArrayBackend',
            $this->fetchRawAttributeColumn('choose_percolator_type', 'backend_model')
        );
    }

    #[Test]
    public function deduplicatesDuplicateAttributeOptionsOnImport(): void
    {
        $this->createMultipleOptionAttributes();

        $this->import->importAttributeOptions([
            ['attribute' => 'choose_lenght', 'option' => 'Dup Option', 'position' => 1],
            ['attribute' => 'choose_lenght', 'option' => 'Dup Option', 'position' => 2],
        ]);

        $options = $this->eavInfo->fetchAttributeOptions('catalog_product', ['choose_lenght'])['choose_lenght'];
        $this->assertEquals(['Dup Option'], array_values($options));
    }

    #[Test]
    public function updatesLocalizedAttributeOptionLabelsInPlaceWithoutChangingPrimaryKey(): void
    {
        $this->import->importAttributeOptions([
            ['attribute' => 'color', 'option' => 'Black', 'position' => '1'],
        ]);
        $this->import->importAttributeOptionLabels([
            ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Schwarz'],
        ]);

        $storeId = $this->eavInfo->fetchStoreMap()['eu_en'];
        $optionId = array_key_first($this->eavInfo->fetchAttributeOptions('catalog_product', ['color'])['color']);
        $initialValueId = $this->fetchOptionValueId($optionId, $storeId);

        $this->import->importAttributeOptionLabels([
            ['attribute' => 'color', 'option' => 'Black', 'store' => 'eu_en', 'label' => 'Tiefschwarz'],
        ]);

        $this->assertSame($initialValueId, $this->fetchOptionValueId($optionId, $storeId));
    }

    #[Test]
    public function backfillsEmptyBackendModelForMultiselectAttributeOnUpdate(): void
    {
        $this->createMultipleOptionAttributes();
        $multiselectAttributeId = $this->eavInfo->fetchAllProductAttributeIds()['choose_percolator_type'];
        $this->updateAttributeBackendModel($multiselectAttributeId, '');

        $this->createMultipleOptionAttributes();

        $this->assertSame(
            'Magento\\Eav\\Model\\Entity\\Attribute\\Backend\\ArrayBackend',
            $this->fetchRawAttributeColumn('choose_percolator_type', 'backend_model')
        );
    }

    #[Test]
    public function preservesExistingCustomBackendModelOnUpdate(): void
    {
        $this->createMultipleOptionAttributes();
        $multiselectAttributeId = $this->eavInfo->fetchAllProductAttributeIds()['choose_percolator_type'];
        $customBackendModel = 'Custom\\Module\\Model\\Attribute\\Backend\\CustomArray';
        $this->updateAttributeBackendModel($multiselectAttributeId, $customBackendModel);

        $this->createMultipleOptionAttributes();

        $this->assertSame(
            $customBackendModel,
            $this->fetchRawAttributeColumn('choose_percolator_type', 'backend_model')
        );
    }

    private function updateAttributeBackendModel(int $attributeId, string $backendModel): void
    {
        $update = $this->sql->update('eav_attribute')
            ->set(['backend_model' => $backendModel])
            ->where(['attribute_id' => $attributeId]);
        $this->sql->prepareStatementForSqlObject($update)->execute();
    }

    private function fetchRawAttributeColumn(string $attributeCode, string $column): ?string
    {
        $select = $this->sql->select(['attribute' => 'eav_attribute'])
            ->columns([$column])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where([
                'entity_type.entity_type_code' => 'catalog_product',
                'attribute.attribute_code' => $attributeCode,
            ]);

        $rows = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute()));

        return isset($rows[0][$column]) ? (string)$rows[0][$column] : null;
    }

    private function fetchOptionValueId(int $optionId, int $storeId): ?int
    {
        $select = $this->sql->select('eav_attribute_option_value')
            ->columns(['value_id'])
            ->where([
                'option_id' => $optionId,
                'store_id' => $storeId,
            ]);

        $rows = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute()));

        return $rows ? (int)$rows[0]['value_id'] : null;
    }


    private function fetchAttributeInfo(string $attributeCode): array
    {
        $actualAttribute =
            $this->eavInfo->fetchProductAttributes()[$attributeCode]
            + current(iterator_to_array($this->eavInfo->fetchProductAttributeConfiguration([$attributeCode])));

        return $actualAttribute;
    }

    private function createMultipleOptionAttributes(): void
    {
        $this->import->importAttributes(
            [
                [
                    'name' => 'choose_length',
                    'code' => 'choose_lenght',
                    'type' => 'int',
                    'input' => 'select',
                    'scope' => 'global',
                    'option' => '1',
                    'default' => '',
                    'unique' => '0',
                    'required' => '0',
                    'validation' => '',
                    'searchable' => '0',
                    'advanced_search' => '1',
                    'layered' => '0',
                    'layered_search' => '0',
                    'promotion' => '1',
                    'product_list' => '0',
                    'product_page' => '0',
                    'sortable' => '0',
                    'comparable' => '0',
                    'apply_to' => '',
                    'html' => '0',
                    'position' => '0',
                    'additional_data' => '',
                ],
                [
                    'name' => 'Percolator Type',
                    'code' => 'choose_percolator_type',
                    'type' => 'varchar',
                    'input' => 'multiselect',
                    'scope' => 'global',
                    'option' => '1',
                    'default' => '',
                    'unique' => '0',
                    'required' => '0',
                    'validation' => '',
                    'searchable' => '0',
                    'advanced_search' => '1',
                    'layered' => '1',
                    'layered_search' => '1',
                    'promotion' => '0',
                    'product_list' => '0',
                    'product_page' => '1',
                    'sortable' => '0',
                    'comparable' => '1',
                    'apply_to' => '',
                    'html' => '0',
                    'position' => '2',
                    'additional_data' => '',
                ],
            ]
        );
    }

}
