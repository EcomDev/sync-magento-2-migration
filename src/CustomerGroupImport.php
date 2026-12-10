<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Predicate\Operator;
use Laminas\Db\Sql\Sql;

class CustomerGroupImport
{
    private const string DEFAULT_CUSTOMER_TAX_CLASS_NAME = 'Retail Customer';
    private const int DEFAULT_CUSTOMER_TAX_CLASS_ID = 3;

    private readonly TableResolverFactory $resolverFactory;
    private readonly CatalogLookup $lookup;

    public function __construct(
        MagentoEavInfo $info,
        private readonly Sql $sql,
        ?TableResolverFactory $resolverFactory = null,
        ?CatalogLookup $lookup = null
    ) {
        $this->resolverFactory = $resolverFactory ?? new TableResolverFactory($sql);
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $info = MagentoEavInfo::createFromAdapter($adapter);
        $sql = new Sql($adapter);
        return new self($info, $sql, new TableResolverFactory($sql), new CatalogLookup($info, $sql));
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importCustomerGroups(iterable $rows): void
    {
        $zeroGroupCode = $this->lookup->fetchZeroCustomerGroupCode();
        $normalizedZeroCode = $zeroGroupCode !== null ? strtolower($zeroGroupCode) : null;
        $customerTaxClassMap = $this->lookup->fetchTaxClassMap('CUSTOMER');
        $defaultTaxClassId = $customerTaxClassMap[strtolower(self::DEFAULT_CUSTOMER_TAX_CLASS_NAME)]
            ?? self::DEFAULT_CUSTOMER_TAX_CLASS_ID;

        $groupResolver = $this->resolverFactory
            ->createSingleValueResolver('customer_group', 'customer_group_code', 'customer_group_id')
            ->withCaseInsensitiveKeys()
            ->withFilter([new Operator('customer_group_id', Operator::OPERATOR_GREATER_THAN, 0)])
            ->withAutoIncrement(['tax_class_id' => $defaultTaxClassId]);

        $insert = InsertOnDuplicate::create(
            'customer_group',
            ['customer_group_id', 'customer_group_code', 'tax_class_id']
        )
            ->withResolver($groupResolver)
            ->onDuplicate(['customer_group_code', 'tax_class_id']);

        foreach ($rows as $row) {
            $code = (string)($row['code'] ?? '');
            if ($code === '' || ($normalizedZeroCode !== null && strtolower($code) === $normalizedZeroCode)) {
                continue;
            }

            $taxClassId = $this->resolveTaxClassId(
                (string)($row['tax_class'] ?? ''),
                $customerTaxClassMap,
                $defaultTaxClassId
            );

            $insert = $insert
                ->withRow($groupResolver->unresolved($code), $code, $taxClassId)
                ->flushIfLimitReached($this->sql);
        }

        $insert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param array<string, int> $customerTaxClassMap
     */
    private function resolveTaxClassId(string $rawTaxClass, array $customerTaxClassMap, int $defaultTaxClassId): int
    {
        if ($rawTaxClass === '') {
            return $defaultTaxClassId;
        }

        if (is_numeric($rawTaxClass)) {
            return (int)$rawTaxClass;
        }

        return $customerTaxClassMap[strtolower($rawTaxClass)] ?? $defaultTaxClassId;
    }
}
