<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\MagentoEavInfo;
use EcomDev\MagentoMigration\ScopeCodeResolver;
use EcomDev\MagentoMigration\SelectCondition;
use EcomDev\MagentoMigration\SelectConditionGenerator;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ProductBundleInfo
{
    private readonly MigrationMapTable $optionMapTable;

    /**
     * @param array<string, string> $storeMap
     */
    public function __construct(
        private readonly MagentoEavInfo $eavInfo,
        private readonly Sql $sql,
        private readonly array $storeMap
    ) {
        $this->optionMapTable = ProductBundleImport::createOptionMapTable($eavInfo, $sql);
    }

    public function fetchOptions(SelectConditionGenerator $conditionGenerator): iterable
    {
        $storeIdToCode = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap) + ['' => 0]);

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createBundleOptionSelect($condition, ['option_id', 'type', 'required', 'position'])
                ->join(
                    ['option_value' => 'catalog_product_bundle_option_value'],
                    (new Predicate())
                        ->literal('option_value.option_id = option.option_id')
                        ->literal('option_value.parent_product_id = product.entity_id'),
                    ['store_id', 'title']
                )
                ->where(static function (Where $where) use ($storeIdToCode): void {
                    $where->in('option_value.store_id', array_keys($storeIdToCode));
                })
                ->order(['option.parent_id ASC', 'option.position ASC', 'option.option_id ASC', 'option_value.store_id ASC']);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => $row['sku'],
                    'option_key' => $this->formatOptionKey($row),
                    'type' => (string)$row['type'],
                    'required' => (int)$row['required'],
                    'position' => (int)$row['position'],
                    'store' => ScopeCodeResolver::resolveExportedStoreCode(
                        (int)$row['store_id'],
                        $storeIdToCode,
                        $this->storeMap
                    ),
                    'title' => (string)($row['title'] ?? ''),
                ];
            }
        }
    }

    public function fetchSelections(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createBundleOptionSelect($condition)
                ->join(
                    ['selection' => 'catalog_product_bundle_selection'],
                    'selection.option_id = option.option_id',
                    [
                        'position',
                        'is_default',
                        'selection_price_type',
                        'selection_price_value',
                        'selection_qty',
                        'selection_can_change_qty',
                    ]
                )
                ->join(
                    ['child' => 'catalog_product_entity'],
                    'child.entity_id = selection.product_id',
                    ['child_sku' => 'sku']
                )
                ->order(['option.parent_id ASC', 'option.position ASC', 'selection.position ASC', 'selection.selection_id ASC']);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => $row['sku'],
                    'option_key' => $this->formatOptionKey($row),
                    'child_sku' => $row['child_sku'],
                    'position' => (int)$row['position'],
                    'is_default' => (int)$row['is_default'],
                    'selection_price_type' => (int)$row['selection_price_type'],
                    'selection_price_value' => (float)$row['selection_price_value'],
                    'selection_qty' => (float)$row['selection_qty'],
                    'selection_can_change_qty' => (int)$row['selection_can_change_qty'],
                ];
            }
        }
    }

    public function fetchSelectionPrices(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createBundleOptionSelect($condition)
                ->join(
                    ['selection' => 'catalog_product_bundle_selection'],
                    'selection.option_id = option.option_id',
                    []
                )
                ->join(
                    ['selection_price' => 'catalog_product_bundle_selection_price'],
                    (new Predicate())
                        ->literal('selection_price.selection_id = selection.selection_id')
                        ->literal('selection_price.parent_product_id = product.entity_id'),
                    ['selection_price_type', 'selection_price_value']
                )
                ->join(
                    ['child' => 'catalog_product_entity'],
                    'child.entity_id = selection.product_id',
                    ['child_sku' => 'sku']
                )
                ->join(
                    ['website' => 'store_website'],
                    'website.website_id = selection_price.website_id',
                    ['website' => 'code']
                )
                ->where(static function (Where $where): void {
                    $where->greaterThan('selection_price.website_id', 0);
                })
                ->order(['selection_price.parent_product_id ASC', 'selection_price.selection_id ASC', 'selection_price.website_id ASC']);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => $row['sku'],
                    'option_key' => $this->formatOptionKey($row),
                    'child_sku' => $row['child_sku'],
                    'website' => (string)$row['website'],
                    'selection_price_type' => (int)$row['selection_price_type'],
                    'selection_price_value' => (float)$row['selection_price_value'],
                ];
            }
        }
    }

    /**
     * @param list<string> $optionColumns
     */
    private function createBundleOptionSelect(SelectCondition $condition, array $optionColumns = ['option_id']): Select
    {
        $select = $this->sql->select(['product' => 'catalog_product_entity'])
            ->columns(['sku'])
            ->join(
                ['option' => 'catalog_product_bundle_option'],
                'option.parent_id = product.entity_id',
                $optionColumns
            )
            ->where(static function (Where $where) use ($condition): void {
                $condition->apply('product.entity_id', $where);
                $where->equalTo('product.type_id', 'bundle');
            });

        $this->optionMapTable->joinOntoSelect($select, 'option', 'option_map', 'mapped_option_key');

        return $select;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatOptionKey(array $row): string
    {
        return $this->optionMapTable->formatExportedKey(
            isset($row['mapped_option_key']) ? (string)$row['mapped_option_key'] : null,
            (int)$row['option_id']
        );
    }
}
