<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class InventoryExport
{
    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory
    ) {
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter),
            $csvFactory
        );
    }

    public function exportSources(string $fileName = 'inventory_source.csv'): void
    {
        $this->exportTable(
            'inventory_source',
            $fileName,
            [
                'source_code',
                'name',
                'enabled',
                'country_id',
                'postcode',
                'description',
                'latitude',
                'longitude',
                'region_id',
                'region',
                'city',
                'street',
                'contact_name',
                'email',
                'phone',
                'fax',
                'use_default_carrier_config',
            ],
            ['source_code ASC'],
            static fn (array $row): array => [
                'source_code' => (string)$row['source_code'],
                'name' => (string)$row['name'],
                'enabled' => (int)$row['enabled'],
                'country_id' => (string)$row['country_id'],
                'postcode' => (string)$row['postcode'],
                'description' => $row['description'] !== null ? (string)$row['description'] : '',
                'latitude' => $row['latitude'] !== null ? (string)$row['latitude'] : '',
                'longitude' => $row['longitude'] !== null ? (string)$row['longitude'] : '',
                'region_id' => $row['region_id'] !== null ? (string)$row['region_id'] : '',
                'region' => $row['region'] !== null ? (string)$row['region'] : '',
                'city' => $row['city'] !== null ? (string)$row['city'] : '',
                'street' => $row['street'] !== null ? (string)$row['street'] : '',
                'contact_name' => $row['contact_name'] !== null ? (string)$row['contact_name'] : '',
                'email' => $row['email'] !== null ? (string)$row['email'] : '',
                'phone' => $row['phone'] !== null ? (string)$row['phone'] : '',
                'fax' => $row['fax'] !== null ? (string)$row['fax'] : '',
                'use_default_carrier_config' => (int)$row['use_default_carrier_config'],
            ]
        );
    }

    public function exportStocks(string $fileName = 'inventory_stock.csv'): void
    {
        $this->exportTable(
            'inventory_stock',
            $fileName,
            ['stock_id', 'name'],
            ['stock_id ASC'],
            static fn (array $row): array => [
                'stock_id' => (int)$row['stock_id'],
                'name' => (string)$row['name'],
            ]
        );
    }

    public function exportSourceStockLinks(string $fileName = 'inventory_source_stock_link.csv'): void
    {
        $this->exportTable(
            'inventory_source_stock_link',
            $fileName,
            ['stock_id', 'source_code', 'priority'],
            ['stock_id ASC', 'priority ASC', 'source_code ASC'],
            static fn (array $row): array => [
                'stock_id' => (int)$row['stock_id'],
                'source_code' => (string)$row['source_code'],
                'priority' => (int)$row['priority'],
            ]
        );
    }

    public function exportSalesChannels(string $fileName = 'inventory_stock_sales_channel.csv'): void
    {
        $this->exportTable(
            'inventory_stock_sales_channel',
            $fileName,
            ['type', 'code', 'stock_id'],
            ['type ASC', 'code ASC'],
            static function (array $row): ?array {
                $type = (string)$row['type'];
                $code = (string)$row['code'];
                if ($type === 'website' && $code === 'admin') {
                    return null;
                }

                return [
                    'type' => $type,
                    'code' => $code,
                    'stock_id' => (int)$row['stock_id'],
                ];
            }
        );
    }

    public function exportSourceItems(string $fileName = 'inventory_source_item.csv'): void
    {
        $this->exportTable(
            'inventory_source_item',
            $fileName,
            ['source_code', 'sku', 'quantity', 'status'],
            ['source_item_id ASC'],
            static fn (array $row): array => [
                'source_code' => (string)$row['source_code'],
                'sku' => (string)$row['sku'],
                'quantity' => (string)$row['quantity'],
                'status' => (int)$row['status'],
            ]
        );
    }

    /**
     * @param list<string> $columns
     * @param list<string> $order
     * @param callable(array<string, mixed>): ?array<string, mixed> $mapper
     */
    private function exportTable(
        string $table,
        string $fileName,
        array $columns,
        array $order,
        callable $mapper
    ): void {
        if (!$this->info->hasTable($table)) {
            return;
        }

        $writer = $this->csvFactory->createWriter($fileName, $columns);
        $select = $this->sql->select($table)
            ->columns($columns)
            ->order($order);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $mapped = $mapper($row);
            if ($mapped !== null) {
                $writer->write($mapped);
            }
        }
    }
}
