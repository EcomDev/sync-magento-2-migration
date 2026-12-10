<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\MagentoEavInfo;
use EcomDev\MagentoMigration\ScopeCodeResolver;
use EcomDev\MagentoMigration\Sql\CombinedTableResolver;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use EcomDev\MagentoMigration\Sql\SingleTableResolver;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class ProductCustomOptionImport
{
    public const string OPTION_MAP_TABLE = 'catalog_product_migration_custom_option_map';
    public const string VALUE_MAP_TABLE = 'catalog_product_migration_custom_option_value_map';

    private const array DIRECT_PRICE_TYPES = ['field', 'area', 'file', 'date', 'date_time', 'time'];

    private readonly MigrationMapTable $optionMapTable;
    private readonly MigrationMapTable $valueMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly TableResolverFactory $resolverFactory
    ) {
        $this->optionMapTable = self::createOptionMapTable($info, $sql);
        $this->valueMapTable = self::createValueMapTable($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $sql = new Sql($adapter);
        return new self(MagentoEavInfo::createFromAdapter($adapter), $sql, new TableResolverFactory($sql));
    }

    public static function createOptionMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            info: $info,
            sql: $sql,
            mapTable: self::OPTION_MAP_TABLE,
            entityTable: 'catalog_product_option',
            entityIdColumn: MigrationMapTable::unsignedIntColumn('option_id'),
            keyColumn: 'option_key',
            fallbackPrefix: 'option_',
            uniqueKeyName: 'UNQ_CUSTOM_OPT_MAP_PRODUCT_KEY',
            foreignKeyName: 'FK_CUSTOM_OPT_MAP_OPT_ID',
            parentIdColumn: MigrationMapTable::unsignedIntColumn('product_id')
        );
    }

    public static function createValueMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            info: $info,
            sql: $sql,
            mapTable: self::VALUE_MAP_TABLE,
            entityTable: 'catalog_product_option_type_value',
            entityIdColumn: MigrationMapTable::unsignedIntColumn('option_type_id'),
            keyColumn: 'value_key',
            fallbackPrefix: 'value_',
            uniqueKeyName: 'UNQ_CUSTOM_OPT_VAL_MAP_OPT_KEY',
            foreignKeyName: 'FK_CUSTOM_OPT_VAL_MAP_TYPE_ID',
            parentIdColumn: MigrationMapTable::unsignedIntColumn('option_id')
        );
    }

    public function ensureOptionMapTableExists(): string
    {
        return $this->optionMapTable->ensureExists();
    }

    public function ensureValueMapTableExists(): string
    {
        return $this->valueMapTable->ensureExists();
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importOptions(iterable $rows): void
    {
        $storeMap = $this->info->fetchStoreMap();
        $productResolver = $this->createProductResolver();
        $optionResolver = $this->createOptionResolver($productResolver, allowAllocate: true);

        $optionInsert = InsertOnDuplicate::create(
            'catalog_product_option',
            [
                'option_id',
                'product_id',
                'type',
                'is_require',
                'sku',
                'max_characters',
                'file_extension',
                'image_size_x',
                'image_size_y',
                'sort_order',
            ]
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate([
                'type',
                'is_require',
                'sku',
                'max_characters',
                'file_extension',
                'image_size_x',
                'image_size_y',
                'sort_order',
            ]);

        $fallbackOptionInsert = InsertOnDuplicate::create(
            'catalog_product_option',
            [
                'option_id',
                'product_id',
                'type',
                'is_require',
                'sku',
                'max_characters',
                'file_extension',
                'image_size_x',
                'image_size_y',
                'sort_order',
            ]
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['option_id']);

        $mapInsert = InsertOnDuplicate::create(
            self::OPTION_MAP_TABLE,
            ['option_id', 'product_id', 'option_key']
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['option_id']);

        $titleInsert = InsertOnDuplicate::create(
            'catalog_product_option_title',
            ['option_id', 'store_id', 'title']
        )
            ->withResolver($optionResolver)
            ->onDuplicate(['title']);

        $fallbackTitleInsert = InsertOnDuplicate::create(
            'catalog_product_option_title',
            ['option_id', 'store_id', 'title']
        )
            ->withResolver($optionResolver)
            ->onDuplicate(['store_id']);

        $priceInsert = InsertOnDuplicate::create(
            'catalog_product_option_price',
            ['option_id', 'store_id', 'price', 'price_type']
        )
            ->withResolver($optionResolver)
            ->onDuplicate(['price', 'price_type']);

        $fallbackPriceInsert = InsertOnDuplicate::create(
            'catalog_product_option_price',
            ['option_id', 'store_id', 'price', 'price_type']
        )
            ->withResolver($optionResolver)
            ->onDuplicate(['store_id']);

        $hasOptionsInsert = InsertOnDuplicate::create(
            'catalog_product_entity',
            ['entity_id', 'sku', 'has_options']
        )
            ->withResolver($productResolver)
            ->onDuplicate(['has_options']);

        $requiredOptionsInsert = InsertOnDuplicate::create(
            'catalog_product_entity',
            ['entity_id', 'sku', 'has_options', 'required_options']
        )
            ->withResolver($productResolver)
            ->onDuplicate(['has_options', 'required_options']);

        foreach ($rows as $row) {
            $sku = (string)($row['sku'] ?? '');
            $optionKey = (string)($row['option_key'] ?? '');
            if ($sku === '' || $optionKey === '') {
                continue;
            }

            $storeId = ScopeCodeResolver::resolveStoreId((string)($row['store'] ?? ''), $storeMap);
            if ($storeId === null) {
                continue;
            }

            $this->optionMapTable->ensureExists();

            $optionId = $optionResolver->unresolved([$optionKey, $sku]);
            $productId = $productResolver->unresolved($sku);
            $meta = $this->extractOptionMeta($row);
            $title = (string)($row['title'] ?? '');

            $optionRow = [
                $optionId,
                $productId,
                $meta['type'],
                $meta['is_require'],
                $meta['sku_suffix'],
                $meta['max_characters'],
                $meta['file_extension'],
                $meta['image_size_x'],
                $meta['image_size_y'],
                $meta['sort_order'],
            ];

            if ($storeId === 0) {
                $optionInsert = $optionInsert
                    ->withRow(...$optionRow)
                    ->flushIfLimitReached($this->sql);
            } else {
                $fallbackOptionInsert = $fallbackOptionInsert
                    ->withRow(...$optionRow)
                    ->flushIfLimitReached($this->sql);
            }

            $mapInsert = $mapInsert
                ->withRow($optionId, $productId, $optionKey)
                ->flushIfLimitReached($this->sql);

            $titleInsert = $titleInsert
                ->withRow($optionId, $storeId, $title)
                ->flushIfLimitReached($this->sql);

            if ($storeId !== 0) {
                $fallbackTitleInsert = $fallbackTitleInsert
                    ->withRow($optionId, 0, $title !== '' ? $title : $optionKey)
                    ->flushIfLimitReached($this->sql);
            }

            if (in_array($meta['type'], self::DIRECT_PRICE_TYPES, true)) {
                $priceEntry = $this->extractPriceEntry($row);
                if ($priceEntry !== null) {
                    $priceInsert = $priceInsert
                        ->withRow($optionId, $storeId, $priceEntry['price'], $priceEntry['price_type'])
                        ->flushIfLimitReached($this->sql);
                }

                if ($storeId !== 0 || $priceEntry === null) {
                    $fallbackPriceInsert = $fallbackPriceInsert
                        ->withRow($optionId, 0, 0.0, 'fixed')
                        ->flushIfLimitReached($this->sql);
                }
            }

            if ($meta['is_require'] === 1) {
                $requiredOptionsInsert = $requiredOptionsInsert
                    ->withRow($productId, $sku, 1, 1)
                    ->flushIfLimitReached($this->sql);
            } else {
                $hasOptionsInsert = $hasOptionsInsert
                    ->withRow($productId, $sku, 1)
                    ->flushIfLimitReached($this->sql);
            }
        }

        $optionInsert->executeIfNotEmpty($this->sql);
        $fallbackOptionInsert->executeIfNotEmpty($this->sql);
        $mapInsert->executeIfNotEmpty($this->sql);
        $titleInsert->executeIfNotEmpty($this->sql);
        $fallbackTitleInsert->executeIfNotEmpty($this->sql);
        $priceInsert->executeIfNotEmpty($this->sql);
        $fallbackPriceInsert->executeIfNotEmpty($this->sql);
        $hasOptionsInsert->executeIfNotEmpty($this->sql);
        $requiredOptionsInsert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importOptionValues(iterable $rows): void
    {
        $storeMap = $this->info->fetchStoreMap();
        $productResolver = $this->createProductResolver();
        $optionResolver = $this->createOptionResolver($productResolver, allowAllocate: false);
        $valueResolver = $this->createValueResolver($optionResolver);

        $valueInsert = InsertOnDuplicate::create(
            'catalog_product_option_type_value',
            ['option_type_id', 'option_id', 'sku', 'sort_order']
        )
            ->withResolver($valueResolver)
            ->withResolver($optionResolver)
            ->onDuplicate(['sku', 'sort_order']);

        $fallbackValueInsert = InsertOnDuplicate::create(
            'catalog_product_option_type_value',
            ['option_type_id', 'option_id', 'sku', 'sort_order']
        )
            ->withResolver($valueResolver)
            ->withResolver($optionResolver)
            ->onDuplicate(['option_type_id']);

        $mapInsert = InsertOnDuplicate::create(
            self::VALUE_MAP_TABLE,
            ['option_type_id', 'option_id', 'value_key']
        )
            ->withResolver($valueResolver)
            ->withResolver($optionResolver)
            ->onDuplicate(['option_type_id']);

        $titleInsert = InsertOnDuplicate::create(
            'catalog_product_option_type_title',
            ['option_type_id', 'store_id', 'title']
        )
            ->withResolver($valueResolver)
            ->onDuplicate(['title']);

        $fallbackTitleInsert = InsertOnDuplicate::create(
            'catalog_product_option_type_title',
            ['option_type_id', 'store_id', 'title']
        )
            ->withResolver($valueResolver)
            ->onDuplicate(['store_id']);

        $priceInsert = InsertOnDuplicate::create(
            'catalog_product_option_type_price',
            ['option_type_id', 'store_id', 'price', 'price_type']
        )
            ->withResolver($valueResolver)
            ->onDuplicate(['price', 'price_type']);

        $fallbackPriceInsert = InsertOnDuplicate::create(
            'catalog_product_option_type_price',
            ['option_type_id', 'store_id', 'price', 'price_type']
        )
            ->withResolver($valueResolver)
            ->onDuplicate(['store_id']);

        foreach ($rows as $row) {
            $sku = (string)($row['sku'] ?? '');
            $optionKey = (string)($row['option_key'] ?? '');
            $valueKey = (string)($row['value_key'] ?? '');
            if ($sku === '' || $optionKey === '' || $valueKey === '') {
                continue;
            }

            $storeId = ScopeCodeResolver::resolveStoreId((string)($row['store'] ?? ''), $storeMap);
            if ($storeId === null) {
                continue;
            }

            $this->optionMapTable->ensureExists();
            $this->valueMapTable->ensureExists();

            $optionId = $optionResolver->unresolved([$optionKey, $sku]);
            $optionTypeId = $valueResolver->unresolved([$valueKey, [$optionKey, $sku]]);
            $skuSuffix = isset($row['sku_suffix']) && $row['sku_suffix'] !== '' ? (string)$row['sku_suffix'] : null;
            $sortOrder = (int)($row['sort_order'] ?? 0);
            $title = (string)($row['title'] ?? '');

            if ($storeId === 0) {
                $valueInsert = $valueInsert
                    ->withRow($optionTypeId, $optionId, $skuSuffix, $sortOrder)
                    ->flushIfLimitReached($this->sql);
            } else {
                $fallbackValueInsert = $fallbackValueInsert
                    ->withRow($optionTypeId, $optionId, $skuSuffix, $sortOrder)
                    ->flushIfLimitReached($this->sql);
            }

            $mapInsert = $mapInsert
                ->withRow($optionTypeId, $optionId, $valueKey)
                ->flushIfLimitReached($this->sql);

            $titleInsert = $titleInsert
                ->withRow($optionTypeId, $storeId, $title)
                ->flushIfLimitReached($this->sql);

            if ($storeId !== 0) {
                $fallbackTitleInsert = $fallbackTitleInsert
                    ->withRow($optionTypeId, 0, $title !== '' ? $title : $valueKey)
                    ->flushIfLimitReached($this->sql);
            }

            $priceEntry = $this->extractPriceEntry($row);
            if ($priceEntry !== null) {
                $priceInsert = $priceInsert
                    ->withRow($optionTypeId, $storeId, $priceEntry['price'], $priceEntry['price_type'])
                    ->flushIfLimitReached($this->sql);
            }

            if ($storeId !== 0 || $priceEntry === null) {
                $fallbackPriceInsert = $fallbackPriceInsert
                    ->withRow($optionTypeId, 0, 0.0, 'fixed')
                    ->flushIfLimitReached($this->sql);
            }
        }

        $valueInsert->executeIfNotEmpty($this->sql);
        $fallbackValueInsert->executeIfNotEmpty($this->sql);
        $mapInsert->executeIfNotEmpty($this->sql);
        $titleInsert->executeIfNotEmpty($this->sql);
        $fallbackTitleInsert->executeIfNotEmpty($this->sql);
        $priceInsert->executeIfNotEmpty($this->sql);
        $fallbackPriceInsert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function extractOptionMeta(array $row): array
    {
        return [
            'type' => (string)($row['type'] ?? 'field'),
            'is_require' => isset($row['is_require']) && $row['is_require'] !== '' ? (int)$row['is_require'] : 0,
            'sort_order' => (int)($row['sort_order'] ?? 0),
            'sku_suffix' => isset($row['sku_suffix']) && $row['sku_suffix'] !== '' ? (string)$row['sku_suffix'] : null,
            'max_characters' => isset($row['max_characters']) && $row['max_characters'] !== '' ? (int)$row['max_characters'] : null,
            'file_extension' => isset($row['file_extension']) && $row['file_extension'] !== '' ? (string)$row['file_extension'] : null,
            'image_size_x' => isset($row['image_size_x']) && $row['image_size_x'] !== '' ? (int)$row['image_size_x'] : null,
            'image_size_y' => isset($row['image_size_y']) && $row['image_size_y'] !== '' ? (int)$row['image_size_y'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return null|array{price: float, price_type: string}
     */
    private function extractPriceEntry(array $row): ?array
    {
        if (!isset($row['price']) || $row['price'] === '') {
            return null;
        }

        $priceType = isset($row['price_type']) && $row['price_type'] !== ''
            ? (string)$row['price_type']
            : 'fixed';

        return [
            'price' => (float)$row['price'],
            'price_type' => $priceType,
        ];
    }

    private function createProductResolver(): SingleTableResolver
    {
        return $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity',
            'sku',
            'entity_id'
        );
    }

    private function createOptionResolver(
        SingleTableResolver $productResolver,
        bool $allowAllocate
    ): CombinedTableResolver {
        $resolver = $this->resolverFactory
            ->createCombinedValueResolver(
                self::OPTION_MAP_TABLE,
                'option_id',
                'option_key',
                'product_id',
                $productResolver
            )
            ->withCaseInsensitiveKeys()
            ->withNativeFallback($this->optionMapTable->createScopedNativeFallback());

        if (!$allowAllocate) {
            return $resolver->withoutAutoIncrement();
        }

        return $resolver->withAutoIncrementTable('catalog_product_option', [
            'type' => 'field',
            'is_require' => 0,
            'sort_order' => 0,
        ]);
    }

    private function createValueResolver(CombinedTableResolver $optionResolver): CombinedTableResolver
    {
        return $this->resolverFactory
            ->createCombinedValueResolver(
                self::VALUE_MAP_TABLE,
                'option_type_id',
                'value_key',
                'option_id',
                $optionResolver
            )
            ->withCaseInsensitiveKeys()
            ->withNativeFallback($this->valueMapTable->createScopedNativeFallback())
            ->withAutoIncrementTable('catalog_product_option_type_value', ['sort_order' => 0]);
    }
}
