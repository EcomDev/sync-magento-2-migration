<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Product\ProductBundleImport;
use EcomDev\MagentoMigration\Product\ProductCustomOptionImport;
use EcomDev\MagentoMigration\Product\ProductDownloadableImport;
use EcomDev\MagentoMigration\Product\ProductLinkImport;
use EcomDev\MagentoMigration\Sql\DropTemporaryTableIfExists;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Constraint\PrimaryKey;
use Laminas\Db\Sql\Ddl\CreateTable;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ProductImport
{
    private const int BATCH_SIZE = 2000;
    private const int DEFAULT_STOCK_ID = 1;
    private const string DEFAULT_MSI_SOURCE_CODE = 'default';
    private const array COMPOSITE_PRODUCT_TYPES = ['configurable', 'bundle', 'grouped'];

    private readonly CatalogLookup $lookup;
    private readonly ProductLinkImport $linkImport;
    private readonly ProductBundleImport $bundleImport;
    private readonly ProductCustomOptionImport $customOptionImport;
    private readonly ProductDownloadableImport $downloadableImport;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly TableResolverFactory $resolverFactory,
        ?CatalogLookup $lookup = null,
        ?ProductLinkImport $linkImport = null,
        ?ProductBundleImport $bundleImport = null,
        ?ProductCustomOptionImport $customOptionImport = null,
        ?ProductDownloadableImport $downloadableImport = null
    ) {
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
        $this->linkImport = $linkImport ?? new ProductLinkImport($sql, $resolverFactory);
        $this->bundleImport = $bundleImport ?? new ProductBundleImport($info, $sql, $resolverFactory, $this->lookup);
        $this->customOptionImport = $customOptionImport ?? new ProductCustomOptionImport($info, $sql, $resolverFactory);
        $this->downloadableImport = $downloadableImport ?? new ProductDownloadableImport($info, $sql, $resolverFactory, $this->lookup);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $info = MagentoEavInfo::createFromAdapter($adapter);
        $sql = new Sql($adapter);
        $resolverFactory = new TableResolverFactory($sql);
        $lookup = new CatalogLookup($info, $sql);

        return new self(
            $info,
            $sql,
            $resolverFactory,
            $lookup
        );
    }

    public function importProducts(iterable $products): void
    {
        $attributeSetIds = array_flip($this->info->fetchAttributeSetMap('catalog_product'));

        $productResolver = $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity',
            'sku',
            'entity_id'
        );

        $insert = InsertOnDuplicate::create(
            'catalog_product_entity',
            ['entity_id', 'sku', 'type_id', 'attribute_set_id', 'has_options', 'required_options']
        )
            ->withResolver($productResolver)
            ->withNullOnUnresolved();

        $insert->onDuplicate(['type_id', 'attribute_set_id', 'has_options', 'required_options']);

        foreach ($products as $row) {
            if (!isset($attributeSetIds[$row['set']])) {
                continue;
            }

            $type = (string)$row['type'];
            $hasOptions = in_array($type, ['configurable', 'bundle'], true) ? 1 : 0;
            $requiredOptions = $type === 'configurable' ? 1 : 0;

            $insert = $insert->withRow(
                $productResolver->unresolved($row['sku']),
                $row['sku'],
                $type,
                (int)$attributeSetIds[$row['set']],
                $hasOptions,
                $requiredOptions
            )->flushIfLimitReached($this->sql);
        }

        $insert->executeIfNotEmpty($this->sql);
    }

    public function importProductData(iterable $productData): void
    {
        Transaction::run($this->sql, function () use ($productData): void {
            $varcharType = ['type' => 'varchar'];
            $intType = ['type' => 'int'];
            $attributes = [
                'links_purchased_separately' => $intType,
                'links_title' => $varcharType,
                'samples_title' => $varcharType,
            ];
            foreach (['image', 'small_image', 'thumbnail'] as $attribute) {
                $attributes[$attribute] = $varcharType;
                $attributes[$attribute . '_label'] = $varcharType;
            }

            $attributes += $this->info->fetchProductAttributes();
            $attributeIds = $this->info->fetchAttributeIds('catalog_product', array_keys($attributes));

            $types = ['varchar', 'int', 'decimal', 'text', 'datetime'];

            $options = $this->info->fetchAttributeOptions('catalog_product', array_keys($attributes));
            $storeMap = $this->info->fetchStoreMap();
            $productTaxClassMap = $this->lookup->fetchTaxClassMap('PRODUCT');

            foreach ($options as $attribute => $attributeOptions) {
                $options[$attribute] = array_flip($attributeOptions);
            }

            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            /** @var InsertOnDuplicate[] $typeInserts */
            $typeInserts = [];
            foreach ($types as $type) {
                $typeInserts[$type] = InsertOnDuplicate::create(
                    'catalog_product_entity_' . $type,
                    ['entity_id', 'attribute_id', 'store_id', 'value']
                )->withResolver($productResolver)->onDuplicate(['value']);
            }

            foreach ($productData as $row) {
                $type = $attributes[$row['attribute']]['type'] ?? '';

                if (!isset($typeInserts[$type], $attributeIds[$row['attribute']])) {
                    continue;
                }

                $storeId = ScopeCodeResolver::resolveStoreId((string)($row['store'] ?? ''), $storeMap);
                if ($storeId === null) {
                    continue;
                }

                $attributeOptions = $options[$row['attribute']] ?? [];
                $value = $attributeOptions ? $this->resolveOption($row['value'], $attributeOptions) : $row['value'];
                if ($row['attribute'] === 'tax_class_id' && $value !== '' && !is_numeric((string)$value)) {
                    $resolvedTaxClassId = $productTaxClassMap[strtolower((string)$value)] ?? null;
                    if ($resolvedTaxClassId === null) {
                        continue;
                    }
                    $value = (string)$resolvedTaxClassId;
                }
                $typeInserts[$type] = $typeInserts[$type]
                    ->withRow(
                        $productResolver->unresolved($row['sku']),
                        $attributeIds[$row['attribute']],
                        $storeId,
                        $this->resolveEmptyValue($value, $type)
                    )
                    ->flushIfLimitReached($this->sql);
            }

            foreach ($typeInserts as $insert) {
                $insert->executeIfNotEmpty($this->sql);
            }

            $priceAttributeIds = array_values(array_filter([
                $attributeIds['price'] ?? null,
                $attributeIds['special_price'] ?? null,
            ]));

            if (!$priceAttributeIds) {
                return;
            }

            $cleanupSelect = $this->sql->select(['price' => 'catalog_product_entity_decimal'])
                ->join(['product' => 'catalog_product_entity'], 'product.entity_id = price.entity_id', [])
                ->columns(['value_id']);

            if (isset($attributeIds['price_type'])) {
                $priceTypeAttributeId = $attributeIds['price_type'];
                $cleanupSelect
                    ->join(
                        ['price_type' => 'catalog_product_entity_int'],
                        (new Predicate())
                            ->literal('price_type.entity_id = product.entity_id')
                            ->equalTo('price_type.attribute_id', $priceTypeAttributeId)
                            ->equalTo('price_type.store_id', 0),
                        [],
                        Select::JOIN_LEFT
                    )
                    ->where(static function (Where $where) use ($priceAttributeIds): void {
                        $where->in('price.attribute_id', $priceAttributeIds);
                        $typeCondition = $where->nest();
                        $typeCondition->equalTo('product.type_id', 'configurable');
                        $typeCondition->or;
                        $bundleCondition = $typeCondition->nest();
                        $bundleCondition->equalTo('product.type_id', 'bundle');
                        $priceTypeCondition = $bundleCondition->nest();
                        $priceTypeCondition->equalTo('price_type.value', 0)
                            ->or
                            ->isNull('price_type.value');
                    });
            } else {
                $cleanupSelect->where([
                    'product.type_id' => 'configurable',
                    'price.attribute_id' => $priceAttributeIds,
                ]);
            }

            $table = new CreateTable('product_price_in_configurable', true);
            $table->addColumn(new Integer('value_id'))
                ->addConstraint(new PrimaryKey('value_id'));

            try {
                $this->sql->getAdapter()->getDriver()->createStatement(
                    $this->sql->buildSqlString($table)
                )->execute();

                $this->sql->prepareStatementForSqlObject(
                    $this->sql->insert('product_price_in_configurable')->values($cleanupSelect)
                )->execute();

                $this->sql->prepareStatementForSqlObject(
                    $this->sql->delete('catalog_product_entity_decimal')
                        ->where(function (Where $where): void {
                            $where->in(
                                'value_id',
                                $this->sql->select('product_price_in_configurable')->columns(['value_id'])
                            );
                        })
                )->execute();
            } finally {
                $this->sql->getAdapter()->getDriver()->createStatement(
                    $this->sql->buildSqlString(new DropTemporaryTableIfExists('product_price_in_configurable'))
                )->execute();
            }
        });
    }

    private function resolveOption(mixed $value, array $attributeOptions): mixed
    {
        if (!isset($attributeOptions[$value]) && str_contains((string)$value, ',')) {
            return implode(',', array_filter(array_map(function ($part) use ($attributeOptions) {
                return $this->resolveOption($part, $attributeOptions);
            }, explode(',', (string)$value))));
        }

        return $attributeOptions[$value] ?? '';
    }

    public function importProductWebsite(iterable $productWebsite): void
    {
        Transaction::run($this->sql, function () use ($productWebsite): void {
            $websiteMap = $this->lookup->fetchCombinedWebsiteMap();

            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            $insert = InsertOnDuplicate::create('catalog_product_website', ['product_id', 'website_id'])
                ->withResolver($productResolver)
                ->onDuplicate(['website_id']);

            foreach ($productWebsite as $row) {
                $code = (string)($row['store'] ?? $row['website'] ?? '');
                if (!isset($websiteMap[$code])) {
                    continue;
                }

                $insert = $insert->withRow($productResolver->unresolved($row['sku']), $websiteMap[$code])
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    public function importProductCategory(iterable $productCategory): void
    {
        Transaction::run($this->sql, function () use ($productCategory): void {
            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            $categoryResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_category_migration_m1_category_map',
                'foreign_id',
                'entity_id'
            );

            $insert = InsertOnDuplicate::create(
                'catalog_category_product',
                ['product_id', 'category_id', 'position']
            )
                ->withResolver($productResolver)
                ->withResolver($categoryResolver)
                ->onDuplicate(['position']);

            foreach ($productCategory as $row) {
                $insert = $insert
                    ->withRow(
                        $productResolver->unresolved($row['sku']),
                        $categoryResolver->unresolved($row['category']),
                        $row['position']
                    )
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    public function importStock(iterable $productStock, bool $syncMsiDefaultSource = true): void
    {
        $syncMsi = $syncMsiDefaultSource
            && $this->info->hasTable('inventory_source_item')
            && $this->hasDefaultMsiSource();

        $batch = [];
        foreach ($productStock as $row) {
            $sku = (string)($row['sku'] ?? '');
            if ($sku === '') {
                continue;
            }

            $batch[] = [
                'sku' => $sku,
                'stock' => (int)$row['stock'],
                'qty' => (float)$row['qty'],
                'in_stock' => (int)$row['in_stock'],
            ];

            if (count($batch) >= self::BATCH_SIZE) {
                $this->flushStockBatch($batch, $syncMsi);
                $batch = [];
            }
        }

        if ($batch) {
            $this->flushStockBatch($batch, $syncMsi);
        }
    }

    /**
     * @param array<int, array{sku: string, stock: int, qty: float, in_stock: int}> $batch
     */
    private function flushStockBatch(array $batch, bool $syncMsi): void
    {
        $skus = [];
        foreach ($batch as $row) {
            $skus[$row['sku']] = true;
        }

        $productsBySku = $this->fetchProductsBySkus(array_keys($skus));
        if (!$productsBySku) {
            return;
        }

        Transaction::run($this->sql, function () use ($batch, $productsBySku, $syncMsi): void {
            $stockInsert = InsertOnDuplicate::create(
                'cataloginventory_stock_item',
                ['product_id', 'stock_id', 'qty', 'is_in_stock']
            )->onDuplicate(['qty', 'is_in_stock']);

            $msiInsert = $syncMsi
                ? InsertOnDuplicate::create(
                    'inventory_source_item',
                    ['source_code', 'sku', 'quantity', 'status']
                )->onDuplicate(['quantity', 'status'])
                : null;

            foreach ($batch as $row) {
                $product = $productsBySku[$row['sku']] ?? null;
                if ($product === null) {
                    continue;
                }

                $stockInsert = $stockInsert
                    ->withRow(
                        $product['entity_id'],
                        $row['stock'],
                        $row['qty'],
                        $row['in_stock']
                    )
                    ->flushIfLimitReached($this->sql);

                if (
                    $msiInsert !== null
                    && $row['stock'] === self::DEFAULT_STOCK_ID
                    && !in_array($product['type_id'], self::COMPOSITE_PRODUCT_TYPES, true)
                ) {
                    $msiInsert = $msiInsert
                        ->withRow(
                            self::DEFAULT_MSI_SOURCE_CODE,
                            $row['sku'],
                            $row['qty'],
                            $row['in_stock']
                        )
                        ->flushIfLimitReached($this->sql);
                }
            }

            $stockInsert->executeIfNotEmpty($this->sql);
            if ($msiInsert !== null) {
                $msiInsert->executeIfNotEmpty($this->sql);
            }
        });
    }

    /**
     * @param string[] $skus
     * @return array<string, array{entity_id: int, type_id: string}>
     */
    private function fetchProductsBySkus(array $skus): array
    {
        if (!$skus) {
            return [];
        }

        $productsBySku = [];
        foreach (array_chunk($skus, self::BATCH_SIZE) as $skuChunk) {
            $select = $this->sql->select('catalog_product_entity')
                ->columns(['entity_id', 'sku', 'type_id'])
                ->where(['sku' => $skuChunk]);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $productsBySku[(string)$row['sku']] = [
                    'entity_id' => (int)$row['entity_id'],
                    'type_id' => (string)$row['type_id'],
                ];
            }
        }

        return $productsBySku;
    }

    public function importGallery(iterable $productImages): void
    {
        $galleryAttributeId = current(
            $this->info->fetchAttributeIds('catalog_product', ['media_gallery'])
        );

        $productResolver = $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity',
            'sku',
            'entity_id'
        );

        $imageResolver = $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity_media_gallery',
            'value',
            'value_id'
        )->withAutoIncrement(['attribute_id' => $galleryAttributeId, 'media_type' => 'image']);

        $insertGallery = InsertOnDuplicate::create(
            'catalog_product_entity_media_gallery',
            ['value_id', 'attribute_id', 'value']
        )
            ->withResolver($imageResolver)
            ->onDuplicate(['value']);

        $insertGalleryEntity = InsertOnDuplicate::create(
            'catalog_product_entity_media_gallery_value_to_entity',
            ['value_id', 'entity_id']
        )
            ->withResolver($imageResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['entity_id']);

        foreach ($productImages as $row) {
            $insertGallery = $insertGallery
                ->withRow(
                    $imageResolver->unresolved($row['image']),
                    $galleryAttributeId,
                    $row['image']
                );

            $insertGalleryEntity = $insertGalleryEntity
                ->withRow(
                    $imageResolver->unresolved($row['image']),
                    $productResolver->unresolved($row['sku'])
                );

            $insertGallery = $insertGallery->flushIfLimitReached($this->sql);
            $insertGalleryEntity = $insertGalleryEntity->flushIfLimitReached($this->sql);
        }

        $insertGallery->executeIfNotEmpty($this->sql);
        $insertGalleryEntity->executeIfNotEmpty($this->sql);
    }

    public function importGalleryValues(iterable $images): void
    {
        Transaction::run($this->sql, function () use ($images): void {
            $imageResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity_media_gallery',
                'value',
                'value_id'
            );

            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            $insertGalleryValue = InsertOnDuplicate::create(
                'catalog_product_entity_media_gallery_value',
                ['value_id', 'entity_id', 'store_id', 'label', 'position']
            )
                ->withResolver($imageResolver)
                ->withResolver($productResolver)
                ->onDuplicate(['entity_id', 'label', 'position']);

            $storeMap = $this->info->fetchStoreMap();

            foreach ($images as $row) {
                $storeId = ScopeCodeResolver::resolveStoreId((string)($row['store'] ?? ''), $storeMap);
                if ($storeId === null) {
                    continue;
                }

                $insertGalleryValue = $insertGalleryValue
                    ->withRow(
                        $imageResolver->unresolved($row['image']),
                        $productResolver->unresolved($row['sku']),
                        $storeId,
                        $row['label'],
                        $row['position']
                    )->flushIfLimitReached($this->sql);
            }

            $insertGalleryValue->executeIfNotEmpty($this->sql);
        });
    }

    public function importProductUrls(iterable $urls): void
    {
        Transaction::run($this->sql, function () use ($urls): void {
            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            $urlKeyAttributeId = current(
                $this->info->fetchAttributeIds('catalog_product', ['url_key'])
            );
            $storeMap = $this->info->fetchStoreMap();
            $defaultStore = key($storeMap);

            $urlInsert = InsertOnDuplicate::create(
                'url_rewrite',
                ['entity_type', 'entity_id', 'request_path', 'target_path', 'store_id', 'is_autogenerated']
            )
                ->withFormatted('target_path', 'catalog/product/view/id/%s')
                ->withResolver($productResolver)
                ->onDuplicate(['target_path', 'entity_type', 'entity_id', 'is_autogenerated']);

            $attributeInsert = InsertOnDuplicate::create(
                'catalog_product_entity_varchar',
                ['entity_id', 'attribute_id', 'store_id', 'value']
            )->withResolver($productResolver)->onDuplicate(['value']);

            foreach ($urls as $url) {
                if (!isset($storeMap[$url['store']])) {
                    continue;
                }

                $rawUrl = (string)$url['url'];
                $urlKey = str_ends_with($rawUrl, '.html') ? substr($rawUrl, 0, -5) : $rawUrl;
                $requestPath = $urlKey . '.html';

                $urlInsert = $urlInsert->withRow(
                    'product',
                    $productResolver->unresolved($url['sku']),
                    $requestPath,
                    $productResolver->unresolved($url['sku']),
                    $storeMap[$url['store']],
                    1
                )->flushIfLimitReached($this->sql);

                if ($url['store'] === $defaultStore) {
                    $attributeInsert = $attributeInsert->withRow(
                        $productResolver->unresolved($url['sku']),
                        $urlKeyAttributeId,
                        0,
                        $urlKey
                    )->flushIfLimitReached($this->sql);
                }
            }

            $urlInsert->executeIfNotEmpty($this->sql);
            $attributeInsert->executeIfNotEmpty($this->sql);
        });
    }

    public function importProductConfigurableAttributes(iterable $productAttributes): void
    {
        $optionAttributes = array_filter(
            iterator_to_array($this->info->fetchProductAttributeConfiguration(array_keys($this->info->fetchProductAttributes()))),
            static fn (array $attribute): bool => (bool)$attribute['option']
        );

        $optionAttributes = $this->info->fetchAttributeIds('catalog_product', array_keys($optionAttributes));

        $productResolver = $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity',
            'sku',
            'entity_id'
        );

        $attributeResolver = $this->resolverFactory
            ->createCombinedValueResolver(
                'catalog_product_super_attribute',
                'product_super_attribute_id',
                'attribute_id',
                'product_id',
                $productResolver
            );

        $attributeInsert = InsertOnDuplicate::create(
            'catalog_product_super_attribute',
            ['product_super_attribute_id', 'product_id', 'attribute_id', 'position']
        )
            ->withResolver($productResolver)
            ->withResolver($attributeResolver)
            ->onDuplicate(['position']);

        $attributeValueInsert = InsertOnDuplicate::create(
            'catalog_product_super_attribute_label',
            ['product_super_attribute_id', 'value']
        )
            ->withResolver($attributeResolver)
            ->onDuplicate(['value']);

        foreach ($productAttributes as $row) {
            if (!isset($optionAttributes[$row['attribute']])) {
                continue;
            }

            $attributeInsert = $attributeInsert->withRow(
                $attributeResolver->unresolved(
                    [$optionAttributes[$row['attribute']], $row['sku']]
                ),
                $productResolver->unresolved($row['sku']),
                $optionAttributes[$row['attribute']],
                $row['position']
            )->flushIfLimitReached($this->sql);

            $attributeValueInsert = $attributeValueInsert->withRow(
                $attributeResolver->unresolved(
                    [$optionAttributes[$row['attribute']], $row['sku']]
                ),
                $row['label']
            )->flushIfLimitReached($this->sql);
        }

        $attributeInsert->executeIfNotEmpty($this->sql);
        $attributeValueInsert->executeIfNotEmpty($this->sql);
    }

    public function importProductConfigurableRelation(iterable $configurableRelations): void
    {
        Transaction::run($this->sql, function () use ($configurableRelations): void {
            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            $linkInsert = InsertOnDuplicate::create(
                'catalog_product_super_link',
                ['parent_id', 'product_id']
            )
                ->withResolver($productResolver)
                ->onDuplicate(['product_id']);

            $relationInsert = InsertOnDuplicate::create(
                'catalog_product_relation',
                ['parent_id', 'child_id']
            )
                ->withResolver($productResolver)
                ->onDuplicate(['child_id']);

            foreach ($configurableRelations as $row) {
                $linkInsert = $linkInsert->withRow(
                    $productResolver->unresolved($row['sku']),
                    $productResolver->unresolved($row['child_sku'])
                )->flushIfLimitReached($this->sql);

                $relationInsert = $relationInsert->withRow(
                    $productResolver->unresolved($row['sku']),
                    $productResolver->unresolved($row['child_sku'])
                )->flushIfLimitReached($this->sql);
            }

            $linkInsert->executeIfNotEmpty($this->sql);
            $relationInsert->executeIfNotEmpty($this->sql);
        });
    }

    public function importTierPrices(iterable $prices): void
    {
        $websiteMap = $this->lookup->fetchCombinedWebsiteMap();
        $customerGroupMap = $this->lookup->fetchCustomerGroupMap(includeNotLoggedIn: true);

        Transaction::run($this->sql, function () use ($prices, $websiteMap, $customerGroupMap): void {
            $productResolver = $this->resolverFactory->createSingleValueResolver(
                'catalog_product_entity',
                'sku',
                'entity_id'
            );

            $priceInsert = InsertOnDuplicate::create(
                'catalog_product_entity_tier_price',
                ['entity_id', 'customer_group_id', 'website_id', 'all_groups', 'qty', 'value', 'percentage_value']
            )
                ->withResolver($productResolver)
                ->onDuplicate(['value', 'percentage_value']);

            foreach ($prices as $row) {
                $websiteId = ScopeCodeResolver::resolveWebsiteId((string)($row['website'] ?? ''), $websiteMap);
                if ($websiteId === null) {
                    continue;
                }

                $allGroups = (int)($row['all_groups'] ?? 0);
                $customerGroupId = $this->resolveTierPriceCustomerGroupId($row, $allGroups, $customerGroupMap);
                if ($customerGroupId === null) {
                    continue;
                }

                $percentageValue = isset($row['percentage_value']) && $row['percentage_value'] !== ''
                    ? (float)$row['percentage_value']
                    : null;

                $priceInsert = $priceInsert->withRow(
                    $productResolver->unresolved($row['sku']),
                    $customerGroupId,
                    $websiteId,
                    $allGroups,
                    (float)($row['qty'] ?? 0),
                    (float)($row['value'] ?? 0.0),
                    $percentageValue
                )->flushIfLimitReached($this->sql);
            }

            $priceInsert->executeIfNotEmpty($this->sql);
        });
    }

    public function importGroupedProductRelation(iterable $groupedRelations): void
    {
        $this->linkImport->importGroupedRelations($groupedRelations);
    }

    public function importProductLinks(iterable $links): void
    {
        $this->linkImport->importProductLinks($links);
    }

    public function importBundleOptions(iterable $rows): void
    {
        $this->bundleImport->importOptions($rows);
    }

    public function importBundleSelections(iterable $rows): void
    {
        $this->bundleImport->importSelections($rows);
    }

    public function importBundleSelectionPrices(iterable $rows): void
    {
        $this->bundleImport->importSelectionPrices($rows);
    }

    public function importCustomOptions(iterable $rows): void
    {
        $this->customOptionImport->importOptions($rows);
    }

    public function importCustomOptionValues(iterable $rows): void
    {
        $this->customOptionImport->importOptionValues($rows);
    }

    public function importDownloadableLinks(iterable $rows): void
    {
        $this->downloadableImport->importLinks($rows);
    }

    private function hasDefaultMsiSource(): bool
    {
        if (!$this->info->hasTable('inventory_source')) {
            return false;
        }

        $select = $this->sql->select('inventory_source')
            ->columns(['source_code'])
            ->where(['source_code' => self::DEFAULT_MSI_SOURCE_CODE]);

        $rows = iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute());
        return count($rows) > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int> $customerGroupMap
     */
    private function resolveTierPriceCustomerGroupId(array $row, int $allGroups, array $customerGroupMap): ?int
    {
        $rawCustomerGroup = (string)($row['customer_group_id'] ?? '');
        if ($allGroups === 1 || $rawCustomerGroup === '') {
            return 0;
        }

        if (is_numeric($rawCustomerGroup)) {
            return (int)$rawCustomerGroup;
        }

        return $customerGroupMap[strtolower($rawCustomerGroup)] ?? null;
    }

    private function resolveEmptyValue(mixed $value, string $type): mixed
    {
        return $type !== 'varchar' && $type !== 'text' && $value === '' ? null : $value;
    }
}
