<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\CatalogLookup;
use EcomDev\MagentoMigration\MagentoEavInfo;
use EcomDev\MagentoMigration\ScopeCodeResolver;
use EcomDev\MagentoMigration\Sql\CombinedTableResolver;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use EcomDev\MagentoMigration\Sql\MultiSourceResolver;
use EcomDev\MagentoMigration\Sql\SingleTableResolver;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class ProductBundleImport
{
    public const string OPTION_MAP_TABLE = 'catalog_product_migration_bundle_option_map';

    private readonly CatalogLookup $lookup;
    private readonly MigrationMapTable $optionMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly TableResolverFactory $resolverFactory,
        ?CatalogLookup $lookup = null
    ) {
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
        $this->optionMapTable = self::createOptionMapTable($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $info = MagentoEavInfo::createFromAdapter($adapter);
        $sql = new Sql($adapter);
        return new self($info, $sql, new TableResolverFactory($sql), new CatalogLookup($info, $sql));
    }

    public static function createOptionMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            info: $info,
            sql: $sql,
            mapTable: self::OPTION_MAP_TABLE,
            entityTable: 'catalog_product_bundle_option',
            entityIdColumn: MigrationMapTable::unsignedIntColumn('option_id'),
            keyColumn: 'option_key',
            fallbackPrefix: 'option_',
            uniqueKeyName: 'UNQ_BUNDLE_OPT_MAP_PARENT_KEY',
            foreignKeyName: 'FK_BUNDLE_OPT_MAP_OPT_ID',
            parentIdColumn: MigrationMapTable::unsignedIntColumn('parent_id')
        );
    }

    public function ensureOptionMapTableExists(): string
    {
        return $this->optionMapTable->ensureExists();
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
            'catalog_product_bundle_option',
            ['option_id', 'parent_id', 'required', 'position', 'type']
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['required', 'position', 'type']);

        $mapInsert = InsertOnDuplicate::create(
            self::OPTION_MAP_TABLE,
            ['option_id', 'parent_id', 'option_key']
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['option_id']);

        $titleInsert = InsertOnDuplicate::create(
            'catalog_product_bundle_option_value',
            ['option_id', 'parent_product_id', 'store_id', 'title']
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['title']);

        $fallbackTitleInsert = InsertOnDuplicate::create(
            'catalog_product_bundle_option_value',
            ['option_id', 'parent_product_id', 'store_id', 'title']
        )
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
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
            $parentId = $productResolver->unresolved($sku);
            $required = isset($row['required']) && $row['required'] !== '' ? (int)$row['required'] : 1;
            $position = (int)($row['position'] ?? 0);
            $type = (string)($row['type'] ?? 'select');
            $title = (string)($row['title'] ?? '');

            $optionInsert = $optionInsert
                ->withRow($optionId, $parentId, $required, $position, $type)
                ->flushIfLimitReached($this->sql);

            $mapInsert = $mapInsert
                ->withRow($optionId, $parentId, $optionKey)
                ->flushIfLimitReached($this->sql);

            $titleInsert = $titleInsert
                ->withRow($optionId, $parentId, $storeId, $title)
                ->flushIfLimitReached($this->sql);

            if ($storeId !== 0) {
                $fallbackTitleInsert = $fallbackTitleInsert
                    ->withRow($optionId, $parentId, 0, $title !== '' ? $title : $optionKey)
                    ->flushIfLimitReached($this->sql);
            }

            if ($required === 1) {
                $requiredOptionsInsert = $requiredOptionsInsert
                    ->withRow($parentId, $sku, 1, 1)
                    ->flushIfLimitReached($this->sql);
            } else {
                $hasOptionsInsert = $hasOptionsInsert
                    ->withRow($parentId, $sku, 1)
                    ->flushIfLimitReached($this->sql);
            }
        }

        $optionInsert->executeIfNotEmpty($this->sql);
        $mapInsert->executeIfNotEmpty($this->sql);
        $titleInsert->executeIfNotEmpty($this->sql);
        $fallbackTitleInsert->executeIfNotEmpty($this->sql);
        $hasOptionsInsert->executeIfNotEmpty($this->sql);
        $requiredOptionsInsert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importSelections(iterable $rows): void
    {
        $productResolver = $this->createProductResolver();
        $optionResolver = $this->createOptionResolver($productResolver, allowAllocate: false);
        $selectionResolver = $this->createSelectionResolver($productResolver, $optionResolver, allowAllocate: true);

        $selectionInsert = InsertOnDuplicate::create(
            'catalog_product_bundle_selection',
            [
                'selection_id',
                'option_id',
                'parent_product_id',
                'product_id',
                'position',
                'is_default',
                'selection_price_type',
                'selection_price_value',
                'selection_qty',
                'selection_can_change_qty',
            ]
        )
            ->withResolver($selectionResolver)
            ->withResolver($optionResolver)
            ->withResolver($productResolver)
            ->onDuplicate([
                'position',
                'is_default',
                'selection_price_type',
                'selection_price_value',
                'selection_qty',
                'selection_can_change_qty',
            ]);

        $relationInsert = InsertOnDuplicate::create(
            'catalog_product_relation',
            ['parent_id', 'child_id']
        )
            ->withResolver($productResolver)
            ->onDuplicate(['child_id']);

        foreach ($rows as $row) {
            $parentSku = (string)($row['sku'] ?? '');
            $optionKey = (string)($row['option_key'] ?? '');
            $childSku = (string)($row['child_sku'] ?? '');
            if ($parentSku === '' || $optionKey === '' || $childSku === '') {
                continue;
            }

            $this->optionMapTable->ensureExists();

            $selectionInsert = $selectionInsert
                ->withRow(
                    $selectionResolver->unresolved([
                        'product_id' => $childSku,
                        'option_id' => [$optionKey, $parentSku],
                    ]),
                    $optionResolver->unresolved([$optionKey, $parentSku]),
                    $productResolver->unresolved($parentSku),
                    $productResolver->unresolved($childSku),
                    (int)($row['position'] ?? 0),
                    (int)($row['is_default'] ?? 0),
                    (int)($row['selection_price_type'] ?? 0),
                    (float)($row['selection_price_value'] ?? 0),
                    isset($row['selection_qty']) && $row['selection_qty'] !== ''
                        ? (float)$row['selection_qty']
                        : 1.0,
                    isset($row['selection_can_change_qty']) && $row['selection_can_change_qty'] !== ''
                        ? (int)$row['selection_can_change_qty']
                        : 0
                )
                ->flushIfLimitReached($this->sql);

            $relationInsert = $relationInsert
                ->withRow(
                    $productResolver->unresolved($parentSku),
                    $productResolver->unresolved($childSku)
                )
                ->flushIfLimitReached($this->sql);
        }

        $selectionInsert->executeIfNotEmpty($this->sql);
        $relationInsert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importSelectionPrices(iterable $rows): void
    {
        $websiteMap = $this->lookup->fetchCombinedWebsiteMap();
        $productResolver = $this->createProductResolver();
        $optionResolver = $this->createOptionResolver($productResolver, allowAllocate: false);
        $selectionResolver = $this->createSelectionResolver($productResolver, $optionResolver, allowAllocate: false);

        $priceInsert = InsertOnDuplicate::create(
            'catalog_product_bundle_selection_price',
            [
                'selection_id',
                'parent_product_id',
                'website_id',
                'selection_price_type',
                'selection_price_value',
            ]
        )
            ->withResolver($selectionResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['selection_price_type', 'selection_price_value']);

        foreach ($rows as $row) {
            $parentSku = (string)($row['sku'] ?? '');
            $optionKey = (string)($row['option_key'] ?? '');
            $childSku = (string)($row['child_sku'] ?? '');
            $websiteCode = (string)($row['website'] ?? '');
            if ($parentSku === '' || $optionKey === '' || $childSku === '' || $websiteCode === '') {
                continue;
            }

            $websiteId = ScopeCodeResolver::resolveWebsiteId($websiteCode, $websiteMap);
            if ($websiteId === null || $websiteId <= 0) {
                continue;
            }

            $this->optionMapTable->ensureExists();

            $priceInsert = $priceInsert
                ->withRow(
                    $selectionResolver->unresolved([
                        'product_id' => $childSku,
                        'option_id' => [$optionKey, $parentSku],
                    ]),
                    $productResolver->unresolved($parentSku),
                    $websiteId,
                    (int)($row['selection_price_type'] ?? 0),
                    (float)($row['selection_price_value'] ?? 0)
                )
                ->flushIfLimitReached($this->sql);
        }

        $priceInsert->executeIfNotEmpty($this->sql);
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
                'parent_id',
                $productResolver
            )
            ->withCaseInsensitiveKeys()
            ->withNativeFallback($this->optionMapTable->createScopedNativeFallback());

        if (!$allowAllocate) {
            return $resolver->withoutAutoIncrement();
        }

        return $resolver->withAutoIncrementTable('catalog_product_bundle_option', [
            'required' => 1,
            'position' => 0,
            'type' => 'select',
        ]);
    }

    private function createSelectionResolver(
        SingleTableResolver $productResolver,
        CombinedTableResolver $optionResolver,
        bool $allowAllocate
    ): MultiSourceResolver {
        $resolver = $this->resolverFactory->createMultiSourceResolver(
            'catalog_product_bundle_selection',
            'selection_id',
            [
                'product_id' => $productResolver,
                'option_id' => $optionResolver,
            ]
        );

        if (!$allowAllocate) {
            return $resolver->withoutAutoIncrement();
        }

        return $resolver->withDefaultValues([
            'parent_product_id' => 0,
            'position' => 0,
            'is_default' => 0,
            'selection_price_type' => 0,
            'selection_price_value' => 0,
            'selection_qty' => 1,
            'selection_can_change_qty' => 0,
        ]);
    }
}
