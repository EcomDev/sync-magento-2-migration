<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class InventoryImport
{
    private const int DEFAULT_STOCK_ID = 1;
    private const string DEFAULT_SOURCE_CODE = 'default';

    private const array REQUIRED_SOURCE_COLUMNS = [
        'source_code',
        'name',
        'enabled',
        'country_id',
        'postcode',
    ];

    private const array OPTIONAL_SOURCE_COLUMNS = [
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
    ];

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql
    ) {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter)
        );
    }

    /**
     * @param iterable<array<string, mixed>> $sources
     */
    public function importSources(iterable $sources): void
    {
        if (!$this->info->hasTable('inventory_source')) {
            return;
        }

        Transaction::run($this->sql, function () use ($sources): void {
            $insert = null;
            $optionalColumns = [];

            foreach ($sources as $row) {
                $sourceCode = (string)($row['source_code'] ?? '');
                if ($sourceCode === '') {
                    continue;
                }

                if ($insert === null) {
                    $optionalColumns = array_values(array_intersect(self::OPTIONAL_SOURCE_COLUMNS, array_keys($row)));
                    $columns = array_merge(self::REQUIRED_SOURCE_COLUMNS, $optionalColumns);
                    $updateColumns = array_values(array_diff($columns, ['source_code']));
                    $insert = InsertOnDuplicate::create('inventory_source', $columns)
                        ->onDuplicate($updateColumns);
                }

                $name = (string)($row['name'] ?? '');
                $countryId = (string)($row['country_id'] ?? '');
                $postcode = (string)($row['postcode'] ?? '');
                $enabled = $sourceCode === self::DEFAULT_SOURCE_CODE
                    ? 1
                    : $this->normalizeFlag($row['enabled'] ?? null, 1);

                $values = [
                    $sourceCode,
                    $name !== '' ? $name : $sourceCode,
                    $enabled,
                    $countryId !== '' ? $countryId : 'US',
                    $postcode !== '' ? $postcode : '00000',
                ];

                foreach ($optionalColumns as $column) {
                    $values[] = $this->normalizeOptionalSourceColumn($column, $row[$column] ?? null);
                }

                $insert = $insert
                    ->withRow(...$values)
                    ->flushIfLimitReached($this->sql);
            }

            if ($insert !== null) {
                $insert->executeIfNotEmpty($this->sql);
            }
        });
    }

    /**
     * @param iterable<array<string, mixed>> $stocks
     */
    public function importStocks(iterable $stocks): void
    {
        if (!$this->info->hasTable('inventory_stock')) {
            return;
        }

        Transaction::run($this->sql, function () use ($stocks): void {
            $insert = InsertOnDuplicate::create(
                'inventory_stock',
                ['stock_id', 'name']
            )->onDuplicate(['name']);

            foreach ($stocks as $row) {
                $stockId = (int)($row['stock_id'] ?? 0);
                $name = (string)($row['name'] ?? '');
                if ($stockId <= self::DEFAULT_STOCK_ID || $name === '') {
                    continue;
                }

                $insert = $insert
                    ->withRow($stockId, $name)
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $links
     */
    public function importSourceStockLinks(iterable $links): void
    {
        if (!$this->info->hasTable('inventory_source_stock_link')) {
            return;
        }

        Transaction::run($this->sql, function () use ($links): void {
            $stockLookup = $this->fetchStockLookup();
            $validSources = $this->fetchSourceCodes();
            if (!$stockLookup || !$validSources) {
                return;
            }

            $insert = InsertOnDuplicate::create(
                'inventory_source_stock_link',
                ['stock_id', 'source_code', 'priority']
            )->onDuplicate(['priority']);

            foreach ($links as $row) {
                $stockId = $stockLookup[(string)($row['stock_id'] ?? '')] ?? null;
                $sourceCode = (string)($row['source_code'] ?? '');
                if (
                    $stockId === null
                    || $stockId <= self::DEFAULT_STOCK_ID
                    || $sourceCode === ''
                    || !isset($validSources[$sourceCode])
                ) {
                    continue;
                }

                $priority = isset($row['priority']) && $row['priority'] !== ''
                    ? max(0, (int)$row['priority'])
                    : 1;

                $insert = $insert
                    ->withRow($stockId, $sourceCode, $priority)
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $channels
     */
    public function importSalesChannels(iterable $channels): void
    {
        if (!$this->info->hasTable('inventory_stock_sales_channel')) {
            return;
        }

        Transaction::run($this->sql, function () use ($channels): void {
            $stockLookup = $this->fetchStockLookup();
            if (!$stockLookup) {
                return;
            }

            $websiteMap = $this->info->fetchDirectWebsiteMap();

            $insert = InsertOnDuplicate::create(
                'inventory_stock_sales_channel',
                ['type', 'code', 'stock_id']
            )->onDuplicate(['stock_id']);

            foreach ($channels as $row) {
                $type = (string)($row['type'] ?? '');
                if ($type === '') {
                    $type = 'website';
                }

                $code = (string)($row['code'] ?? '');
                $stockId = $stockLookup[(string)($row['stock_id'] ?? '')] ?? null;
                if ($code === '' || $stockId === null) {
                    continue;
                }

                if ($type === 'website' && !isset($websiteMap[$code])) {
                    continue;
                }

                $insert = $insert
                    ->withRow($type, $code, $stockId)
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $sourceItems
     */
    public function importSourceItems(iterable $sourceItems): void
    {
        if (!$this->info->hasTable('inventory_source_item')) {
            return;
        }

        $validSources = $this->fetchSourceCodes();
        if (!$validSources) {
            return;
        }

        Transaction::run($this->sql, function () use ($sourceItems, $validSources): void {
            $sourceItemInsert = InsertOnDuplicate::create(
                'inventory_source_item',
                ['source_code', 'sku', 'quantity', 'status']
            )->onDuplicate(['quantity', 'status']);

            foreach ($sourceItems as $row) {
                $sourceCode = (string)($row['source_code'] ?? '');
                $sku = (string)($row['sku'] ?? '');
                if ($sourceCode === '' || $sku === '' || !isset($validSources[$sourceCode])) {
                    continue;
                }

                $sourceItemInsert = $sourceItemInsert
                    ->withRow(
                        $sourceCode,
                        $sku,
                        (float)($row['quantity'] ?? 0),
                        $this->normalizeFlag($row['status'] ?? null, 1)
                    )
                    ->flushIfLimitReached($this->sql);
            }

            $sourceItemInsert->executeIfNotEmpty($this->sql);
        });
    }

    private function normalizeFlag(mixed $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return (int)$value !== 0 ? 1 : 0;
    }

    private function normalizeOptionalSourceColumn(string $column, mixed $value): mixed
    {
        if ($column === 'use_default_carrier_config') {
            return $this->normalizeFlag($value, 1);
        }

        if ($value === null || $value === '') {
            return null;
        }

        if ($column === 'region_id') {
            return max(0, (int)$value);
        }

        return (string)$value;
    }

    /**
     * @return array<string, true>
     */
    private function fetchSourceCodes(): array
    {
        if (!$this->info->hasTable('inventory_source')) {
            return [];
        }

        $select = $this->sql->select('inventory_source')
            ->columns(['source_code']);

        $codes = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $codes[(string)$row['source_code']] = true;
        }
        return $codes;
    }

    /**
     * @return array<string, int>
     */
    private function fetchStockLookup(): array
    {
        if (!$this->info->hasTable('inventory_stock')) {
            return [];
        }

        $select = $this->sql->select('inventory_stock')
            ->columns(['stock_id', 'name']);

        $lookup = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $stockId = (int)$row['stock_id'];
            $lookup[(string)$stockId] = $stockId;
            $lookup[(string)$row['name']] = $stockId;
        }

        return $lookup;
    }
}
