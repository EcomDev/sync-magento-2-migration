<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class CustomerGroupExport
{
    public function __construct(
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory
    ) {
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        return new self(new Sql($adapter), $csvFactory);
    }

    public function exportCustomerGroups(string $fileName = 'customer_group.csv'): void
    {
        $writer = $this->csvFactory->createWriter($fileName, ['code', 'tax_class']);
        $select = $this->sql->select(['customer_group' => 'customer_group'])
            ->columns(['code' => 'customer_group_code', 'tax_class_id'])
            ->join(
                ['tax_class' => 'tax_class'],
                'tax_class.class_id = customer_group.tax_class_id',
                ['tax_class_name' => 'class_name'],
                Select::JOIN_LEFT
            )
            ->where(static function (Where $where): void {
                $where->greaterThan('customer_group.customer_group_id', 0);
            })
            ->order('customer_group.customer_group_id ASC');

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $taxClassName = (string)($row['tax_class_name'] ?? '');
            $writer->write([
                'code' => (string)$row['code'],
                'tax_class' => $taxClassName !== '' ? $taxClassName : (string)$row['tax_class_id'],
            ]);
        }
    }
}
