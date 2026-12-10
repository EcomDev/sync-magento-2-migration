<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\Transaction;
use Generator;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Insert;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class EavMetadataImport
{
    private const int LABEL_BATCH_SIZE = 1000;

    private const array DEFAULT_ATTRIBUTE_MODELS = [
        'source_model' => [
            'boolean' => 'Magento\Eav\Model\Entity\Attribute\Source\Boolean',
        ],
        'backend_model' => [
            'multiselect' => 'Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend',
            'price' => 'Magento\Catalog\Model\Product\Attribute\Backend\Price',
            'date' => 'Magento\Eav\Model\Entity\Attribute\Backend\Datetime',
        ],
    ];

    public function __construct(
        private readonly Sql $sql,
        private readonly MagentoEavInfo $eavInfo
    ) {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        return new self(new Sql($adapter), MagentoEavInfo::createFromAdapter($adapter));
    }

    public function importAttributes(iterable $attributes)
    {
        $attributeIds = $this->eavInfo->fetchAllProductAttributeIds();
        $entityTypes = $this->eavInfo->fetchEntityTypes();
        $productEntityTypeId = $entityTypes['catalog_product'];
        $existingAttributeModels = $this->fetchExistingAttributeModels($productEntityTypeId);
        $existingAdditionalData = $this->fetchExistingAdditionalData(array_values($attributeIds));

        Transaction::run($this->sql,
            function () use ($attributes, $attributeIds, $productEntityTypeId, $existingAttributeModels, $existingAdditionalData) {
                $additionalDataInsert = InsertOnDuplicate::create(
                    'catalog_eav_attribute',
                    [
                        'attribute_id',
                        'is_global',
                        'is_searchable',
                        'is_filterable',
                        'is_comparable',
                        'is_visible_on_front',
                        'is_html_allowed_on_front',
                        'is_used_for_price_rules',
                        'is_filterable_in_search',
                        'used_in_product_listing',
                        'used_for_sort_by',
                        'apply_to',
                        'is_wysiwyg_enabled',
                        'is_visible_in_advanced_search',
                        'is_used_for_promo_rules',
                        'position',
                        'additional_data'
                    ]
                )
                    ->onDuplicate(
                        [
                            'is_global',
                            'is_searchable',
                            'is_filterable',
                            'is_comparable',
                            'is_visible_on_front',
                            'is_html_allowed_on_front',
                            'is_used_for_price_rules',
                            'is_filterable_in_search',
                            'used_in_product_listing',
                            'used_for_sort_by',
                            'apply_to',
                            'is_wysiwyg_enabled',
                            'is_visible_in_advanced_search',
                            'is_used_for_promo_rules',
                            'position',
                            'additional_data'
                        ]
                    )
                ;

                $scopeMap = [
                    'global' => '1',
                    'store' => '0',
                    'website' => '2',
                ];

                foreach ($attributes as $info) {
                    if (!isset($attributeIds[$info['code']])) {
                        $attributeId = $this->createAttribute($info, $productEntityTypeId);
                        $attributeIds[$info['code']] = $attributeId;
                    } else {
                        $attributeId = $attributeIds[$info['code']];
                        $this->updateAttribute(
                            $attributeId,
                            $info,
                            $existingAttributeModels[$attributeId] ?? []
                        );
                    }

                    $additionalData = $info['additional_data'] ?? $existingAdditionalData[$attributeId] ?? null;
                    $additionalData = $additionalData !== '' ? $additionalData : null;

                    $isWysiwygEnabled = $info['input'] === 'textarea' ? $info['html'] : 0;

                    $additionalDataInsert = $additionalDataInsert->withRow(
                        $attributeId,
                        $scopeMap[$info['scope']],
                        $info['searchable'],
                        $info['layered'],
                        $info['comparable'],
                        $info['product_page'],
                        $info['html'],
                        $info['promotion'],
                        $info['layered_search'],
                        $info['product_list'],
                        $info['sortable'],
                        $info['apply_to'],
                        $isWysiwygEnabled,
                        $info['advanced_search'],
                        $info['promotion'],
                        $info['position'],
                        $additionalData
                    )->flushIfLimitReached($this->sql);
                }

                $additionalDataInsert->executeIfNotEmpty($this->sql);
            }
        );
    }

    public function importAttributeSets(iterable $attributeSets)
    {
        Transaction::run($this->sql,
            function () use ($attributeSets) {
                $defaultSets = [];
                $otherSets =[];

                foreach ($attributeSets as $set) {
                    if ($set['set'] === 'Default') {
                        $defaultSets[] = $set;
                        continue;
                    }

                    $otherSets[] = $set;
                }

                if ($defaultSets) {
                    $this->importAttributeSetsIntoDatabase(
                        $defaultSets
                    );
                }

                if ($otherSets) {
                    $this->importAttributeSetsIntoDatabase(
                        $otherSets
                    );
                }
            }
        );
    }

    private function createAttributeSet($setInfo, $fromSet): int
    {
        $attributeSetId = $this->sql
            ->prepareStatementForSqlObject(
                $this->sql->insert('eav_attribute_set')
                    ->values($setInfo)
            )->execute()
            ->getGeneratedValue()
        ;

        $defaultGroups = $select = $this->sql->select('eav_attribute_group')
            ->columns(
                [
                    'attribute_group_id',
                    'attribute_group_name',
                    'sort_order',
                    'attribute_group_code',
                    'default_id',
                    'tab_group_code',
                ]
            )
            ->where(
                function (Where $where) use ($fromSet) {
                    $where->equalTo('attribute_set_id', $fromSet);
                }
            )
        ;

        $defaultAttributes = $select = $this->sql->select('eav_entity_attribute')
            ->columns(
                [
                    'attribute_group_id',
                    'attribute_id',
                    'entity_type_id',
                    'sort_order',
                ]
            )
            ->where(
                function (Where $where) use ($fromSet) {
                    $where->equalTo('attribute_set_id', $fromSet);
                }
            )
        ;

        $groupMap = [];

        foreach (iterator_to_array($this->sql->prepareStatementForSqlObject($defaultGroups)->execute()) as $info) {
            $groupMap[$info['attribute_group_id']] = $this->createAttributeGroup($attributeSetId, $info);
        }

        $attributeStatement = InsertOnDuplicate::create(
            'eav_entity_attribute',
            [
                'entity_type_id',
                'attribute_set_id',
                'attribute_group_id',
                'attribute_id',
                'sort_order',
            ]
        )->onDuplicate(['attribute_group_id', 'sort_order']);

        foreach ($this->sql->prepareStatementForSqlObject($defaultAttributes)->execute() as $row) {
            $attributeStatement->withAssocRow(
                [
                    'attribute_group_id' => $groupMap[$row['attribute_group_id']],
                    'attribute_set_id' => $attributeSetId,
                ] + $row
            );
        }

        $attributeStatement->executeIfNotEmpty($this->sql);

        return (int)$attributeSetId;
    }

    /**
     * @return array<int, array{source_model: ?string, backend_model: ?string}>
     */
    private function fetchExistingAttributeModels(int $entityTypeId): array
    {
        $select = $this->sql->select('eav_attribute')
            ->columns(['attribute_id', 'source_model', 'backend_model'])
            ->where(['entity_type_id' => $entityTypeId]);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(int)$row['attribute_id']] = [
                'source_model' => $row['source_model'] !== null ? (string)$row['source_model'] : null,
                'backend_model' => $row['backend_model'] !== null ? (string)$row['backend_model'] : null,
            ];
        }

        return $result;
    }

    /**
     * @param list<int> $attributeIds
     * @return array<int, ?string>
     */
    private function fetchExistingAdditionalData(array $attributeIds): array
    {
        if (!$attributeIds) {
            return [];
        }

        $result = [];
        foreach (array_chunk($attributeIds, 1000) as $chunk) {
            $select = $this->sql->select('catalog_eav_attribute')
                ->columns(['attribute_id', 'additional_data'])
                ->where(['attribute_id' => $chunk]);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $result[(int)$row['attribute_id']] = $row['additional_data'] !== null ? (string)$row['additional_data'] : null;
            }
        }

        return $result;
    }

    /**
     * @param array{source_model?: ?string, backend_model?: ?string} $existingModels
     * @return array<string, string>
     */
    private function resolveMissingAttributeModels(string $frontendInput, array $existingModels): array
    {
        $missing = [];
        foreach (self::DEFAULT_ATTRIBUTE_MODELS as $column => $modelsByInput) {
            $defaultModel = $modelsByInput[$frontendInput] ?? null;
            $existingModel = $existingModels[$column] ?? null;
            if ($defaultModel !== null && ($existingModel === null || $existingModel === '')) {
                $missing[$column] = $defaultModel;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $attributeInfo
     * @param array{source_model?: ?string, backend_model?: ?string} $existingModels
     * @return array<string, mixed>
     */
    private function buildAttributeValues(array $attributeInfo, array $existingModels = []): array
    {
        return [
            'attribute_code' => $attributeInfo['code'],
            'backend_type' => $attributeInfo['type'],
            'frontend_input' => $attributeInfo['input'],
            'frontend_label' => $attributeInfo['name'],
            'frontend_class' => $attributeInfo['validation'],
            'is_required' => $attributeInfo['required'],
            'default_value' => $attributeInfo['default'],
            'is_unique' => $attributeInfo['unique'],
        ] + $this->resolveMissingAttributeModels((string)$attributeInfo['input'], $existingModels);
    }

    private function createAttribute(array $attributeInfo, int $entityTypeId): int
    {
        $insert = $this->sql->insert('eav_attribute')->values(
            $this->buildAttributeValues($attributeInfo) + [
                'backend_model' => null,
                'source_model' => null,
                'is_user_defined' => 1,
                'entity_type_id' => $entityTypeId,
            ],
            Insert::VALUES_SET
        );

        return (int)$this->sql->prepareStatementForSqlObject($insert)->execute()->getGeneratedValue();
    }

    /**
     * @param array{source_model?: ?string, backend_model?: ?string} $existingModels
     */
    private function updateAttribute(
        int $attributeId,
        array $attributeInfo,
        array $existingModels = []
    ): void {
        $update = $this->sql->update('eav_attribute')
            ->set($this->buildAttributeValues($attributeInfo, $existingModels))
            ->where(
                function (Where $where) use ($attributeId) {
                    $where->equalTo('attribute_id', $attributeId);
                }
            );

        $this->sql->prepareStatementForSqlObject($update)->execute();
    }

    private function fetchAttributeSets()
    {
        $select = $this->sql->select()
            ->from(['attribute_relation' => 'eav_entity_attribute'])
            ->join(
                ['entity_type' => 'eav_entity_type'],
                'entity_type.entity_type_id = attribute_relation.entity_type_id',
                []
            )
            ->columns(['sort_order'])
            ->join(
                ['attribute_set' => 'eav_attribute_set'],
                'attribute_set.attribute_set_id = attribute_relation.attribute_set_id',
                ['attribute_set_name', 'attribute_set_id']
            )
            ->join(
                ['attribute' => 'eav_attribute'],
                'attribute_relation.attribute_id = attribute.attribute_id',
                ['attribute_code']
            )
            ->join(
                ['attribute_group' => 'eav_attribute_group'],
                'attribute_group.attribute_group_id = attribute_relation.attribute_group_id',
                ['attribute_group_name', 'attribute_group_id', 'group_order' => 'sort_order']
            )
            ->order('attribute_set.attribute_set_id ASC')
            ->order('attribute_group.sort_order ASC')
            ->order('attribute_relation.sort_order ASC')
            ->where(
                function (Where $where) {
                    $where->equalTo('entity_type.entity_type_code', 'catalog_product');
                }
            )
        ;


        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $set = $result[$row['attribute_set_name']] ?? [
                'groups' => [],
                'id' => $row['attribute_set_id'],
            ];

            $set['group_sort'] = 5;

            $set['groups'][$row['attribute_group_name']] = $set['groups'][$row['attribute_group_name']] ?? [
                'attributes' => [],
                'id' => $row['attribute_group_id'],
            ];

            $set['groups'][$row['attribute_group_name']]['attributes'][$row['attribute_code']] = $row['sort_order'];

            $result[$row['attribute_set_name']] = $set;
        }

        return $result;
    }

    /**
     * @param iterable $attributeSets
     *
     */
    private function importAttributeSetsIntoDatabase(iterable $attributeSets): void
    {
        $attributeCodes = [];

        $existingAttributeSets = $this->fetchAttributeSets();

        $entityTypes = $this->eavInfo->fetchEntityTypes();
        $setsToCreate = [];
        $groupsToCreate = [];

        $dataToImport = [];
        foreach ($attributeSets as $info) {
            $attributeCodes[$info['attribute']] = $info['attribute'];
            if (!isset($existingAttributeSets[$info['set']])) {
                $setsToCreate[] = $info['set'];
            }

            if (!isset($existingAttributeSets[$info['set']]['groups'][$info['group']])) {
                $groupsToCreate[sprintf('%s|%s', $info['set'], $info['group'])] = [$info['set'], $info['group']];
            }

            $dataToImport[] = $info;
        }

        $setsToCreate = array_unique($setsToCreate);
        $groupsToCreate = array_unique($groupsToCreate, SORT_REGULAR);

        $attributeIds = $this->eavInfo->fetchAttributeIds('catalog_product', array_keys($attributeCodes));

        foreach ($setsToCreate as $set) {
            $existingAttributeSets[$set]['id'] = $this->createAttributeSet(
                ['entity_type_id' => $entityTypes['catalog_product'], 'attribute_set_name' => $set],
                $existingAttributeSets['Default']['id']
            );
        }

        $existingAttributeSets = $this->fetchAttributeSets();

        foreach ($groupsToCreate as list($set, $group)) {
            if (isset($existingAttributeSets[$set]['groups'][$group])) {
                continue;
            }

            $nextSortOrder = ($existingAttributeSets[$set]['group_sort'] ?? 0) + 10;
            $existingAttributeSets[$set]['group_sort'] = $nextSortOrder;

            $existingAttributeSets[$set]['groups'][$group] = [
                'id' => $this
                    ->createAttributeGroup(
                        $existingAttributeSets[$set]['id'],
                        [
                            'attribute_group_name' => $group,
                            'default_id' => 0,
                            'attribute_group_code' => strtolower(preg_replace('/\s+/', '-', $group)),
                            'tab_group_code' => 'basic',
                            'sort_order' => $nextSortOrder,
                        ]
                    ),
                'attributes' => [],
            ];
        }

        $attributeStatement = InsertOnDuplicate::create(
            'eav_entity_attribute',
            [
                'entity_type_id',
                'attribute_set_id',
                'attribute_group_id',
                'attribute_id',
                'sort_order',
            ]
        )
            ->onDuplicate(['sort_order'])
        ;

        foreach ($dataToImport as $row) {
            if (!isset($existingAttributeSets[$row['set']]['groups'][$row['group']]) ||
                !isset($attributeIds[$row['attribute']]) ||
                isset($existingAttributeSets[$row['set']]['groups'][$row['group']]['attributes'][$row['attribute']])) {
                continue;
            }

            $attributePositions = $existingAttributeSets[$row['set']]['groups'][$row['group']]['attributes'];

            $position = $attributePositions ? max($attributePositions) + 10 : 10;

            $existingAttributeSets[$row['set']]['groups'][$row['group']]['attributes'][$row['attribute']] = $position;

            $attributeStatement = $attributeStatement->withRow(
                $entityTypes['catalog_product'],
                $existingAttributeSets[$row['set']]['id'],
                $existingAttributeSets[$row['set']]['groups'][$row['group']]['id'],
                $attributeIds[$row['attribute']],
                $position
            )->flushIfLimitReached($this->sql);
        }

        $attributeStatement->executeIfNotEmpty($this->sql);
    }

    private function createAttributeGroup($attributeSetId, $info): int
    {
        return (int)$this->sql
            ->prepareStatementForSqlObject(
                $this->sql->insert('eav_attribute_group')
                    ->values(
                        [
                            'attribute_set_id' => $attributeSetId,
                            'attribute_group_id' => null,
                        ] + $info
                    )
            )
            ->execute()
            ->getGeneratedValue()
            ;
    }

    public function importAttributeOptions(iterable $options)
    {
        Transaction::run($this->sql,
            function () use ($options) {
                $this->importAttributeOptionsIntoDatabase($options);
            }
        );
    }

    public function importAttributeOptionSwatches(iterable $options)
    {
        Transaction::run($this->sql,
            function () use ($options) {
                $this->importAttributeOptionSwatchesInDatabase($options);
            }
        );
    }

    /**
     * @param iterable $options
     *
     */
    private function importAttributeOptionsIntoDatabase(iterable $options): void
    {
        $attributeIds = $this->eavInfo->fetchAllProductAttributeIds();
        if (!$attributeIds) {
            return;
        }

        $optionIdByAttributeValue = $this->fetchOptionIdMap(array_keys($attributeIds));

        $optionStatement = InsertOnDuplicate::create(
            'eav_attribute_option',
            [
                'option_id',
                'attribute_id',
                'sort_order',
            ]
        )
            ->onDuplicate(['sort_order'])
        ;

        foreach ($options as $option) {
            $attributeCode = (string)($option['attribute'] ?? '');
            $optionValue = (string)($option['option'] ?? '');
            if (!isset($attributeIds[$attributeCode]) || $optionValue === '') {
                continue;
            }

            $position = (int)($option['position'] ?? 0);
            $optionId = $optionIdByAttributeValue[$attributeCode][$optionValue] ?? null;
            if ($optionId === null) {
                $optionId = (int)$this->sql->prepareStatementForSqlObject(
                    $this->sql->insert('eav_attribute_option')
                        ->values([
                            'attribute_id' => $attributeIds[$attributeCode],
                            'sort_order' => $position,
                        ])
                )->execute()
                    ->getGeneratedValue()
                ;

                $this->sql->prepareStatementForSqlObject(
                    $this->sql->insert('eav_attribute_option_value')
                        ->values(['option_id' => $optionId, 'value' => $optionValue, 'store_id' => 0])
                )->execute()
                ;

                $optionIdByAttributeValue[$attributeCode][$optionValue] = $optionId;
                continue;
            }

            $optionStatement = $optionStatement
                ->withRow($optionId, $attributeIds[$attributeCode], $position)
                ->flushIfLimitReached($this->sql);
        }

        $optionStatement->executeIfNotEmpty($this->sql);
    }

    private function importAttributeOptionSwatchesInDatabase(iterable $options): void
    {
        if (!$this->eavInfo->hasTable('eav_attribute_option_swatch')) {
            return;
        }

        $attributeIds = $this->eavInfo->fetchAllProductAttributeIds();
        if (!$attributeIds) {
            return;
        }

        $optionIdByAttributeValue = $this->fetchOptionIdMap(array_keys($attributeIds));

        $optionStatement = InsertOnDuplicate::create(
            'eav_attribute_option_swatch',
            [
                'option_id',
                'store_id',
                'type',
                'value',
            ]
        )
            ->onDuplicate(['type', 'value'])
        ;

        foreach ($options as $option) {
            $attributeCode = (string)($option['attribute'] ?? '');
            $optionValue = (string)($option['option'] ?? '');
            $optionId = $optionIdByAttributeValue[$attributeCode][$optionValue] ?? null;
            if ($optionId === null) {
                continue;
            }

            $optionStatement = $optionStatement
                ->withRow($optionId, 0, (int)$option['swatch_type'], $option['value'])
                ->flushIfLimitReached($this->sql);
        }

        $optionStatement->executeIfNotEmpty($this->sql);
    }

    public function importAttributeLabels(iterable $rows): void
    {
        $attributeIds = $this->eavInfo->fetchAllProductAttributeIds();
        $storeMap = $this->eavInfo->fetchStoreMap();

        $deduped = [];
        $targetAttributeIds = [];
        foreach ($rows as $row) {
            $code = (string)($row['attribute'] ?? '');
            $store = (string)($row['store'] ?? '');
            $label = (string)($row['label'] ?? '');

            if ($code === '' || !isset($attributeIds[$code]) || $store === '' || !isset($storeMap[$store])) {
                continue;
            }

            $attributeId = $attributeIds[$code];
            $storeId = $storeMap[$store];
            $targetAttributeIds[$attributeId] = $attributeId;
            $deduped[$attributeId . '|' . $storeId] = [$attributeId, $storeId, $label];
        }

        if (!$deduped) {
            return;
        }

        $this->syncStoreScopedLabels(
            table: 'eav_attribute_label',
            primaryKeyColumn: 'attribute_label_id',
            entityIdColumn: 'attribute_id',
            targetEntityIds: array_values($targetAttributeIds),
            dedupedLabels: $deduped,
            deleteOnEmptyLabel: true
        );
    }

    public function importAttributeOptionLabels(iterable $rows): void
    {
        $attributeIds = $this->eavInfo->fetchAllProductAttributeIds();
        if (!$attributeIds) {
            return;
        }

        $optionIdByAttributeValue = $this->fetchOptionIdMap(array_keys($attributeIds));
        $storeMap = $this->eavInfo->fetchStoreMap();

        $deduped = [];
        $targetOptionIds = [];
        foreach ($rows as $row) {
            $attributeCode = (string)($row['attribute'] ?? '');
            $optionName = (string)($row['option'] ?? '');
            $store = (string)($row['store'] ?? '');
            $label = (string)($row['label'] ?? '');

            if (
                $attributeCode === ''
                || $optionName === ''
                || $label === ''
                || !isset($optionIdByAttributeValue[$attributeCode][$optionName])
                || !isset($storeMap[$store])
            ) {
                continue;
            }

            $optionId = $optionIdByAttributeValue[$attributeCode][$optionName];
            $storeId = $storeMap[$store];
            $targetOptionIds[$optionId] = $optionId;
            $deduped[$optionId . '|' . $storeId] = [$optionId, $storeId, $label];
        }

        if (!$deduped) {
            return;
        }

        $this->syncStoreScopedLabels(
            table: 'eav_attribute_option_value',
            primaryKeyColumn: 'value_id',
            entityIdColumn: 'option_id',
            targetEntityIds: array_values($targetOptionIds),
            dedupedLabels: $deduped,
            deleteOnEmptyLabel: false
        );
    }

    /**
     * @param list<int> $targetEntityIds
     * @param array<string, array{0: int, 1: int, 2: string}> $dedupedLabels
     */
    private function syncStoreScopedLabels(
        string $table,
        string $primaryKeyColumn,
        string $entityIdColumn,
        array $targetEntityIds,
        array $dedupedLabels,
        bool $deleteOnEmptyLabel
    ): void {
        Transaction::run($this->sql, function () use (
            $table,
            $primaryKeyColumn,
            $entityIdColumn,
            $targetEntityIds,
            $dedupedLabels,
            $deleteOnEmptyLabel
        ): void {
            $existing = [];
            $idsToDelete = [];
            foreach (array_chunk($targetEntityIds, self::LABEL_BATCH_SIZE) as $chunk) {
                $select = $this->sql->select($table)
                    ->columns([$primaryKeyColumn, $entityIdColumn, 'store_id'])
                    ->where(static function (Where $where) use ($entityIdColumn, $chunk): void {
                        $where->greaterThan('store_id', 0);
                        $where->in($entityIdColumn, $chunk);
                    })
                    ->order($primaryKeyColumn . ' ASC');

                foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                    $key = (int)$row[$entityIdColumn] . '|' . (int)$row['store_id'];
                    if (isset($existing[$key])) {
                        $idsToDelete[] = (int)$row[$primaryKeyColumn];
                    } else {
                        $existing[$key] = (int)$row[$primaryKeyColumn];
                    }
                }
            }

            $rowsToUpsert = [];
            foreach ($dedupedLabels as $key => [$entityId, $storeId, $label]) {
                if ($deleteOnEmptyLabel && $label === '') {
                    if (isset($existing[$key])) {
                        $idsToDelete[] = $existing[$key];
                    }
                    continue;
                }

                $rowsToUpsert[] = [$existing[$key] ?? null, $entityId, $storeId, $label];
            }

            foreach (array_chunk($idsToDelete, self::LABEL_BATCH_SIZE) as $deleteChunk) {
                $delete = $this->sql->delete($table)
                    ->where([$primaryKeyColumn => $deleteChunk]);
                $this->sql->prepareStatementForSqlObject($delete)->execute();
            }

            $insert = InsertOnDuplicate::create(
                $table,
                [$primaryKeyColumn, $entityIdColumn, 'store_id', 'value']
            )->onDuplicate(['value']);

            foreach ($rowsToUpsert as [$primaryKeyId, $entityId, $storeId, $label]) {
                $insert = $insert
                    ->withRow($primaryKeyId, $entityId, $storeId, $label)
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param list<string> $attributeCodes
     * @return array<string, array<string, int>>
     */
    private function fetchOptionIdMap(array $attributeCodes): array
    {
        $existingOptions = $this->eavInfo->fetchAttributeOptions('catalog_product', $attributeCodes);
        $optionIdByAttributeValue = [];
        foreach ($existingOptions as $attributeCode => $optionMap) {
            foreach ($optionMap as $optionId => $optionValue) {
                if ($optionValue !== null) {
                    $optionIdByAttributeValue[$attributeCode][(string)$optionValue] = (int)$optionId;
                }
            }
        }

        return $optionIdByAttributeValue;
    }
}
