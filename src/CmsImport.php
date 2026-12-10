<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class CmsImport
{
    public const string CMS_PAGE_MAP_TABLE = 'cms_page_migration_map';
    public const string CMS_BLOCK_MAP_TABLE = 'cms_block_migration_map';

    private const int DEFAULT_ROOT_CATEGORY_ID = 2;
    private const int BATCH_SIZE = 2000;
    private const string CATEGORY_ID_PLACEHOLDER_PREFIX = '%category_id:';
    private const string CATEGORY_ID_PLACEHOLDER_PATTERN = '/%category_id:([a-zA-Z0-9_-]+)%/';

    private readonly TableResolverFactory $resolverFactory;
    private readonly CatalogLookup $lookup;
    private readonly MigrationMapTable $pageMapTable;
    private readonly MigrationMapTable $blockMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        ?TableResolverFactory $resolverFactory = null,
        ?CatalogLookup $lookup = null
    ) {
        $this->resolverFactory = $resolverFactory ?? new TableResolverFactory($sql);
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
        $this->pageMapTable = self::createPageMapTable($info, $sql);
        $this->blockMapTable = self::createBlockMapTable($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $info = MagentoEavInfo::createFromAdapter($adapter);
        $sql = new Sql($adapter);
        return new self($info, $sql, new TableResolverFactory($sql), new CatalogLookup($info, $sql));
    }

    public static function createPageMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            info: $info,
            sql: $sql,
            mapTable: self::CMS_PAGE_MAP_TABLE,
            entityTable: 'cms_page',
            entityIdColumn: MigrationMapTable::smallIntColumn('page_id'),
            keyColumn: 'page_key',
            fallbackPrefix: 'page_',
            uniqueKeyName: 'UNQ_CMS_PAGE_MAP_KEY',
            foreignKeyName: 'FK_CMS_PAGE_MAP_PAGE_ID'
        );
    }

    public static function createBlockMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            info: $info,
            sql: $sql,
            mapTable: self::CMS_BLOCK_MAP_TABLE,
            entityTable: 'cms_block',
            entityIdColumn: MigrationMapTable::smallIntColumn('block_id'),
            keyColumn: 'block_key',
            fallbackPrefix: 'block_',
            uniqueKeyName: 'UNQ_CMS_BLOCK_MAP_KEY',
            foreignKeyName: 'FK_CMS_BLOCK_MAP_BLOCK_ID'
        );
    }

    /**
     * @param iterable<array<string, mixed>> $blocks
     * @param iterable<array<string, mixed>> $pages
     */
    public function importCms(iterable $blocks, iterable $pages): void
    {
        $this->importBlocks($blocks);
        $this->importPages($pages);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importPages(iterable $rows): void
    {
        $this->importEntities(
            rows: $rows,
            entityTable: 'cms_page',
            storeTable: 'cms_page_store',
            idColumn: 'page_id',
            keyColumn: 'page_key',
            mapTable: $this->pageMapTable,
            valueColumns: [
                'title',
                'page_layout',
                'meta_keywords',
                'meta_description',
                'identifier',
                'content_heading',
                'content',
                'is_active',
                'sort_order',
                'meta_title',
            ],
            extractValues: static fn (array $row, string $identifier, string $content): array => [
                'title' => (string)($row['title'] ?? ''),
                'page_layout' => isset($row['page_layout']) && $row['page_layout'] !== ''
                    ? (string)$row['page_layout']
                    : '1column',
                'meta_keywords' => isset($row['meta_keywords']) && $row['meta_keywords'] !== ''
                    ? (string)$row['meta_keywords']
                    : null,
                'meta_description' => isset($row['meta_description']) && $row['meta_description'] !== ''
                    ? (string)$row['meta_description']
                    : null,
                'identifier' => $identifier,
                'content_heading' => isset($row['content_heading']) && $row['content_heading'] !== ''
                    ? (string)$row['content_heading']
                    : null,
                'content' => $content,
                'is_active' => isset($row['is_active']) && $row['is_active'] !== '' ? (int)$row['is_active'] : 1,
                'sort_order' => isset($row['sort_order']) && $row['sort_order'] !== '' ? (int)$row['sort_order'] : 0,
                'meta_title' => isset($row['meta_title']) && $row['meta_title'] !== ''
                    ? (string)$row['meta_title']
                    : null,
            ]
        );
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importBlocks(iterable $rows): void
    {
        $this->importEntities(
            rows: $rows,
            entityTable: 'cms_block',
            storeTable: 'cms_block_store',
            idColumn: 'block_id',
            keyColumn: 'block_key',
            mapTable: $this->blockMapTable,
            valueColumns: ['title', 'identifier', 'content', 'is_active'],
            extractValues: static fn (array $row, string $identifier, string $content): array => [
                'title' => (string)($row['title'] ?? ''),
                'identifier' => $identifier,
                'content' => $content,
                'is_active' => isset($row['is_active']) && $row['is_active'] !== '' ? (int)$row['is_active'] : 1,
            ]
        );
    }

    public function ensurePageMapTableExists(): string
    {
        return $this->pageMapTable->ensureExists();
    }

    public function ensureBlockMapTableExists(): string
    {
        return $this->blockMapTable->ensureExists();
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @param list<string> $valueColumns
     * @param callable(array<string, mixed>, string, string): array<string, mixed> $extractValues
     */
    private function importEntities(
        iterable $rows,
        string $entityTable,
        string $storeTable,
        string $idColumn,
        string $keyColumn,
        MigrationMapTable $mapTable,
        array $valueColumns,
        callable $extractValues
    ): void {
        $storeMap = $this->info->fetchStoreMap();
        $categoryMap = $this->lookup->fetchCategoryForeignIdMap();

        $pendingEntities = [];
        foreach ($rows as $row) {
            $identifier = (string)($row['identifier'] ?? '');
            if ($identifier === '') {
                continue;
            }

            $storeIds = $this->parseStoreIds((string)($row['stores'] ?? ''), $storeMap);
            if (!$storeIds) {
                continue;
            }

            $rawKey = (string)($row['key'] ?? '');
            $entityKey = $rawKey !== '' ? $rawKey : ($identifier . '|' . implode(',', $storeIds));
            $normalizedKey = strtolower($entityKey);
            $content = $this->resolveCategoryPlaceholders((string)($row['content'] ?? ''), $categoryMap);

            $pendingEntities[$normalizedKey] = [
                'key' => $entityKey,
                'identifier' => $identifier,
                'store_ids' => $storeIds,
                'values' => $extractValues($row, $identifier, $content),
            ];
        }

        if (!$pendingEntities) {
            return;
        }

        $mapTable->ensureExists();
        $existingNative = $this->fetchExistingNativeEntities($entityTable, $storeTable, $idColumn);

        $entityResolver = $this->resolverFactory
            ->createSingleValueResolver($mapTable->getMapTable(), $keyColumn, $idColumn)
            ->withCaseInsensitiveKeys()
            ->withNativeFallback(
                static function (array $missingKeys) use ($pendingEntities, $existingNative, $mapTable): array {
                    $matched = [];
                    foreach ($missingKeys as $normalizedKey) {
                        $entity = $pendingEntities[$normalizedKey] ?? null;
                        if ($entity === null) {
                            continue;
                        }

                        $fallbackId = $mapTable->extractFallbackId($entity['key']);
                        if ($fallbackId !== null && isset($existingNative['by_id'][$fallbackId])) {
                            $matched[$normalizedKey] = $fallbackId;
                            continue;
                        }

                        $signature = strtolower($entity['identifier']) . '|' . implode(',', $entity['store_ids']);
                        if (isset($existingNative['by_signature'][$signature])) {
                            $matched[$normalizedKey] = $existingNative['by_signature'][$signature];
                        }
                    }

                    return $matched;
                }
            )
            ->withAutoIncrementTable($entityTable, [
                'title' => '',
                'identifier' => '__migration_reserve__',
            ]);

        $entityIdentifiers = [];
        foreach ($pendingEntities as $normalizedKey => $entity) {
            $entityIdentifiers[$normalizedKey] = $entityResolver->unresolved($entity['key']);
        }

        $resolvedIds = [];
        foreach ($entityIdentifiers as $normalizedKey => $identifier) {
            $resolvedIds[$normalizedKey] = $entityResolver->resolve($identifier);
        }

        Transaction::run($this->sql, function () use (
            $entityTable,
            $storeTable,
            $idColumn,
            $keyColumn,
            $mapTable,
            $valueColumns,
            $pendingEntities,
            $resolvedIds
        ): void {
            $entityInsert = InsertOnDuplicate::create($entityTable, array_merge([$idColumn], $valueColumns))
                ->onDuplicate($valueColumns);
            $mapInsert = InsertOnDuplicate::create($mapTable->getMapTable(), [$idColumn, $keyColumn])
                ->onDuplicate([$keyColumn]);

            $importedIds = [];
            $storeBindings = [];

            foreach ($pendingEntities as $normalizedKey => $entity) {
                $entityId = $resolvedIds[$normalizedKey];
                $importedIds[$entityId] = $entityId;

                $rowValues = [$entityId];
                foreach ($valueColumns as $column) {
                    $rowValues[] = $entity['values'][$column];
                }

                $entityInsert = $entityInsert
                    ->withRow(...$rowValues)
                    ->flushIfLimitReached($this->sql);

                $mapInsert = $mapInsert
                    ->withRow($entityId, $entity['key'])
                    ->flushIfLimitReached($this->sql);

                foreach ($entity['store_ids'] as $storeId) {
                    $storeBindings[] = [$entityId, $storeId];
                }
            }

            $entityInsert->executeIfNotEmpty($this->sql);
            $mapInsert->executeIfNotEmpty($this->sql);

            foreach (array_chunk(array_values($importedIds), self::BATCH_SIZE) as $entityIdChunk) {
                $delete = $this->sql->delete($storeTable)
                    ->where([$idColumn => $entityIdChunk]);
                $this->sql->prepareStatementForSqlObject($delete)->execute();
            }

            $storeInsert = InsertOnDuplicate::create($storeTable, [$idColumn, 'store_id'])
                ->onDuplicate(['store_id']);
            foreach ($storeBindings as [$entityId, $storeId]) {
                $storeInsert = $storeInsert
                    ->withRow($entityId, $storeId)
                    ->flushIfLimitReached($this->sql);
            }
            $storeInsert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param array<string, int> $storeMap
     * @return list<int>
     */
    private function parseStoreIds(string $rawStores, array $storeMap): array
    {
        if ($rawStores === '') {
            return [0];
        }

        $tokens = preg_split('/[|,]/', $rawStores);
        if (!is_array($tokens)) {
            return [];
        }

        $storeIds = [];
        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }

            if ($token === '0' || $token === 'admin') {
                $storeIds[0] = 0;
            } elseif (isset($storeMap[$token])) {
                $storeId = $storeMap[$token];
                $storeIds[$storeId] = $storeId;
            }
        }

        ksort($storeIds);
        return array_values($storeIds);
    }

    /**
     * @param array<string, int> $categoryMap
     */
    private function resolveCategoryPlaceholders(string $content, array $categoryMap): string
    {
        if (!str_contains($content, self::CATEGORY_ID_PLACEHOLDER_PREFIX)) {
            return $content;
        }

        return (string)preg_replace_callback(
            self::CATEGORY_ID_PLACEHOLDER_PATTERN,
            static fn (array $matches): string => (string)($categoryMap[$matches[1]] ?? self::DEFAULT_ROOT_CATEGORY_ID),
            $content
        );
    }

    /**
     * @return array{by_id: array<int, true>, by_signature: array<string, int>}
     */
    private function fetchExistingNativeEntities(
        string $entityTable,
        string $storeTable,
        string $idColumn
    ): array {
        $select = $this->sql->select(['entity' => $entityTable])
            ->columns([$idColumn, 'identifier'])
            ->order('entity.' . $idColumn . ' ASC');

        $identifiersById = [];
        $byId = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $entityId = (int)$row[$idColumn];
            $byId[$entityId] = true;
            $identifiersById[$entityId] = strtolower((string)($row['identifier'] ?? ''));
        }

        $storesByEntityId = [];
        $storeSelect = $this->sql->select($storeTable)
            ->columns([$idColumn, 'store_id'])
            ->order([$idColumn . ' ASC', 'store_id ASC']);
        foreach ($this->sql->prepareStatementForSqlObject($storeSelect)->execute() as $row) {
            $storesByEntityId[(int)$row[$idColumn]][] = (int)$row['store_id'];
        }

        $bySignature = [];
        foreach ($identifiersById as $entityId => $identifier) {
            $storeIds = $storesByEntityId[$entityId] ?? [];
            $signature = $identifier . '|' . implode(',', $storeIds);
            $bySignature[$signature] ??= $entityId;
        }

        return ['by_id' => $byId, 'by_signature' => $bySignature];
    }
}
