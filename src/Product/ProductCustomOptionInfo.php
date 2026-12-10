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

class ProductCustomOptionInfo
{
    private readonly MigrationMapTable $optionMapTable;
    private readonly MigrationMapTable $valueMapTable;

    /**
     * @param array<string, string> $storeMap
     */
    public function __construct(
        private readonly MagentoEavInfo $eavInfo,
        private readonly Sql $sql,
        private readonly array $storeMap
    ) {
        $this->optionMapTable = ProductCustomOptionImport::createOptionMapTable($eavInfo, $sql);
        $this->valueMapTable = ProductCustomOptionImport::createValueMapTable($eavInfo, $sql);
    }

    public function fetchOptions(SelectConditionGenerator $conditionGenerator): iterable
    {
        $storeIdToCode = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap) + ['' => 0]);

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createOptionSelect(
                $condition,
                [
                    'option_id',
                    'type',
                    'is_require',
                    'sku_suffix' => 'sku',
                    'max_characters',
                    'file_extension',
                    'image_size_x',
                    'image_size_y',
                    'sort_order',
                ]
            )
                ->join(
                    ['option_title' => 'catalog_product_option_title'],
                    'option_title.option_id = option.option_id',
                    ['store_id', 'title']
                )
                ->join(
                    ['option_price' => 'catalog_product_option_price'],
                    (new Predicate())
                        ->literal('option_price.option_id = option.option_id')
                        ->literal('option_price.store_id = option_title.store_id'),
                    ['price', 'price_type'],
                    Select::JOIN_LEFT
                )
                ->where(static function (Where $where) use ($storeIdToCode): void {
                    $where->in('option_title.store_id', array_keys($storeIdToCode));
                })
                ->order([
                    'option.product_id ASC',
                    'option.sort_order ASC',
                    'option.option_id ASC',
                    'option_title.store_id ASC',
                ]);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => (string)$row['sku'],
                    'option_key' => $this->formatMappedKey($this->optionMapTable, $row, 'mapped_option_key', 'option_id'),
                    'type' => (string)$row['type'],
                    'is_require' => (int)$row['is_require'],
                    'sort_order' => (int)$row['sort_order'],
                    'store' => ScopeCodeResolver::resolveExportedStoreCode(
                        (int)$row['store_id'],
                        $storeIdToCode,
                        $this->storeMap
                    ),
                    'title' => (string)($row['title'] ?? ''),
                    'price' => $row['price'] !== null ? (float)$row['price'] : '',
                    'price_type' => $row['price_type'] !== null ? (string)$row['price_type'] : '',
                    'sku_suffix' => $row['sku_suffix'] !== null ? (string)$row['sku_suffix'] : '',
                    'max_characters' => $row['max_characters'] !== null ? (int)$row['max_characters'] : '',
                    'file_extension' => $row['file_extension'] !== null ? (string)$row['file_extension'] : '',
                    'image_size_x' => $row['image_size_x'] !== null ? (int)$row['image_size_x'] : '',
                    'image_size_y' => $row['image_size_y'] !== null ? (int)$row['image_size_y'] : '',
                ];
            }
        }
    }

    public function fetchOptionValues(SelectConditionGenerator $conditionGenerator): iterable
    {
        $storeIdToCode = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap) + ['' => 0]);

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createOptionSelect($condition)
                ->join(
                    ['option_value' => 'catalog_product_option_type_value'],
                    'option_value.option_id = option.option_id',
                    ['option_type_id', 'sku_suffix' => 'sku', 'sort_order']
                )
                ->join(
                    ['value_title' => 'catalog_product_option_type_title'],
                    'value_title.option_type_id = option_value.option_type_id',
                    ['store_id', 'title']
                )
                ->join(
                    ['value_price' => 'catalog_product_option_type_price'],
                    (new Predicate())
                        ->literal('value_price.option_type_id = option_value.option_type_id')
                        ->literal('value_price.store_id = value_title.store_id'),
                    ['price', 'price_type'],
                    Select::JOIN_LEFT
                )
                ->where(static function (Where $where) use ($storeIdToCode): void {
                    $where->in('value_title.store_id', array_keys($storeIdToCode));
                })
                ->order([
                    'option.product_id ASC',
                    'option.sort_order ASC',
                    'option.option_id ASC',
                    'option_value.sort_order ASC',
                    'option_value.option_type_id ASC',
                    'value_title.store_id ASC',
                ]);

            $this->valueMapTable->joinOntoSelect($select, 'option_value', 'value_map', 'mapped_value_key');

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'sku' => (string)$row['sku'],
                    'option_key' => $this->formatMappedKey($this->optionMapTable, $row, 'mapped_option_key', 'option_id'),
                    'value_key' => $this->formatMappedKey($this->valueMapTable, $row, 'mapped_value_key', 'option_type_id'),
                    'sort_order' => (int)$row['sort_order'],
                    'store' => ScopeCodeResolver::resolveExportedStoreCode(
                        (int)$row['store_id'],
                        $storeIdToCode,
                        $this->storeMap
                    ),
                    'title' => (string)($row['title'] ?? ''),
                    'price' => $row['price'] !== null ? (float)$row['price'] : '',
                    'price_type' => $row['price_type'] !== null ? (string)$row['price_type'] : '',
                    'sku_suffix' => $row['sku_suffix'] !== null ? (string)$row['sku_suffix'] : '',
                ];
            }
        }
    }

    /**
     * @param array<int|string, string> $optionColumns
     */
    private function createOptionSelect(SelectCondition $condition, array $optionColumns = ['option_id']): Select
    {
        $select = $this->sql->select(['product' => 'catalog_product_entity'])
            ->columns(['sku'])
            ->join(
                ['option' => 'catalog_product_option'],
                'option.product_id = product.entity_id',
                $optionColumns
            )
            ->where(static function (Where $where) use ($condition): void {
                $condition->apply('product.entity_id', $where);
            });

        $this->optionMapTable->joinOntoSelect($select, 'option', 'option_map', 'mapped_option_key');

        return $select;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatMappedKey(
        MigrationMapTable $mapTable,
        array $row,
        string $mappedColumn,
        string $idColumn
    ): string {
        return $mapTable->formatExportedKey(
            isset($row[$mappedColumn]) ? (string)$row[$mappedColumn] : null,
            (int)$row[$idColumn]
        );
    }
}
