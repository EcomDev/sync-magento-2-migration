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
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Constraint\PrimaryKey;
use Laminas\Db\Sql\Ddl\CreateTable;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class StoreImport
{
    /** @var list<string>  */
    private const array DEFAULT_SEQUENCE_ENTITY_TYPES = ['order', 'invoice', 'creditmemo', 'shipment'];
    private const int DEFAULT_MSI_STOCK_ID = 1;

    private readonly CatalogLookup $lookup;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        ?CatalogLookup $lookup = null
    ) {
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter)
        );
    }

    public function importStores(iterable $websites, iterable $groups, iterable $stores): void
    {
        $websiteRows = $this->indexRowsByCode($websites);
        $groupRows = $this->indexRowsByCode($groups, $this->fetchZeroGroupCodes());
        $storeRows = $this->indexRowsByCode($stores);

        if (!$websiteRows && !$groupRows && !$storeRows) {
            return;
        }

        $firstGroupByWebsite = $this->indexFirstChildByParent($groupRows, 'website_code');
        $firstStoreByGroup = $this->indexFirstChildByParent($storeRows, 'group_code');

        $importedStoreIds = Transaction::run($this->sql, function () use (
            $websiteRows,
            $groupRows,
            $storeRows,
            $firstGroupByWebsite,
            $firstStoreByGroup
        ): array {
            $this->upsertWebsites($websiteRows);
            $websiteMap = $this->info->fetchDirectWebsiteMap();
            $this->assignDefaultMsiSalesChannels(array_keys($websiteRows), $websiteMap);

            $this->upsertGroups($groupRows, $websiteMap);
            $groupMap = $this->info->fetchGroupMap();

            $this->upsertStores($storeRows, $websiteMap, $groupMap);
            $storeMap = $this->info->fetchStoreMap();

            $importedStoreIds = [];
            foreach (array_keys($storeRows) as $storeCode) {
                if (isset($storeMap[$storeCode]) && $storeMap[$storeCode] > 0) {
                    $importedStoreIds[] = $storeMap[$storeCode];
                }
            }

            $this->linkGroupDefaultStores($groupRows, $firstStoreByGroup, $storeMap);
            $this->linkWebsiteDefaultGroups($websiteRows, $firstGroupByWebsite, $groupMap);

            return $importedStoreIds;
        });

        $this->provisionSalesSequences($importedStoreIds);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @param array<string, true> $excludedCodes
     * @return array<string, array<string, mixed>>
     */
    private function indexRowsByCode(iterable $rows, array $excludedCodes = []): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $code = (string)($row['code'] ?? '');
            if ($code === '' || $code === 'admin' || isset($excludedCodes[$code])) {
                continue;
            }
            $indexed[$code] = $row;
        }
        return $indexed;
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function indexFirstChildByParent(array $rows, string $parentColumn): array
    {
        $firstByParent = [];
        foreach ($rows as $code => $row) {
            $parentCode = (string)($row[$parentColumn] ?? '');
            if ($parentCode !== '' && !isset($firstByParent[$parentCode])) {
                $firstByParent[$parentCode] = $code;
            }
        }
        return $firstByParent;
    }

    /**
     * @param array<string, array<string, mixed>> $websiteRows
     */
    private function upsertWebsites(array $websiteRows): void
    {
        if (!$websiteRows) {
            return;
        }

        $existingWebsites = $this->fetchNonZeroRowsByCode('store_website', 'website_id');
        $defaultWebsiteCode = $this->resolveDefaultWebsiteCode($websiteRows, $existingWebsites);

        $rows = [];
        foreach ($websiteRows as $code => $row) {
            $rows[] = [
                $code,
                (string)($row['name'] ?? $code),
                (int)($row['sort_order'] ?? 0),
                (int)($existingWebsites[$code]['default_group_id'] ?? 0),
                $code === $defaultWebsiteCode ? 1 : 0,
            ];
        }

        $this->upsertRows(
            'store_website',
            ['code', 'name', 'sort_order', 'default_group_id', 'is_default'],
            ['name', 'sort_order', 'is_default'],
            $rows
        );

        if ($defaultWebsiteCode !== null) {
            $this->resetOtherDefaultWebsites($defaultWebsiteCode);
        }
    }

    private function resetOtherDefaultWebsites(string $defaultWebsiteCode): void
    {
        $resetOthers = $this->sql->update('store_website')
            ->set(['is_default' => 0])
            ->where(static function (Where $where) use ($defaultWebsiteCode): void {
                $where->greaterThan('website_id', 0);
                $where->notEqualTo('code', $defaultWebsiteCode);
            });
        $this->sql->prepareStatementForSqlObject($resetOthers)->execute();
    }

    /**
     * @param array<string, array<string, mixed>> $groupRows
     * @param array<string, int> $websiteMap
     */
    private function upsertGroups(array $groupRows, array $websiteMap): void
    {
        if (!$groupRows) {
            return;
        }

        $categoryMap = $this->lookup->fetchCategoryForeignIdMap();
        $existingGroups = $this->fetchNonZeroRowsByCode('store_group', 'group_id');

        $rows = [];
        foreach ($groupRows as $code => $row) {
            $websiteCode = (string)($row['website_code'] ?? '');
            if (!isset($websiteMap[$websiteCode])) {
                continue;
            }

            $rows[] = [
                $code,
                $websiteMap[$websiteCode],
                (string)($row['name'] ?? $code),
                $this->resolveRootCategoryId((string)($row['root_category_id'] ?? ''), $categoryMap),
                (int)($existingGroups[$code]['default_store_id'] ?? 0),
            ];
        }

        $this->upsertRows(
            'store_group',
            ['code', 'website_id', 'name', 'root_category_id', 'default_store_id'],
            ['website_id', 'name', 'root_category_id'],
            $rows
        );
    }

    /**
     * @param array<string, array<string, mixed>> $storeRows
     * @param array<string, int> $websiteMap
     * @param array<string, int> $groupMap
     */
    private function upsertStores(array $storeRows, array $websiteMap, array $groupMap): void
    {
        if (!$storeRows) {
            return;
        }

        $rows = [];
        foreach ($storeRows as $code => $row) {
            $websiteCode = (string)($row['website_code'] ?? '');
            $groupCode = (string)($row['group_code'] ?? '');
            if (!isset($websiteMap[$websiteCode]) || !isset($groupMap[$groupCode])) {
                continue;
            }

            $isActive = isset($row['is_active']) && $row['is_active'] !== ''
                ? (int)$row['is_active']
                : 1;

            $rows[] = [
                $code,
                $websiteMap[$websiteCode],
                $groupMap[$groupCode],
                (string)($row['name'] ?? $code),
                (int)($row['sort_order'] ?? 0),
                $isActive,
            ];
        }

        $this->upsertRows(
            'store',
            ['code', 'website_id', 'group_id', 'name', 'sort_order', 'is_active'],
            ['website_id', 'group_id', 'name', 'sort_order', 'is_active'],
            $rows
        );
    }

    /**
     * @param array<string, array<string, mixed>> $groupRows
     * @param array<string, string> $firstStoreByGroup
     * @param array<string, int> $storeMap
     */
    private function linkGroupDefaultStores(
        array $groupRows,
        array $firstStoreByGroup,
        array $storeMap
    ): void {
        $this->linkDefaultForeignKeys(
            'store_group',
            'group_id',
            'default_store_id',
            'default_store_code',
            $groupRows,
            $firstStoreByGroup,
            $storeMap
        );
    }

    /**
     * @param array<string, array<string, mixed>> $websiteRows
     * @param array<string, string> $firstGroupByWebsite
     * @param array<string, int> $groupMap
     */
    private function linkWebsiteDefaultGroups(
        array $websiteRows,
        array $firstGroupByWebsite,
        array $groupMap
    ): void {
        $this->linkDefaultForeignKeys(
            'store_website',
            'website_id',
            'default_group_id',
            'default_group_code',
            $websiteRows,
            $firstGroupByWebsite,
            $groupMap
        );
    }

    /**
     * @param array<string, array<string, mixed>> $inputRows
     * @param array<string, string> $fallbackByCode
     * @param array<string, int> $targetIdMap
     */
    private function linkDefaultForeignKeys(
        string $table,
        string $idColumn,
        string $targetColumn,
        string $inputCodeField,
        array $inputRows,
        array $fallbackByCode,
        array $targetIdMap
    ): void {
        if (!$inputRows) {
            return;
        }

        $currentRows = $this->fetchNonZeroRowsByCode($table, $idColumn);
        foreach ($inputRows as $code => $row) {
            if (!isset($currentRows[$code])) {
                continue;
            }

            $targetId = $this->resolveDefaultTargetId(
                $row,
                $inputCodeField,
                $fallbackByCode[$code] ?? '',
                $targetIdMap
            );
            if ($targetId === null || (int)$currentRows[$code][$targetColumn] === $targetId) {
                continue;
            }

            $update = $this->sql->update($table)
                ->set([$targetColumn => $targetId])
                ->where([$idColumn => (int)$currentRows[$code][$idColumn]]);
            $this->sql->prepareStatementForSqlObject($update)->execute();
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int> $targetIdMap
     */
    private function resolveDefaultTargetId(
        array $row,
        string $codeField,
        string $fallbackCode,
        array $targetIdMap
    ): ?int {
        $targetCode = (string)($row[$codeField] ?? '');
        if ($targetCode === '') {
            $targetCode = $fallbackCode;
        }

        if ($targetCode === '' || !isset($targetIdMap[$targetCode])) {
            return null;
        }

        return $targetIdMap[$targetCode];
    }

    /**
     * @param list<string> $columns
     * @param list<string> $updateColumns
     * @param iterable<list<mixed>> $rows
     */
    private function upsertRows(
        string $table,
        array $columns,
        array $updateColumns,
        iterable $rows
    ): void {
        $insert = InsertOnDuplicate::create($table, $columns)
            ->onDuplicate($updateColumns);

        foreach ($rows as $row) {
            $insert = $insert
                ->withRow(...$row)
                ->flushIfLimitReached($this->sql);
        }

        $insert->executeIfNotEmpty($this->sql);
    }

    /**
     * @return array<string, true>
     */
    private function fetchZeroGroupCodes(): array
    {
        $select = $this->sql->select('store_group')
            ->columns(['code'])
            ->where(['group_id' => 0]);

        $codes = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            if (!empty($row['code'])) {
                $codes[(string)$row['code']] = true;
            }
        }
        return $codes;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fetchNonZeroRowsByCode(string $table, string $idColumn): array
    {
        $select = $this->sql->select($table)
            ->where(static function (Where $where) use ($idColumn): void {
                $where->greaterThan($idColumn, 0);
            });

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(string)$row['code']] = $row;
        }
        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $websiteRows
     * @param array<string, array<string, mixed>> $existingWebsites
     */
    private function resolveDefaultWebsiteCode(array $websiteRows, array $existingWebsites): ?string
    {
        foreach ($websiteRows as $code => $row) {
            if ((int)($row['is_default'] ?? 0) === 1) {
                return $code;
            }
        }

        foreach ($existingWebsites as $code => $existing) {
            if ((int)($existing['is_default'] ?? 0) === 1) {
                $explicitlyCleared = isset($websiteRows[$code]['is_default'])
                    && $websiteRows[$code]['is_default'] !== ''
                    && (int)$websiteRows[$code]['is_default'] === 0;

                if (!$explicitlyCleared) {
                    return $code;
                }
            }
        }

        return array_key_first($websiteRows);
    }

    /**
     * @param list<string> $websiteCodes
     * @param array<string, int> $websiteMap
     */
    private function assignDefaultMsiSalesChannels(array $websiteCodes, array $websiteMap): void
    {
        if (
            !$websiteCodes
            || !$this->info->hasTable('inventory_stock_sales_channel')
            || !$this->info->hasTable('inventory_stock')
        ) {
            return;
        }

        $defaultStockSelect = $this->sql->select('inventory_stock')
            ->columns(['stock_id'])
            ->where(['stock_id' => self::DEFAULT_MSI_STOCK_ID]);
        if (!iterator_to_array($this->sql->prepareStatementForSqlObject($defaultStockSelect)->execute())) {
            return;
        }

        $existingSelect = $this->sql->select('inventory_stock_sales_channel')
            ->columns(['code'])
            ->where(['type' => 'website']);
        $existingChannels = [];
        foreach ($this->sql->prepareStatementForSqlObject($existingSelect)->execute() as $row) {
            $existingChannels[(string)$row['code']] = true;
        }

        $rows = [];
        foreach ($websiteCodes as $code) {
            if (!isset($websiteMap[$code]) || isset($existingChannels[$code])) {
                continue;
            }
            $rows[] = ['website', $code, self::DEFAULT_MSI_STOCK_ID];
        }

        if ($rows) {
            $this->upsertRows(
                'inventory_stock_sales_channel',
                ['type', 'code', 'stock_id'],
                ['type'],
                $rows
            );
        }
    }

    /**
     * @param list<int> $storeIds
     */
    private function provisionSalesSequences(array $storeIds): void
    {
        if (
            !$storeIds
            || !$this->info->hasTable('sales_sequence_meta')
            || !$this->info->hasTable('sales_sequence_profile')
        ) {
            return;
        }

        $storeIds = array_values(array_unique($storeIds));
        $entityTypes = $this->fetchSequenceEntityTypes();
        $existingMeta = $this->fetchExistingSequenceMeta($storeIds);

        $createdTables = false;

        foreach ($storeIds as $storeId) {
            foreach ($entityTypes as $entityType) {
                $key = $entityType . '|' . $storeId;
                $tableName = sprintf('sequence_%s_%d', $entityType, $storeId);
                if (!$this->info->hasTable($tableName)) {
                    $sequenceTable = new CreateTable($tableName);
                    $sequenceTable
                        ->addColumn(new Integer('sequence_value', false, null, ['unsigned' => true, 'identity' => true]))
                        ->addConstraint(new PrimaryKey('sequence_value'));

                    $this->sql->getAdapter()->getDriver()->createStatement(
                        $this->sql->buildSqlString($sequenceTable)
                    )->execute();
                    $createdTables = true;
                }

                if (isset($existingMeta[$key])) {
                    continue;
                }

                $metaInsert = $this->sql->insert('sales_sequence_meta')->values([
                    'entity_type' => $entityType,
                    'store_id' => $storeId,
                    'sequence_table' => $tableName,
                ]);
                $metaId = (int)$this->sql->prepareStatementForSqlObject($metaInsert)
                    ->execute()
                    ->getGeneratedValue();

                $profileInsert = $this->sql->insert('sales_sequence_profile')->values([
                    'meta_id' => $metaId,
                    'prefix' => null,
                    'suffix' => null,
                    'start_value' => 1,
                    'step' => 1,
                    'max_value' => 4294967295,
                    'warning_value' => 4294966295,
                    'is_active' => 1,
                ]);
                $this->sql->prepareStatementForSqlObject($profileInsert)->execute();
            }
        }

        if ($createdTables) {
            $this->info->resetTableCache();
        }
    }

    /**
     * @return list<string>
     */
    private function fetchSequenceEntityTypes(): array
    {
        $select = $this->sql->select('sales_sequence_meta')
            ->quantifier(Select::QUANTIFIER_DISTINCT)
            ->columns(['entity_type']);

        $types = self::DEFAULT_SEQUENCE_ENTITY_TYPES;
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $type = (string)$row['entity_type'];
            if ($type !== '' && !in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * @param list<int> $storeIds
     * @return array<string, true>
     */
    private function fetchExistingSequenceMeta(array $storeIds): array
    {
        $select = $this->sql->select('sales_sequence_meta')
            ->columns(['entity_type', 'store_id'])
            ->where(['store_id' => $storeIds]);

        $existing = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $existing[(string)$row['entity_type'] . '|' . (int)$row['store_id']] = true;
        }

        return $existing;
    }

    /**
     * @param array<string, int> $categoryMap
     */
    private function resolveRootCategoryId(string $rawRootCategoryId, array $categoryMap): int
    {
        if ($rawRootCategoryId === '') {
            return 2;
        }

        if (isset($categoryMap[$rawRootCategoryId])) {
            return $categoryMap[$rawRootCategoryId];
        }

        if (ctype_digit($rawRootCategoryId) && (int)$rawRootCategoryId > 0) {
            return (int)$rawRootCategoryId;
        }

        return 2;
    }
}
