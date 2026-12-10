<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class TaxExport
{
    private readonly CustomerGroupExport $customerGroupExport;

    public function __construct(
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory,
        ?CustomerGroupExport $customerGroupExport = null
    ) {
        $this->customerGroupExport = $customerGroupExport ?? new CustomerGroupExport($sql, $csvFactory);
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        return new self(new Sql($adapter), $csvFactory);
    }

    public function exportTaxClasses(string $fileName = 'tax_class.csv'): void
    {
        $writer = $this->csvFactory->createWriter($fileName, ['class_name', 'class_type']);
        $select = $this->sql->select('tax_class')
            ->columns(['class_name', 'class_type'])
            ->order(['class_type ASC', 'class_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'class_name' => (string)$row['class_name'],
                'class_type' => (string)$row['class_type'],
            ]);
        }
    }

    public function exportTaxRates(string $fileName = 'tax_rate.csv'): void
    {
        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['code', 'tax_country_id', 'tax_region_id', 'tax_postcode', 'rate', 'zip_is_range', 'zip_from', 'zip_to']
        );

        $select = $this->sql->select('tax_calculation_rate')
            ->columns([
                'code',
                'tax_country_id',
                'tax_region_id',
                'tax_postcode',
                'rate',
                'zip_is_range',
                'zip_from',
                'zip_to',
            ])
            ->order('tax_calculation_rate_id ASC');

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'code' => (string)$row['code'],
                'tax_country_id' => (string)$row['tax_country_id'],
                'tax_region_id' => (int)$row['tax_region_id'],
                'tax_postcode' => $row['tax_postcode'] !== null ? (string)$row['tax_postcode'] : '*',
                'rate' => (string)$row['rate'],
                'zip_is_range' => (int)($row['zip_is_range'] ?? 0),
                'zip_from' => $row['zip_from'] !== null ? (string)$row['zip_from'] : '',
                'zip_to' => $row['zip_to'] !== null ? (string)$row['zip_to'] : '',
            ]);
        }
    }

    public function exportTaxRules(string $fileName = 'tax_rule.csv'): void
    {
        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['code', 'priority', 'position', 'calculate_subtotal']
        );

        $select = $this->sql->select('tax_calculation_rule')
            ->columns(['code', 'priority', 'position', 'calculate_subtotal'])
            ->order('tax_calculation_rule_id ASC');

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'code' => (string)$row['code'],
                'priority' => (int)$row['priority'],
                'position' => (int)$row['position'],
                'calculate_subtotal' => (int)$row['calculate_subtotal'],
            ]);
        }
    }

    public function exportTaxCalculations(string $fileName = 'tax_calculation.csv'): void
    {
        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['rule_code', 'rate_code', 'customer_tax_class', 'product_tax_class']
        );

        $select = $this->sql->select(['calculation' => 'tax_calculation'])
            ->columns([])
            ->join(
                ['rule' => 'tax_calculation_rule'],
                'rule.tax_calculation_rule_id = calculation.tax_calculation_rule_id',
                ['rule_code' => 'code']
            )
            ->join(
                ['rate' => 'tax_calculation_rate'],
                'rate.tax_calculation_rate_id = calculation.tax_calculation_rate_id',
                ['rate_code' => 'code']
            )
            ->join(
                ['customer_class' => 'tax_class'],
                'customer_class.class_id = calculation.customer_tax_class_id',
                ['customer_tax_class' => 'class_name']
            )
            ->join(
                ['product_class' => 'tax_class'],
                'product_class.class_id = calculation.product_tax_class_id',
                ['product_tax_class' => 'class_name']
            )
            ->order([
                'rule.code ASC',
                'rate.code ASC',
                'customer_class.class_name ASC',
                'product_class.class_name ASC',
            ]);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'rule_code' => (string)$row['rule_code'],
                'rate_code' => (string)$row['rate_code'],
                'customer_tax_class' => (string)$row['customer_tax_class'],
                'product_tax_class' => (string)$row['product_tax_class'],
            ]);
        }
    }

    public function exportCustomerGroups(string $fileName = 'customer_group.csv'): void
    {
        $this->customerGroupExport->exportCustomerGroups($fileName);
    }
}
