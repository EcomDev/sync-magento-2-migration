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

class TaxImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private TaxImport $taxImport;

    private ProductImport $productImport;

    private ProductInfo $productInfo;

    private TableRangeConditionGeneratorFactory $conditionFactory;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    private TaxExport $taxExport;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|tax_|customer_group$|catalog_product_)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->taxImport = TaxImport::createFromAdapter($this->connection);
        $this->productImport = ProductImport::createFromAdapter($this->connection);
        $this->productInfo = ProductInfoFactory::createFromAdapter($this->connection)
            ->withStoreMap(['us_en' => 'us_en', 'uk_en' => 'uk_en', 'eu_en' => 'eu_en'])
            ->create();
        $this->conditionFactory = TableRangeConditionGeneratorFactory::createFromAdapter($this->connection);
        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
        $this->taxExport = TaxExport::createFromAdapter($this->connection, $this->csvFactory);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsTaxClassesWhilePreservingBuiltInClassIds(): void
    {
        $initialTaxableGoodsId = $this->fetchTaxClassId('Taxable Goods', 'PRODUCT');
        $initialRetailCustomerId = $this->fetchTaxClassId('Retail Customer', 'CUSTOMER');

        $this->taxImport->importTaxClasses($this->euTaxClasses());
        $this->taxImport->importTaxClasses($this->euTaxClasses());

        $this->assertSame($initialTaxableGoodsId, $this->fetchTaxClassId('Taxable Goods', 'PRODUCT'));
        $this->assertSame($initialRetailCustomerId, $this->fetchTaxClassId('Retail Customer', 'CUSTOMER'));
        $this->assertGreaterThan(0, $this->fetchTaxClassId('Reduced VAT Goods', 'PRODUCT'));
        $this->assertGreaterThan(0, $this->fetchTaxClassId('EU B2B Reverse Charge', 'CUSTOMER'));
    }

    #[Test]
    public function importsAndUpdatesTaxRatesIncludingZipRangeColumns(): void
    {
        $this->taxImport->importTaxRates($this->euTaxRates());
        $initialRateId = $this->fetchTaxRateRow('EU-DE-STD-19.0')['tax_calculation_rate_id'];

        $updatedRates = $this->euTaxRates();
        $updatedRates[0]['rate'] = '20.0000';
        $this->taxImport->importTaxRates($updatedRates);

        $updatedStandard = $this->fetchTaxRateRow('EU-DE-STD-19.0');
        $rangeRate = $this->fetchTaxRateRow('EU-NL-RANGE-21.0');
        $this->assertSame($initialRateId, $updatedStandard['tax_calculation_rate_id']);
        $this->assertSame('20.0000', (string)$updatedStandard['rate']);
        $this->assertSame(1, (int)$rangeRate['zip_is_range']);
        $this->assertSame(1000, (int)$rangeRate['zip_from']);
        $this->assertSame(1999, (int)$rangeRate['zip_to']);
    }

    #[Test]
    public function importsAndUpdatesTaxRulesWithoutDuplicatingRows(): void
    {
        $this->taxImport->importTaxRules($this->euTaxRules());
        $initialRuleId = $this->fetchTaxRuleRow('EU Standard VAT (Retail)')['tax_calculation_rule_id'];

        $updatedRules = $this->euTaxRules();
        $updatedRules[0]['priority'] = '5';
        $this->taxImport->importTaxRules($updatedRules);

        $updatedRule = $this->fetchTaxRuleRow('EU Standard VAT (Retail)');
        $this->assertSame($initialRuleId, $updatedRule['tax_calculation_rule_id']);
        $this->assertSame(5, (int)$updatedRule['priority']);
    }

    #[Test]
    public function importsTaxCalculationsIdempotentlyWithoutRotatingPrimaryKeys(): void
    {
        $this->seedEuTaxDefinitions();
        $this->taxImport->importTaxCalculations($this->euTaxCalculations());
        $initialCalculationIds = $this->fetchTaxCalculationIds();

        $this->taxImport->importTaxCalculations($this->euTaxCalculations());

        $this->assertCount(4, $initialCalculationIds);
        $this->assertSame($initialCalculationIds, $this->fetchTaxCalculationIds());
    }

    #[Test]
    public function removesStaleTaxCalculationsWhenRuleAssignmentsChange(): void
    {
        $this->seedEuTaxDefinitions();
        $this->taxImport->importTaxCalculations($this->euTaxCalculations());

        $this->taxImport->importTaxCalculations([
            [
                'rule_code' => 'EU B2B Reverse Charge (0%)',
                'rate_code' => 'EU-DE-B2B-0.0',
                'customer_tax_class' => 'EU B2B Reverse Charge',
                'product_tax_class' => 'Taxable Goods',
            ],
        ]);

        $this->assertCount(3, $this->fetchTaxCalculationIds());
    }

    #[Test]
    public function importsCustomerGroupsResolvingTaxClassByNameAndNumericId(): void
    {
        $this->taxImport->importTaxClasses($this->euTaxClasses());
        $b2bTaxClassId = $this->fetchTaxClassId('EU B2B Reverse Charge', 'CUSTOMER');
        $retailTaxClassId = $this->fetchTaxClassId('Retail Customer', 'CUSTOMER');

        $this->taxImport->importCustomerGroups([
            ['code' => 'Wholesale EU B2B', 'tax_class' => 'EU B2B Reverse Charge'],
            ['code' => 'VIP Numeric', 'tax_class' => (string)$retailTaxClassId],
        ]);
        $initialB2bGroupId = $this->fetchCustomerGroupByCode('Wholesale EU B2B')['customer_group_id'];

        $this->taxImport->importCustomerGroups([
            ['code' => 'Wholesale EU B2B', 'tax_class' => 'EU B2B Reverse Charge'],
        ]);

        $b2bGroup = $this->fetchCustomerGroupByCode('Wholesale EU B2B');
        $vipGroup = $this->fetchCustomerGroupByCode('VIP Numeric');
        $this->assertSame($initialB2bGroupId, $b2bGroup['customer_group_id']);
        $this->assertSame($b2bTaxClassId, (int)$b2bGroup['tax_class_id']);
        $this->assertSame($retailTaxClassId, (int)$vipGroup['tax_class_id']);
    }

    #[Test]
    public function protectsZeroIdNotLoggedInCustomerGroupDuringImport(): void
    {
        $this->taxImport->importTaxClasses($this->euTaxClasses());
        $retailTaxClassId = $this->fetchTaxClassId('Retail Customer', 'CUSTOMER');

        $this->taxImport->importCustomerGroups([
            ['code' => 'NOT LOGGED IN', 'tax_class' => 'EU B2B Reverse Charge'],
        ]);

        $zeroGroup = $this->fetchCustomerGroupById(0);
        $this->assertSame('NOT LOGGED IN', $zeroGroup['customer_group_code']);
        $this->assertSame($retailTaxClassId, (int)$zeroGroup['tax_class_id']);
    }

    #[Test]
    public function exportsTaxTablesAndCustomerGroupsSymmetrically(): void
    {
        $this->seedEuTaxDefinitions();
        $this->taxImport->importTaxCalculations($this->euTaxCalculations());
        $this->taxImport->importCustomerGroups([
            ['code' => 'Wholesale EU B2B', 'tax_class' => 'EU B2B Reverse Charge'],
        ]);

        $this->taxExport->exportTaxClasses();
        $this->taxExport->exportTaxRates();
        $this->taxExport->exportTaxRules();
        $this->taxExport->exportTaxCalculations();
        $this->taxExport->exportCustomerGroups();

        $exportedClasses = iterator_to_array($this->csvFactory->createReader('tax_class.csv'));
        $exportedRates = iterator_to_array($this->csvFactory->createReader('tax_rate.csv'));
        $exportedRules = iterator_to_array($this->csvFactory->createReader('tax_rule.csv'));
        $exportedCalculations = iterator_to_array($this->csvFactory->createReader('tax_calculation.csv'));
        $exportedGroups = iterator_to_array($this->csvFactory->createReader('customer_group.csv'));

        $this->assertContains(['class_name' => 'Reduced VAT Goods', 'class_type' => 'PRODUCT'], $exportedClasses);
        $this->assertContains(
            [
                'code' => 'EU-NL-RANGE-21.0',
                'tax_country_id' => 'NL',
                'tax_region_id' => '0',
                'tax_postcode' => '1000-1999',
                'rate' => '21.0000',
                'zip_is_range' => '1',
                'zip_from' => '1000',
                'zip_to' => '1999',
            ],
            $exportedRates
        );
        $this->assertCount(3, $exportedRules);
        $this->assertCount(4, $exportedCalculations);
        $this->assertNotContains('NOT LOGGED IN', array_column($exportedGroups, 'code'));
        $this->assertContains(['code' => 'Wholesale EU B2B', 'tax_class' => 'EU B2B Reverse Charge'], $exportedGroups);
    }

    #[Test]
    public function resolvesProductTaxClassByNameAndNumericIdAndExportsClassNames(): void
    {
        $this->taxImport->importTaxClasses($this->euTaxClasses());
        $taxableGoodsId = $this->fetchTaxClassId('Taxable Goods', 'PRODUCT');
        $reducedVatId = $this->fetchTaxClassId('Reduced VAT Goods', 'PRODUCT');
        $this->productImport->importProducts([
            ['sku' => 'coffee-beans', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'espresso-machine', 'type' => 'simple', 'set' => 'Default'],
        ]);

        $this->productImport->importProductData([
            ['sku' => 'coffee-beans', 'attribute' => 'tax_class_id', 'store' => 'admin', 'value' => 'Reduced VAT Goods'],
            ['sku' => 'espresso-machine', 'attribute' => 'tax_class_id', 'store' => 'admin', 'value' => (string)$taxableGoodsId],
        ]);

        $this->assertSame($reducedVatId, $this->fetchProductTaxClassId('coffee-beans'));
        $this->assertSame($taxableGoodsId, $this->fetchProductTaxClassId('espresso-machine'));

        $productCondition = $this->conditionFactory->createForTable('catalog_product_entity', 'entity_id');
        $exportedTaxAttributes = array_values(array_filter(
            iterator_to_array($this->productInfo->fetchProductAttributes($productCondition)),
            static fn (array $row): bool => $row['attribute'] === 'tax_class_id'
        ));
        $this->assertEquals(
            [
                ['sku' => 'coffee-beans', 'attribute' => 'tax_class_id', 'value' => 'Reduced VAT Goods', 'store' => ''],
                ['sku' => 'espresso-machine', 'attribute' => 'tax_class_id', 'value' => 'Taxable Goods', 'store' => ''],
            ],
            $exportedTaxAttributes
        );
    }

    #[Test]
    public function resolvesCustomerGroupCodesAndBundlePercentageDiscountsInTierPrices(): void
    {
        $this->taxImport->importTaxClasses($this->euTaxClasses());
        $this->taxImport->importCustomerGroups([
            ['code' => 'Wholesale EU B2B', 'tax_class' => 'EU B2B Reverse Charge'],
        ]);
        $this->productImport->importProducts([
            ['sku' => 'coffee-beans', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'starter-bundle', 'type' => 'bundle', 'set' => 'Default'],
        ]);
        $tierRows = [
            [
                'sku' => 'coffee-beans',
                'customer_group_id' => 'Wholesale EU B2B',
                'website' => '',
                'all_groups' => '0',
                'qty' => '10',
                'value' => '18.50',
                'percentage_value' => '',
            ],
            [
                'sku' => 'starter-bundle',
                'customer_group_id' => '0',
                'website' => '',
                'all_groups' => '1',
                'qty' => '3',
                'value' => '0',
                'percentage_value' => '12.5',
            ],
        ];

        $this->productImport->importTierPrices($tierRows);
        $this->productImport->importTierPrices($tierRows);

        $productCondition = $this->conditionFactory->createForTable('catalog_product_entity', 'entity_id');
        $this->assertSame(
            [
                [
                    'sku' => 'coffee-beans',
                    'customer_group_id' => 'Wholesale EU B2B',
                    'website' => '',
                    'all_groups' => 0,
                    'qty' => 10.0,
                    'value' => 18.5,
                    'percentage_value' => '',
                ],
                [
                    'sku' => 'starter-bundle',
                    'customer_group_id' => 0,
                    'website' => '',
                    'all_groups' => 1,
                    'qty' => 3.0,
                    'value' => 0.0,
                    'percentage_value' => '12.50',
                ],
            ],
            iterator_to_array($this->productInfo->fetchProductTierPrices($productCondition))
        );
    }

    private function seedEuTaxDefinitions(): void
    {
        $this->taxImport->importTaxClasses($this->euTaxClasses());
        $this->taxImport->importTaxRates($this->euTaxRates());
        $this->taxImport->importTaxRules($this->euTaxRules());
    }

    /**
     * @return list<array<string, string>>
     */
    private function euTaxClasses(): array
    {
        return [
            ['class_name' => 'Taxable Goods', 'class_type' => 'PRODUCT'],
            ['class_name' => 'Reduced VAT Goods', 'class_type' => 'PRODUCT'],
            ['class_name' => 'Retail Customer', 'class_type' => 'CUSTOMER'],
            ['class_name' => 'EU B2B Reverse Charge', 'class_type' => 'CUSTOMER'],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function euTaxRates(): array
    {
        return [
            ['code' => 'EU-DE-STD-19.0', 'tax_country_id' => 'DE', 'tax_region_id' => '0', 'tax_postcode' => '*', 'rate' => '19.0000'],
            ['code' => 'EU-DE-RED-7.0', 'tax_country_id' => 'DE', 'tax_region_id' => '0', 'tax_postcode' => '*', 'rate' => '7.0000'],
            ['code' => 'EU-DE-B2B-0.0', 'tax_country_id' => 'DE', 'tax_region_id' => '0', 'tax_postcode' => '*', 'rate' => '0.0000'],
            [
                'code' => 'EU-NL-RANGE-21.0',
                'tax_country_id' => 'NL',
                'tax_region_id' => '0',
                'tax_postcode' => '1000-1999',
                'rate' => '21.0000',
                'zip_is_range' => '1',
                'zip_from' => '1000',
                'zip_to' => '1999',
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function euTaxRules(): array
    {
        return [
            ['code' => 'EU Standard VAT (Retail)', 'priority' => '1', 'position' => '1', 'calculate_subtotal' => '0'],
            ['code' => 'EU Reduced VAT (Food)', 'priority' => '1', 'position' => '2', 'calculate_subtotal' => '0'],
            ['code' => 'EU B2B Reverse Charge (0%)', 'priority' => '0', 'position' => '0', 'calculate_subtotal' => '0'],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function euTaxCalculations(): array
    {
        return [
            [
                'rule_code' => 'EU Standard VAT (Retail)',
                'rate_code' => 'EU-DE-STD-19.0',
                'customer_tax_class' => 'Retail Customer',
                'product_tax_class' => 'Taxable Goods',
            ],
            [
                'rule_code' => 'EU Reduced VAT (Food)',
                'rate_code' => 'EU-DE-RED-7.0',
                'customer_tax_class' => 'Retail Customer',
                'product_tax_class' => 'Reduced VAT Goods',
            ],
            [
                'rule_code' => 'EU B2B Reverse Charge (0%)',
                'rate_code' => 'EU-DE-B2B-0.0',
                'customer_tax_class' => 'EU B2B Reverse Charge',
                'product_tax_class' => 'Taxable Goods',
            ],
            [
                'rule_code' => 'EU B2B Reverse Charge (0%)',
                'rate_code' => 'EU-DE-B2B-0.0',
                'customer_tax_class' => 'EU B2B Reverse Charge',
                'product_tax_class' => 'Reduced VAT Goods',
            ],
        ];
    }

    private function fetchTaxClassId(string $className, string $classType): int
    {
        $select = $this->sql->select('tax_class')
            ->columns(['class_id'])
            ->where(['class_name' => $className, 'class_type' => $classType]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['class_id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchTaxRateRow(string $code): array
    {
        $select = $this->sql->select('tax_calculation_rate')->where(['code' => $code]);
        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchTaxRuleRow(string $code): array
    {
        $select = $this->sql->select('tax_calculation_rule')->where(['code' => $code]);
        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * @return list<int>
     */
    private function fetchTaxCalculationIds(): array
    {
        $select = $this->sql->select('tax_calculation')
            ->columns(['tax_calculation_id'])
            ->order('tax_calculation_id ASC');

        return array_map(
            static fn (array $row): int => (int)$row['tax_calculation_id'],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchCustomerGroupByCode(string $code): array
    {
        $select = $this->sql->select('customer_group')->where(['customer_group_code' => $code]);
        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchCustomerGroupById(int $groupId): array
    {
        $select = $this->sql->select('customer_group')->where(['customer_group_id' => $groupId]);
        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    private function fetchProductTaxClassId(string $sku): int
    {
        $eavInfo = MagentoEavInfo::createFromAdapter($this->connection);
        $taxAttributeId = $eavInfo->fetchAttributeIds('catalog_product', ['tax_class_id'])['tax_class_id'];

        $select = $this->sql->select(['attribute_value' => 'catalog_product_entity_int'])
            ->columns(['value'])
            ->join(
                ['product' => 'catalog_product_entity'],
                'product.entity_id = attribute_value.entity_id',
                []
            )
            ->where([
                'product.sku' => $sku,
                'attribute_value.attribute_id' => $taxAttributeId,
                'attribute_value.store_id' => 0,
            ]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['value'];
    }
}
