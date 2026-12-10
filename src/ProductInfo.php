<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Product\ProductBundleInfo;
use EcomDev\MagentoMigration\Product\ProductCustomOptionInfo;
use EcomDev\MagentoMigration\Product\ProductDownloadableInfo;
use EcomDev\MagentoMigration\Product\ProductLinkInfo;
use Laminas\Db\Sql\Combine;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Literal;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ProductInfo implements Feed
{
    private readonly CatalogLookup $lookup;
    private readonly ProductLinkInfo $linkInfo;
    private readonly ProductBundleInfo $bundleInfo;
    private readonly ProductCustomOptionInfo $customOptionInfo;
    private readonly ProductDownloadableInfo $downloadableInfo;

    /**
     * @param array<string, string> $storeMap
     * @param list<string> $ignoredAttributes
     * @param array<string, RowMapper> $rowMappers
     */
    public function __construct(
        private readonly MagentoEavInfo $eavInfo,
        private readonly Sql $sql,
        private readonly array $storeMap,
        private readonly array $ignoredAttributes,
        private readonly array $rowMappers,
        ?CatalogLookup $lookup = null,
        ?ProductLinkInfo $linkInfo = null,
        ?ProductBundleInfo $bundleInfo = null,
        ?ProductCustomOptionInfo $customOptionInfo = null,
        ?ProductDownloadableInfo $downloadableInfo = null
    ) {
        $this->lookup = $lookup ?? new CatalogLookup($eavInfo, $sql);
        $this->linkInfo = $linkInfo ?? new ProductLinkInfo($sql);
        $this->bundleInfo = $bundleInfo ?? new ProductBundleInfo($eavInfo, $sql, $storeMap);
        $this->customOptionInfo = $customOptionInfo ?? new ProductCustomOptionInfo($eavInfo, $sql, $storeMap);
        $this->downloadableInfo = $downloadableInfo ?? new ProductDownloadableInfo($eavInfo, $sql, $storeMap);
    }

    public function fetchProducts(SelectConditionGenerator $conditionGenerator): iterable
    {
        $attributeSetNames = $this->eavInfo->fetchAttributeSetMap('catalog_product');

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select()
                ->from(['product' => 'catalog_product_entity'])
                ->columns(['sku', 'type' => 'type_id', 'set' => 'attribute_set_id'])
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('product.entity_id', $where);
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield ['set' => $attributeSetNames[$row['set']]] + $row;
            }
        }
    }

    public function fetchProductAttributes(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->applyMappers(
            'product_attributes',
            $this->generateProductAttributeData($conditionGenerator)
        );
    }

    private function resolveOptionId(array $optionMap, array $row): mixed
    {
        if (!isset($optionMap[$row['attribute_id']])) {
            return $row['value'];
        }

        $resolver = $this->resolveOptionByIdClosure($optionMap[$row['attribute_id']]);

        if (!$row['is_multiple']) {
            return $resolver($row['value']);
        }

        return implode(
            ',',
            array_filter(
                array_map($resolver, explode(',', $row['value'])),
                static fn (mixed $value): bool => $value !== ''
            )
        );
    }

    private function resolveOptionByIdClosure(array $options): \Closure
    {
        return static fn (mixed $optionId): mixed => $options[$optionId] ?? '';
    }

    public function fetchProductWebsite(SelectConditionGenerator $conditionGenerator): iterable
    {
        $websiteMap = array_flip($this->eavInfo->fetchWebsiteMap($this->storeMap));

        if (!$websiteMap) {
            return;
        }

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['website' => 'catalog_product_website'])
                ->columns(['website_id'])
                ->join(['product' => 'catalog_product_entity'], 'product.entity_id = website.product_id', ['sku'])
                ->where(static function (Where $where) use ($condition, $websiteMap): void {
                    $condition->apply('website.product_id', $where);
                    $where->in('website.website_id', array_keys($websiteMap));
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => $row['sku'],
                    'store' => $this->mapStore($websiteMap[$row['website_id']]) ?: $websiteMap[$row['website_id']],
                ];
            }
        }
    }

    public function fetchProductCategories(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['category' => 'catalog_category_product'])
                ->columns(['category_id', 'position'])
                ->join(['product' => 'catalog_product_entity'], 'product.entity_id = category.product_id', ['sku'])
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('category.product_id', $where);
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => $row['sku'],
                    'category' => 'category_' . $row['category_id'],
                    'position' => $row['position'],
                ];
            }
        }
    }

    public function fetchProductStock(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['stock' => 'cataloginventory_stock_item'])
                ->columns(['stock_id', 'qty', 'in_stock' => 'is_in_stock'])
                ->join(['product' => 'catalog_product_entity'], 'product.entity_id = stock.product_id', ['sku'])
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('stock.product_id', $where);
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => $row['sku'],
                    'qty' => (float)$row['qty'],
                    'stock' => $row['stock_id'],
                    'in_stock' => $row['in_stock'],
                ];
            }
        }
    }

    public function fetchProductGallery(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['product' => 'catalog_product_entity'])
                ->columns(['sku']);

            $this->joinGallery($select);

            $select->where(static function (Where $where) use ($condition): void {
                $condition->apply('product.entity_id', $where);
            });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield $row;
            }
        }
    }

    public function fetchProductGalleryValues(SelectConditionGenerator $conditionGenerator): iterable
    {
        $storeMap = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap) + ['' => 0]);

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['product' => 'catalog_product_entity'])
                ->columns(['sku']);

            $this->joinGallery($select);

            $select
                ->join(
                    ['gallery_value' => 'catalog_product_entity_media_gallery_value'],
                    'gallery_value.value_id = gallery.value_id',
                    ['store_id', 'label', 'position']
                )
                ->where(static function (Where $where) use ($condition, $storeMap): void {
                    $condition->apply('product.entity_id', $where);
                    $where->in('store_id', array_keys($storeMap));
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $row['store'] = $this->storeMap[$storeMap[$row['store_id']]] ?? '';
                unset($row['store_id']);
                yield $row;
            }
        }
    }

    public function fetchProductConfigurableAttributes(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['product' => 'catalog_product_entity'])
                ->columns(['sku'])
                ->join(
                    ['configurable_attribute' => 'catalog_product_super_attribute'],
                    'configurable_attribute.product_id = product.entity_id',
                    ['position']
                )
                ->join(
                    ['attribute' => 'eav_attribute'],
                    'attribute.attribute_id = configurable_attribute.attribute_id',
                    ['attribute' => 'attribute_code']
                )
                ->join(
                    ['label' => 'catalog_product_super_attribute_label'],
                    (new Predicate())
                        ->literal('label.product_super_attribute_id = configurable_attribute.product_super_attribute_id')
                        ->equalTo('label.store_id', 0),
                    ['label' => 'value']
                )
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('product.entity_id', $where);
                    $where->equalTo('product.type_id', 'configurable');
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield $row;
            }
        }
    }

    public function fetchProductConfigurableRelations(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['product' => 'catalog_product_entity'])
                ->columns(['sku'])
                ->join(
                    ['link' => 'catalog_product_super_link'],
                    'link.parent_id = product.entity_id',
                    []
                )
                ->join(
                    ['child' => 'catalog_product_entity'],
                    'link.product_id = child.entity_id',
                    ['child_sku' => 'sku']
                )
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('product.entity_id', $where);
                    $where->equalTo('product.type_id', 'configurable');
                });

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield $row;
            }
        }
    }

    private function mapStore(string $storeCode): string
    {
        return $this->storeMap[$storeCode] ?? '';
    }

    protected function joinGallery(Select $select): void
    {
        $select
            ->join(
                ['gallery_entity' => 'catalog_product_entity_media_gallery_value_to_entity'],
                'gallery_entity.entity_id = product.entity_id',
                []
            )
            ->join(
                ['gallery' => 'catalog_product_entity_media_gallery'],
                (new Predicate())
                    ->literal('gallery.value_id = gallery_entity.value_id')
                    ->equalTo('gallery.media_type', 'image'),
                ['image' => 'value']
            );
    }

    public function fetchProductUrls(SelectConditionGenerator $conditionGenerator): iterable
    {
        $storeIds = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap));

        if (!$storeIds) {
            return;
        }

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createUrlRewritesSelect($condition, $storeIds);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $row['store'] = $this->storeMap[$storeIds[$row['store_id']]] ?? '';
                unset($row['store_id']);
                yield $row;
            }
        }
    }

    private function createUrlRewritesSelect(SelectCondition $condition, array $storeIds): Select
    {
        return $this->sql->select(['product' => 'catalog_product_entity'])
            ->columns(['sku'])
            ->join(
                ['rewrite' => 'url_rewrite'],
                (new Predicate())
                    ->equalTo('rewrite.entity_type', 'product')
                    ->literal('rewrite.entity_id = product.entity_id'),
                ['url' => 'request_path', 'store_id']
            )
            ->where(static function (Where $where) use ($condition, $storeIds): void {
                $condition->apply('product.entity_id', $where);
                $where->in('rewrite.store_id', array_keys($storeIds));
                $where->isNull('rewrite.metadata');
                $where->equalTo('rewrite.redirect_type', 0);
            });
    }

    protected function generateProductAttributeData(SelectConditionGenerator $conditionGenerator): \Generator
    {
        $varcharType = ['type' => 'varchar'];
        $intType = ['type' => 'int'];
        $attributes = [
            'url_path' => $varcharType,
            'links_purchased_separately' => $intType,
            'links_title' => $varcharType,
            'samples_title' => $varcharType,
        ];
        foreach (['image', 'small_image', 'thumbnail'] as $attribute) {
            $attributes[$attribute] = $varcharType;
            $attributes[$attribute . '_label'] = $varcharType;
        }

        $attributes += $this->eavInfo->fetchProductAttributes();

        $attributeCodes = array_keys($attributes);
        foreach ($this->ignoredAttributes as $attribute) {
            unset($attributes[$attribute]);
        }

        $attributeIds = $this->eavInfo->fetchAttributeIds('catalog_product', $attributeCodes);
        $storeMap = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap));
        $productTaxClassIdToName = $this->lookup->fetchTaxClassNameById('PRODUCT');

        $select = $this->sql->select(['option' => 'eav_attribute_option'])
            ->columns(['id' => 'option_id', 'attribute_id'])
            ->join(['name' => 'eav_attribute_option_value'], 'name.option_id = option.option_id', ['value'])
            ->where(static function (Where $where) use ($attributeIds): void {
                $where->equalTo('name.store_id', 0);
                $where->in('option.attribute_id', array_values($attributeIds));
            });

        $optionMap = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $optionMap[$row['attribute_id']][$row['id']] = $row['value'];
        }

        $attributeByTable = [];
        $isMultiple = [];
        foreach ($attributes as $code => $info) {
            if (!isset($attributeIds[$code])) {
                continue;
            }
            $tableName = 'catalog_product_entity_' . $info['type'];
            $attributeByTable[$tableName][] = $attributeIds[$code];
        }

        $isMultiple['catalog_product_entity_varchar'] = new Expression('(attribute.value REGEXP ?)', '^[0-9]+,');
        $isMultiple['catalog_product_entity_text'] = new Expression('(attribute.value REGEXP ?)', '^[0-9]+,');

        $attributeCodeToId = array_flip($attributeIds);
        foreach ($conditionGenerator->conditions() as $condition) {
            $selects = [
                $this->sql->select(['entity' => 'catalog_product_entity'])
                    ->columns([
                        'attribute_id' => new Expression('?', 'entity_id'),
                        'store_id' => new Literal('0'),
                        'value' => new Expression('LPAD(entity_id, ?, ?)', [10, '0']),
                        'is_multiple' => new Literal('0'),
                        'sku',
                    ])
                    ->where(static function (Where $where) use ($condition): void {
                        $condition->apply('entity_id', $where);
                    }),
            ];

            foreach ($attributeByTable as $table => $tableAttributes) {
                $selects[] = $this->sql->select(['attribute' => $table])
                    ->columns([
                        'attribute_id',
                        'store_id',
                        'value',
                        'is_multiple' => $isMultiple[$table] ?? new Literal('0'),
                    ])
                    ->join(['product' => 'catalog_product_entity'], 'product.entity_id = attribute.entity_id', ['sku'])
                    ->where(static function (Where $where) use ($condition, $tableAttributes, $storeMap): void {
                        $condition->apply('attribute.entity_id', $where);
                        $where->in('attribute.attribute_id', $tableAttributes);
                        $where->in('attribute.store_id', array_merge([0], array_keys($storeMap)));
                    });
            }

            foreach ($this->sql
                ->prepareStatementForSqlObject(
                    new Combine($selects, Combine::COMBINE_UNION, Select::QUANTIFIER_ALL)
                )
                ->execute() as $row) {
                if ($row['store_id'] === '0' && $row['value'] == null) {
                    continue;
                }

                $attributeCode = $attributeCodeToId[$row['attribute_id']] ?? $row['attribute_id'];
                $value = $this->resolveOptionId($optionMap, $row);
                if ($attributeCode === 'tax_class_id' && $value !== null) {
                    $value = $productTaxClassIdToName[$value] ?? $value;
                }

                yield [
                    'sku' => $row['sku'],
                    'attribute' => $attributeCode,
                    'value' => $value,
                    'store' => $this->mapStore($storeMap[$row['store_id']] ?? ''),
                ];
            }
        }
    }

    private function applyMappers(string $code, iterable $data): iterable
    {
        if (isset($this->rowMappers[$code])) {
            return $this->rowMappers[$code]->apply($data);
        }

        return $data;
    }

    public function fetchProductTierPrices(SelectConditionGenerator $conditionGenerator): iterable
    {
        $websiteIdToCode = array_flip($this->eavInfo->fetchDirectWebsiteMap());
        $customerGroupIdToCode = $this->lookup->fetchCustomerGroupCodeById(includeNotLoggedIn: false);

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['tier' => 'catalog_product_entity_tier_price'])
                ->columns([
                    'customer_group_id',
                    'website_id',
                    'all_groups',
                    'qty',
                    'value',
                    'percentage_value',
                ])
                ->join(
                    ['product' => 'catalog_product_entity'],
                    'product.entity_id = tier.entity_id',
                    ['sku']
                )
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('tier.entity_id', $where);
                })
                ->order(['tier.entity_id ASC', 'tier.website_id ASC', 'tier.customer_group_id ASC', 'tier.qty ASC']);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $websiteId = (int)$row['website_id'];
                if ($websiteId > 0 && !isset($websiteIdToCode[$websiteId])) {
                    continue;
                }

                $allGroups = (int)$row['all_groups'];
                $customerGroupId = (int)$row['customer_group_id'];
                $exportedCustomerGroup = ($allGroups === 1 || $customerGroupId === 0)
                    ? 0
                    : ($customerGroupIdToCode[$customerGroupId] ?? $customerGroupId);

                yield [
                    'sku' => $row['sku'],
                    'customer_group_id' => $exportedCustomerGroup,
                    'website' => $websiteId === 0 ? '' : (string)$websiteIdToCode[$websiteId],
                    'all_groups' => $allGroups,
                    'qty' => (float)$row['qty'],
                    'value' => (float)$row['value'],
                    'percentage_value' => $row['percentage_value'] ?? '',
                ];
            }
        }
    }

    public function getSuperLinkTypeId(): int
    {
        return $this->linkInfo->getSuperLinkTypeId();
    }

    public function fetchGroupedProductRelations(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->linkInfo->fetchGroupedRelations($conditionGenerator);
    }

    public function fetchProductLinks(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->linkInfo->fetchProductLinks($conditionGenerator);
    }

    public function fetchBundleOptions(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->bundleInfo->fetchOptions($conditionGenerator);
    }

    public function fetchBundleSelections(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->bundleInfo->fetchSelections($conditionGenerator);
    }

    public function fetchBundleSelectionPrices(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->bundleInfo->fetchSelectionPrices($conditionGenerator);
    }

    public function fetchCustomOptions(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->customOptionInfo->fetchOptions($conditionGenerator);
    }

    public function fetchCustomOptionValues(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->customOptionInfo->fetchOptionValues($conditionGenerator);
    }

    public function fetchDownloadableLinks(SelectConditionGenerator $conditionGenerator): iterable
    {
        return $this->downloadableInfo->fetchLinks($conditionGenerator);
    }
}
