<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\SelectConditionGenerator;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ProductLinkInfo
{
    private const array STANDARD_LINK_TYPES = ['relation', 'up_sell', 'cross_sell'];

    public function __construct(
        private readonly Sql $sql
    ) {
    }

    public function getSuperLinkTypeId(): int
    {
        $select = $this->sql->select('catalog_product_link_type')
            ->columns(['id' => 'link_type_id'])
            ->where(static function (Where $where): void {
                $where->equalTo('code', 'super');
            });

        return (int)$this->sql->prepareStatementForSqlObject($select)->execute()->current()['id'];
    }

    public function fetchGroupedRelations(SelectConditionGenerator $conditionGenerator): iterable
    {
        $linkTypeId = $this->getSuperLinkTypeId();

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createBaseLinkSelect()
                ->where(static function (Where $where) use ($condition, $linkTypeId): void {
                    $condition->apply('product.entity_id', $where);
                    $where->equalTo('product.type_id', 'grouped');
                    $where->equalTo('link.link_type_id', $linkTypeId);
                })
                ->order(['product.entity_id ASC', 'position_value.value ASC', 'link.link_id ASC']);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'product_sku' => (string)$row['product_sku'],
                    'linked_product_sku' => (string)$row['linked_product_sku'],
                    'position' => $row['position'] !== null ? (int)$row['position'] : '',
                    'qty' => $row['qty'] !== null ? (float)$row['qty'] : '',
                ];
            }
        }
    }

    public function fetchProductLinks(SelectConditionGenerator $conditionGenerator): iterable
    {
        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->createBaseLinkSelect()
                ->join(
                    ['link_type' => 'catalog_product_link_type'],
                    'link_type.link_type_id = link.link_type_id',
                    ['link_type' => 'code']
                )
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('product.entity_id', $where);
                    $where->in('link_type.code', self::STANDARD_LINK_TYPES);
                })
                ->order(['product.entity_id ASC', 'link_type.link_type_id ASC', 'position_value.value ASC', 'link.link_id ASC']);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                yield [
                    'product_sku' => (string)$row['product_sku'],
                    'linked_product_sku' => (string)$row['linked_product_sku'],
                    'link_type' => (string)$row['link_type'],
                    'position' => $row['position'] !== null ? (int)$row['position'] : '',
                    'qty' => $row['qty'] !== null ? (float)$row['qty'] : '',
                ];
            }
        }
    }

    private function createBaseLinkSelect(): Select
    {
        return $this->sql->select(['product' => 'catalog_product_entity'])
            ->columns(['product_sku' => 'sku'])
            ->join(
                ['link' => 'catalog_product_link'],
                'link.product_id = product.entity_id',
                []
            )
            ->join(
                ['linked_product' => 'catalog_product_entity'],
                'link.linked_product_id = linked_product.entity_id',
                ['linked_product_sku' => 'sku']
            )
            ->join(
                ['position_attribute' => 'catalog_product_link_attribute'],
                (new Predicate())
                    ->literal('position_attribute.link_type_id = link.link_type_id')
                    ->equalTo('position_attribute.product_link_attribute_code', 'position'),
                [],
                Select::JOIN_LEFT
            )
            ->join(
                ['position_value' => 'catalog_product_link_attribute_int'],
                (new Predicate())
                    ->literal('position_value.link_id = link.link_id')
                    ->literal('position_value.product_link_attribute_id = position_attribute.product_link_attribute_id'),
                ['position' => 'value'],
                Select::JOIN_LEFT
            )
            ->join(
                ['qty_attribute' => 'catalog_product_link_attribute'],
                (new Predicate())
                    ->literal('qty_attribute.link_type_id = link.link_type_id')
                    ->equalTo('qty_attribute.product_link_attribute_code', 'qty'),
                [],
                Select::JOIN_LEFT
            )
            ->join(
                ['qty_value' => 'catalog_product_link_attribute_decimal'],
                (new Predicate())
                    ->literal('qty_value.link_id = link.link_id')
                    ->literal('qty_value.product_link_attribute_id = qty_attribute.product_link_attribute_id'),
                ['qty' => 'value'],
                Select::JOIN_LEFT
            );
    }
}
