<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\IdentifierNotResolved;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class TaxImport
{
    private const int BATCH_SIZE = 2000;
    private const array VALID_CLASS_TYPES = ['PRODUCT', 'CUSTOMER'];

    private readonly TableResolverFactory $resolverFactory;
    private readonly CatalogLookup $lookup;
    private readonly CustomerGroupImport $customerGroupImport;

    public function __construct(
        MagentoEavInfo $info,
        private readonly Sql $sql,
        ?TableResolverFactory $resolverFactory = null,
        ?CatalogLookup $lookup = null,
        ?CustomerGroupImport $customerGroupImport = null
    ) {
        $this->resolverFactory = $resolverFactory ?? new TableResolverFactory($sql);
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
        $this->customerGroupImport = $customerGroupImport ?? new CustomerGroupImport(
            $info,
            $sql,
            $this->resolverFactory,
            $this->lookup
        );
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $info = MagentoEavInfo::createFromAdapter($adapter);
        $sql = new Sql($adapter);
        $resolverFactory = new TableResolverFactory($sql);
        $lookup = new CatalogLookup($info, $sql);

        return new self($info, $sql, $resolverFactory, $lookup);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importTaxClasses(iterable $rows): void
    {
        $resolvers = [];
        $inserts = [];
        foreach (self::VALID_CLASS_TYPES as $classType) {
            $resolver = $this->resolverFactory
                ->createSingleValueResolver('tax_class', 'class_name', 'class_id')
                ->withCaseInsensitiveKeys()
                ->withFilter(['class_type' => $classType])
                ->withAutoIncrement(['class_type' => $classType]);

            $resolvers[$classType] = $resolver;
            $inserts[$classType] = InsertOnDuplicate::create(
                'tax_class',
                ['class_id', 'class_name', 'class_type']
            )
                ->withResolver($resolver)
                ->onDuplicate(['class_name', 'class_type']);
        }

        foreach ($rows as $row) {
            $className = (string)($row['class_name'] ?? '');
            $classType = (string)($row['class_type'] ?? '');
            if ($className === '' || !isset($inserts[$classType])) {
                continue;
            }

            $inserts[$classType] = $inserts[$classType]
                ->withRow($resolvers[$classType]->unresolved($className), $className, $classType)
                ->flushIfLimitReached($this->sql);
        }

        foreach ($inserts as $insert) {
            $insert->executeIfNotEmpty($this->sql);
        }
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importTaxRates(iterable $rows): void
    {
        $rateResolver = $this->resolverFactory
            ->createSingleValueResolver('tax_calculation_rate', 'code', 'tax_calculation_rate_id')
            ->withCaseInsensitiveKeys()
            ->withAutoIncrement([
                'tax_country_id' => 'US',
                'tax_region_id' => 0,
                'tax_postcode' => '*',
                'rate' => 0,
            ]);

        $updateColumns = [
            'tax_country_id',
            'tax_region_id',
            'tax_postcode',
            'code',
            'rate',
            'zip_is_range',
            'zip_from',
            'zip_to',
        ];

        $insert = InsertOnDuplicate::create(
            'tax_calculation_rate',
            array_merge(['tax_calculation_rate_id'], $updateColumns)
        )
            ->withResolver($rateResolver)
            ->onDuplicate($updateColumns);

        foreach ($rows as $row) {
            $code = (string)($row['code'] ?? '');
            $taxCountryId = (string)($row['tax_country_id'] ?? '');
            $rate = (string)($row['rate'] ?? '');
            if ($code === '' || $taxCountryId === '' || !is_numeric($rate)) {
                continue;
            }

            $insert = $insert
                ->withRow(
                    $rateResolver->unresolved($code),
                    $taxCountryId,
                    isset($row['tax_region_id']) && $row['tax_region_id'] !== '' ? (int)$row['tax_region_id'] : 0,
                    isset($row['tax_postcode']) && $row['tax_postcode'] !== '' ? (string)$row['tax_postcode'] : '*',
                    $code,
                    $rate,
                    isset($row['zip_is_range']) && $row['zip_is_range'] !== '' ? (int)$row['zip_is_range'] : 0,
                    isset($row['zip_from']) && $row['zip_from'] !== '' ? (int)$row['zip_from'] : null,
                    isset($row['zip_to']) && $row['zip_to'] !== '' ? (int)$row['zip_to'] : null
                )
                ->flushIfLimitReached($this->sql);
        }

        $insert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importTaxRules(iterable $rows): void
    {
        $ruleResolver = $this->resolverFactory
            ->createSingleValueResolver('tax_calculation_rule', 'code', 'tax_calculation_rule_id')
            ->withCaseInsensitiveKeys()
            ->withAutoIncrement([
                'priority' => 0,
                'position' => 0,
                'calculate_subtotal' => 0,
            ]);

        $updateColumns = ['code', 'priority', 'position', 'calculate_subtotal'];

        $insert = InsertOnDuplicate::create(
            'tax_calculation_rule',
            array_merge(['tax_calculation_rule_id'], $updateColumns)
        )
            ->withResolver($ruleResolver)
            ->onDuplicate($updateColumns);

        foreach ($rows as $row) {
            $code = (string)($row['code'] ?? '');
            if ($code === '') {
                continue;
            }

            $insert = $insert
                ->withRow(
                    $ruleResolver->unresolved($code),
                    $code,
                    (int)($row['priority'] ?? 0),
                    (int)($row['position'] ?? 0),
                    (int)($row['calculate_subtotal'] ?? 0)
                )
                ->flushIfLimitReached($this->sql);
        }

        $insert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importTaxCalculations(iterable $rows): void
    {
        $taxClassMap = $this->lookup->fetchTaxClassMap();
        $ruleResolver = $this->resolverFactory
            ->createSingleValueResolver('tax_calculation_rule', 'code', 'tax_calculation_rule_id')
            ->withCaseInsensitiveKeys();
        $rateResolver = $this->resolverFactory
            ->createSingleValueResolver('tax_calculation_rate', 'code', 'tax_calculation_rate_id')
            ->withCaseInsensitiveKeys();

        $pending = [];
        foreach ($rows as $row) {
            $ruleCode = (string)($row['rule_code'] ?? '');
            $rateCode = (string)($row['rate_code'] ?? '');
            $customerTaxClass = (string)($row['customer_tax_class'] ?? '');
            $productTaxClass = (string)($row['product_tax_class'] ?? '');

            if ($ruleCode === '' || $rateCode === '' || $customerTaxClass === '' || $productTaxClass === '') {
                continue;
            }

            $customerTaxClassId = $taxClassMap[strtolower($customerTaxClass) . '|CUSTOMER'] ?? null;
            $productTaxClassId = $taxClassMap[strtolower($productTaxClass) . '|PRODUCT'] ?? null;
            if ($customerTaxClassId === null || $productTaxClassId === null) {
                continue;
            }

            $pending[] = [
                'rule' => $ruleResolver->unresolved($ruleCode),
                'rate' => $rateResolver->unresolved($rateCode),
                'customer_tax_class_id' => $customerTaxClassId,
                'product_tax_class_id' => $productTaxClassId,
            ];
        }

        if (!$pending) {
            return;
        }

        $affectedRuleIds = [];
        $dedupedCalculations = [];
        foreach ($pending as $entry) {
            try {
                $ruleId = $ruleResolver->resolve($entry['rule']);
                $rateId = $rateResolver->resolve($entry['rate']);
            } catch (IdentifierNotResolved) {
                continue;
            }

            $affectedRuleIds[$ruleId] = $ruleId;
            $tupleKey = sprintf('%d|%d|%d|%d', $rateId, $ruleId, $entry['customer_tax_class_id'], $entry['product_tax_class_id']);
            $dedupedCalculations[$tupleKey] = [
                $rateId,
                $ruleId,
                $entry['customer_tax_class_id'],
                $entry['product_tax_class_id'],
            ];
        }

        if (!$dedupedCalculations) {
            return;
        }

        Transaction::run($this->sql, function () use ($affectedRuleIds, $dedupedCalculations): void {
            $existingCalculations = $this->fetchExistingTaxCalculations(array_values($affectedRuleIds));

            $deleteIds = [];
            foreach ($existingCalculations as $tupleKey => $calculationId) {
                if (!isset($dedupedCalculations[$tupleKey])) {
                    $deleteIds[] = $calculationId;
                }
            }

            foreach (array_chunk($deleteIds, self::BATCH_SIZE) as $deleteIdChunk) {
                $delete = $this->sql->delete('tax_calculation')
                    ->where(['tax_calculation_id' => $deleteIdChunk]);
                $this->sql->prepareStatementForSqlObject($delete)->execute();
            }

            $insert = InsertOnDuplicate::create(
                'tax_calculation',
                [
                    'tax_calculation_rate_id',
                    'tax_calculation_rule_id',
                    'customer_tax_class_id',
                    'product_tax_class_id',
                ]
            );

            foreach ($dedupedCalculations as $tupleKey => [$rateId, $ruleId, $customerTaxClassId, $productTaxClassId]) {
                if (isset($existingCalculations[$tupleKey])) {
                    continue;
                }

                $insert = $insert
                    ->withRow($rateId, $ruleId, $customerTaxClassId, $productTaxClassId)
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importCustomerGroups(iterable $rows): void
    {
        $this->customerGroupImport->importCustomerGroups($rows);
    }

    /**
     * @param list<int> $ruleIds
     * @return array<string, int>
     */
    private function fetchExistingTaxCalculations(array $ruleIds): array
    {
        if (!$ruleIds) {
            return [];
        }

        $map = [];
        foreach (array_chunk($ruleIds, self::BATCH_SIZE) as $ruleIdChunk) {
            $select = $this->sql->select('tax_calculation')
                ->columns([
                    'tax_calculation_id',
                    'tax_calculation_rate_id',
                    'tax_calculation_rule_id',
                    'customer_tax_class_id',
                    'product_tax_class_id',
                ])
                ->where(['tax_calculation_rule_id' => $ruleIdChunk])
                ->order('tax_calculation_id ASC');

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $tupleKey = sprintf(
                    '%d|%d|%d|%d',
                    (int)$row['tax_calculation_rate_id'],
                    (int)$row['tax_calculation_rule_id'],
                    (int)$row['customer_tax_class_id'],
                    (int)$row['product_tax_class_id']
                );
                $map[$tupleKey] ??= (int)$row['tax_calculation_id'];
            }
        }

        return $map;
    }
}
