<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;


use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\TableIdentifier;
use Laminas\Db\Sql\Where;

class MagentoEavInfo
{
    private ?array $existingTables;

    private array $standardAttributes = [
        'image', 'small_image', 'thumbnail', 'custom_design', 'custom_design_from',
        'custom_design_to',
        'custom_layout',
        'custom_layout_update',
        'gallery',
        'page_layout',
        'swatch_image'
    ];

    public function __construct(private readonly Sql $sql)
    {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        return new self(new Sql($adapter));
    }

    public function fetchEntityTypes(): array
    {
        $select = $this->sql->select();

        $select->from('eav_entity_type')
            ->columns(['id' => 'entity_type_id', 'type' => 'entity_type_code']);

        $result = [];

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['type']] = (int)$row['id'];
        }

        return $result;
    }

    public function fetchProductAttributes(array $ignoredAttributes = [])
    {
        $ignoredAttributes = array_merge($ignoredAttributes, $this->standardAttributes);
        $select = $this->sql->select()
            ->from(['attribute' => 'eav_attribute'])
            ->columns(
                [
                    'name' => 'frontend_label',
                    'code' => 'attribute_code',
                    'type' => 'backend_type',
                    'input' => 'frontend_input',
                ]
            )
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->join(
                ['catalog_attribute' => 'catalog_eav_attribute'],
                'attribute.attribute_id = catalog_attribute.attribute_id',
                []
            )
            ->where(
                function (Where $where) use ($ignoredAttributes) {
                    $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                    $where->notEqualTo('attribute.backend_type', 'static');
                    $where->equalTo('catalog_attribute.is_visible', true);

                    $where->notIn('attribute.attribute_code', $ignoredAttributes);
                }
            );

        $result = [];

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['code']] = $row;
        }

        return $result;
    }

    /**
     * @param list<string> $attributeCodes
     * @return array<string, array{id: int, code: string, type: string, input: string}>
     */
    public function fetchCategoryAttributes(array $attributeCodes = []): array
    {
        $select = $this->sql->select()
            ->from(['attribute' => 'eav_attribute'])
            ->columns([
                'id' => 'attribute_id',
                'code' => 'attribute_code',
                'type' => 'backend_type',
                'input' => 'frontend_input',
            ])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where(static function (Where $where) use ($attributeCodes): void {
                $where->equalTo('entity_type.entity_type_code', 'catalog_category');
                $where->notEqualTo('attribute.backend_type', 'static');
                if ($attributeCodes) {
                    $where->in('attribute.attribute_code', $attributeCodes);
                }
            });

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['code']] = [
                'id' => (int)$row['id'],
                'code' => (string)$row['code'],
                'type' => (string)$row['type'],
                'input' => (string)$row['input'],
            ];
        }

        return $result;
    }

    public function fetchAllProductAttributeIds()
    {
        $select = $this->sql->select()
            ->from(['attribute' => 'eav_attribute'])
            ->columns(
                [
                    'code' => 'attribute_code',
                    'id' => 'attribute_id'
                ]
            )
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where(
                function (Where $where) {
                    $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                }
            );

        $result = [];

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['code']] = (int)$row['id'];
        }

        return $result;
    }


    public function fetchProductAttributeConfiguration(array $attributeCodes): iterable
    {
        if (!$attributeCodes) {
            return;
        }

        $select = $this->sql->select()
            ->from(['attribute' => 'eav_attribute'])
            ->columns(['*'])
            ->join(
                ['catalog_attribute' => 'catalog_eav_attribute'],
                'attribute.attribute_id = catalog_attribute.attribute_id',
                ['*']
            )
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where(
                function (Where $where) use ($attributeCodes) {
                    $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                    $where->in('attribute.attribute_code', $attributeCodes);
                }
            );

        $scopes = [1 => 'global', 0 => 'store', 2 => 'website'];

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            yield $row['attribute_code'] => [
                'input' => $row['frontend_input'],
                'scope' => $scopes[$row['is_global']],
                'option' => $this->isOptionAttribute($row) ? 1 : 0,
                'default' => $row['default_value'] ?? '',
                'unique' => (int)$row['is_unique'],
                'required' => (int)$row['is_required'],
                'validation' => $row['frontend_class'] ?? '',
                'searchable' => (int)$row['is_searchable'],
                'advanced_search' => (int)$row['is_visible_in_advanced_search'],
                'layered' => (int)$row['is_filterable'],
                'layered_search' => (int)$row['is_filterable_in_search'],
                'promotion' => (int)($row['is_used_for_promo_rules'] ?: $row['is_used_for_price_rules']),
                'product_list' => (int)$row['used_in_product_listing'],
                'product_page' => (int)$row['is_visible_on_front'],
                'sortable' => (int)$row['used_for_sort_by'],
                'comparable' => (int)$row['is_comparable'],
                'apply_to' => $row['apply_to'] ?? '',
                'html' => (int)$row['is_html_allowed_on_front'],
                'position' => (int)$row['position'],
                'additional_data' => $row['additional_data'] ?? '',
            ];
        }
    }

    public static function isOptionInput(string $input): bool
    {
        return $input === 'select' || $input === 'multiselect';
    }

    private function isOptionAttribute(array $row): bool
    {
        return self::isOptionInput((string)$row['frontend_input'])
            && ($row['backend_type'] === 'int' || $row['backend_type'] === 'varchar')
            && in_array($row['source_model'], [
                null,
                '',
                'Magento\Eav\Model\Entity\Attribute\Source\Table',
            ], true);
    }

    public function fetchAttributeSets(array $attributeCodes): iterable
    {
        if (!$attributeCodes) {
            return;
        }

        $select = $this->sql->select()
            ->from(['attribute_relation' => 'eav_entity_attribute'])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute_relation.entity_type_id',
                []
            )
            ->columns([])
            ->join(
                ['attribute_set' => 'eav_attribute_set'],
                'attribute_set.attribute_set_id = attribute_relation.attribute_set_id',
                ['set' => 'attribute_set_name']
            )
            ->join(
                ['attribute' => 'eav_attribute'],
                'attribute_relation.attribute_id = attribute.attribute_id',
                ['attribute' => 'attribute_code']
            )
            ->join(
                ['attribute_group' => 'eav_attribute_group'],
                'attribute_group.attribute_group_id = attribute_relation.attribute_group_id',
                ['group' => 'attribute_group_name']
            )
            ->order(new Expression('(attribute_set_name = ?) DESC', 'Default'))
            ->order('attribute_set.attribute_set_id ASC')
            ->order('attribute_group.sort_order ASC')
            ->order('attribute_relation.sort_order ASC')

            ->where(
                function (Where $where) use ($attributeCodes) {
                    $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                    $where->in('attribute.attribute_code', $attributeCodes);
                }
            );

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            yield $row;
        }
    }

    public function fetchStoreMap(): array
    {
        $select = $this->sql->select('store')
            ->columns(['code', 'store_id'])
            ->where(static function (Where $where): void {
                $where->greaterThan('store_id', 0);
            });

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[$row['code']] = (int)$row['store_id'];
        }

        return $map;
    }

    /**
     * @return array<string, int>
     */
    public function fetchActiveStoreMap(): array
    {
        $select = $this->sql->select('store')
            ->columns(['code', 'store_id'])
            ->where(static function (Where $where): void {
                $where->greaterThan('store_id', 0);
                $where->equalTo('is_active', 1);
            });

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(string)$row['code']] = (int)$row['store_id'];
        }

        return $map;
    }

    public function fetchWebsiteMap(array $storeMap = []): array
    {
        if (!$storeMap) {
            return [];
        }

        $select = $this->sql->select('store')
            ->columns(['code', 'website_id'])
            ->where(function (Where $where) use ($storeMap) {
                $where->greaterThan('store_id', 0);
                $where->in('code', array_keys($storeMap));
            });

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[$row['code']] = (int)$row['website_id'];
        }

        return $map;
    }

    public function fetchDirectWebsiteMap(): array
    {
        $select = $this->sql->select('store_website')
            ->columns(['code', 'website_id'])
            ->where(static function (Where $where): void {
                $where->greaterThan('website_id', 0);
            });

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[$row['code']] = (int)$row['website_id'];
        }

        return $map;
    }

    public function fetchGroupMap(): array
    {
        $select = $this->sql->select('store_group')
            ->columns(['code', 'group_id'])
            ->where(static function (Where $where): void {
                $where->greaterThan('group_id', 0);
            });

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            if ($row['code'] !== null && $row['code'] !== '') {
                $map[$row['code']] = (int)$row['group_id'];
            }
        }

        return $map;
    }

    public function fetchAttributeOptions(string $entityType, array $attributeCodes): array
    {
        if (!$attributeCodes) {
            return [];
        }

        $select = $this->sql->select()
            ->from(['attribute' => 'eav_attribute'])
            ->columns(['attribute_code'])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->join(
                ['option' => 'eav_attribute_option'],
                'option.attribute_id = attribute.attribute_id',
                ['option_id']
            )
            ->join(
                ['option_value' => 'eav_attribute_option_value'],
                'option_value.option_id = option.option_id',
                ['value']
            )
            ->where(
                function (Where $where) use ($attributeCodes, $entityType) {
                    $where->equalTo('entity_type.entity_type_code', $entityType);
                    $where->equalTo('option_value.store_id', 0);
                    $where->in('attribute.attribute_code', $attributeCodes);
                }
            )
            ->order('option.sort_order ASC')
            ->order('option_value.value ASC')
        ;

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['attribute_code']][$row['option_id']] = $row['value'];
        }

        return $result;
    }

    public function hasTable(string $tableName): bool
    {
        if (!isset($this->existingTables)) {
            $select = $this->sql->select(new TableIdentifier('TABLES', 'information_schema'))
                ->columns(['table_name' => 'TABLE_NAME'])
                ->where(static function (Where $where): void {
                    $where->literal('TABLE_SCHEMA = DATABASE()');
                    $where->equalTo('TABLE_TYPE', 'BASE TABLE');
                });

            $this->existingTables = [];
            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $name = (string)$row['table_name'];
                $this->existingTables[$name] = $name;
            }
        }

        return isset($this->existingTables[$tableName]);
    }

    public function resetTableCache(): void
    {
        $this->existingTables = null;
    }

    public function fetchAttributeIds(string $entityType, array $attributeCodes): array
    {
        if (!$attributeCodes) {
            return [];
        }

        $select = $this->sql->select()
            ->from(['attribute' => 'eav_attribute'])
            ->columns(['attribute_code', 'attribute_id'])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where(
                function (Where $where) use ($attributeCodes, $entityType) {
                    $where->equalTo('entity_type.entity_type_code', $entityType);
                    $where->in('attribute.attribute_code', $attributeCodes);
                }
            )
        ;

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['attribute_code']] = (int)$row['attribute_id'];
        }

        return $result;
    }

    public function fetchDefaultEntityAttributeSet(string ...$entityTypes): array
    {
        if (!$entityTypes) {
            return [];
        }

        $select = $this->sql->select()
            ->from('eav_entity_type')
            ->columns(['entity_type_code', 'default_attribute_set_id'])
            ->where(
                function (Where $where) use ($entityTypes) {
                    $where->in('entity_type_code', $entityTypes);
                }
            )
        ;

        $result = [];

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[$row['entity_type_code']] = (int)$row['default_attribute_set_id'];
        }
        return $result;
    }

    public function fetchAttributeSetMap(string $entityType): array
    {
        $entityTypeId = $this->fetchEntityTypes()[$entityType];

        $select = $this->sql->select('eav_attribute_set')
            ->columns(['id' => 'attribute_set_id', 'name' => 'attribute_set_name'])
            ->where(function (Where $where) use ($entityTypeId) {
                $where->equalTo('entity_type_id', $entityTypeId);
            });

        $results = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $results[$row['id']] = $row['name'];
        }

        return $results;
    }

    public function fetchAttributeLabels(array $attributeCodes): iterable
    {
        if (!$attributeCodes) {
            return;
        }

        $select = $this->sql->select(['label' => 'eav_attribute_label'])
            ->columns(['label' => 'value'])
            ->join(
                ['attribute' => 'eav_attribute'],
                'attribute.attribute_id = label.attribute_id',
                ['attribute' => 'attribute_code']
            )
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->join(
                ['store' => 'store'],
                'store.store_id = label.store_id',
                ['store' => 'code']
            )
            ->where(static function (Where $where) use ($attributeCodes): void {
                $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                $where->greaterThan('label.store_id', 0);
                $where->in('attribute.attribute_code', $attributeCodes);
            })
            ->order(['attribute.attribute_code ASC', 'store.store_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            yield [
                'attribute' => (string)$row['attribute'],
                'store' => (string)$row['store'],
                'label' => (string)($row['label'] ?? ''),
            ];
        }
    }

    public function fetchAttributeOptionLabels(array $attributeCodes): iterable
    {
        if (!$attributeCodes) {
            return;
        }

        $select = $this->sql->select(['option_value' => 'eav_attribute_option_value'])
            ->columns(['label' => 'value'])
            ->join(
                ['option' => 'eav_attribute_option'],
                'option.option_id = option_value.option_id',
                []
            )
            ->join(
                ['default_value' => 'eav_attribute_option_value'],
                (new Predicate())
                    ->literal('default_value.option_id = option.option_id')
                    ->equalTo('default_value.store_id', 0),
                ['option' => 'value']
            )
            ->join(
                ['attribute' => 'eav_attribute'],
                'attribute.attribute_id = option.attribute_id',
                ['attribute' => 'attribute_code']
            )
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->join(
                ['store' => 'store'],
                'store.store_id = option_value.store_id',
                ['store' => 'code']
            )
            ->where(static function (Where $where) use ($attributeCodes): void {
                $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                $where->greaterThan('option_value.store_id', 0);
                $where->in('attribute.attribute_code', $attributeCodes);
            })
            ->order(['attribute.attribute_code ASC', 'option.sort_order ASC', 'option.option_id ASC', 'store.store_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            yield [
                'attribute' => (string)$row['attribute'],
                'option' => (string)$row['option'],
                'store' => (string)$row['store'],
                'label' => (string)($row['label'] ?? ''),
            ];
        }
    }

    public function fetchAttributeOptionSwatches(array $attributeCodes): iterable
    {
        if (!$attributeCodes || !$this->hasTable('eav_attribute_option_swatch')) {
            return;
        }

        $select = $this->sql->select(['swatch' => 'eav_attribute_option_swatch'])
            ->columns(['swatch_type' => 'type', 'value'])
            ->join(
                ['option' => 'eav_attribute_option'],
                'option.option_id = swatch.option_id',
                []
            )
            ->join(
                ['default_value' => 'eav_attribute_option_value'],
                (new Predicate())
                    ->literal('default_value.option_id = option.option_id')
                    ->equalTo('default_value.store_id', 0),
                ['option' => 'value']
            )
            ->join(
                ['attribute' => 'eav_attribute'],
                'attribute.attribute_id = option.attribute_id',
                ['attribute' => 'attribute_code']
            )
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->where(static function (Where $where) use ($attributeCodes): void {
                $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                $where->equalTo('swatch.store_id', 0);
                $where->in('attribute.attribute_code', $attributeCodes);
            })
            ->order(['attribute.attribute_code ASC', 'option.sort_order ASC', 'option.option_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            yield [
                'attribute' => (string)$row['attribute'],
                'option' => (string)$row['option'],
                'swatch_type' => (int)$row['swatch_type'],
                'value' => (string)($row['value'] ?? ''),
            ];
        }
    }
}
