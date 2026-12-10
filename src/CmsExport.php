<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class CmsExport
{
    private readonly MigrationMapTable $pageMapTable;
    private readonly MigrationMapTable $blockMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory
    ) {
        $this->pageMapTable = CmsImport::createPageMapTable($info, $sql);
        $this->blockMapTable = CmsImport::createBlockMapTable($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter),
            $csvFactory
        );
    }

    public function exportPages(string $fileName = 'cms_page.csv'): void
    {
        $this->exportEntities(
            fileName: $fileName,
            entityTable: 'cms_page',
            storeTable: 'cms_page_store',
            idColumn: 'page_id',
            mapTable: $this->pageMapTable,
            csvColumns: [
                'key',
                'identifier',
                'stores',
                'title',
                'page_layout',
                'content_heading',
                'content',
                'meta_title',
                'meta_description',
                'is_active',
                'meta_keywords',
                'sort_order',
            ],
            dbColumns: [
                'page_id',
                'identifier',
                'title',
                'page_layout',
                'content_heading',
                'content',
                'meta_title',
                'meta_description',
                'is_active',
                'meta_keywords',
                'sort_order',
            ],
            formatRow: static fn (array $row, string $key, string $stores): array => [
                'key' => $key,
                'identifier' => (string)($row['identifier'] ?? ''),
                'stores' => $stores,
                'title' => (string)($row['title'] ?? ''),
                'page_layout' => (string)($row['page_layout'] ?? ''),
                'content_heading' => (string)($row['content_heading'] ?? ''),
                'content' => (string)($row['content'] ?? ''),
                'meta_title' => (string)($row['meta_title'] ?? ''),
                'meta_description' => (string)($row['meta_description'] ?? ''),
                'is_active' => (int)$row['is_active'],
                'meta_keywords' => (string)($row['meta_keywords'] ?? ''),
                'sort_order' => (int)$row['sort_order'],
            ]
        );
    }

    public function exportBlocks(string $fileName = 'cms_block.csv'): void
    {
        $this->exportEntities(
            fileName: $fileName,
            entityTable: 'cms_block',
            storeTable: 'cms_block_store',
            idColumn: 'block_id',
            mapTable: $this->blockMapTable,
            csvColumns: ['key', 'identifier', 'stores', 'title', 'content', 'is_active'],
            dbColumns: ['block_id', 'identifier', 'title', 'content', 'is_active'],
            formatRow: static fn (array $row, string $key, string $stores): array => [
                'key' => $key,
                'identifier' => (string)$row['identifier'],
                'stores' => $stores,
                'title' => (string)$row['title'],
                'content' => (string)($row['content'] ?? ''),
                'is_active' => (int)$row['is_active'],
            ]
        );
    }

    /**
     * @param list<string> $csvColumns
     * @param list<string> $dbColumns
     * @param callable(array<string, mixed>, string, string): array<string, mixed> $formatRow
     */
    private function exportEntities(
        string $fileName,
        string $entityTable,
        string $storeTable,
        string $idColumn,
        MigrationMapTable $mapTable,
        array $csvColumns,
        array $dbColumns,
        callable $formatRow
    ): void {
        $storeIdToCode = array_flip($this->info->fetchStoreMap());
        $storesByEntityId = $this->fetchStoreBindings($storeTable, $idColumn, $storeIdToCode);
        $writer = $this->csvFactory->createWriter($fileName, $csvColumns);

        $select = $this->sql->select(['entity' => $entityTable])
            ->columns($dbColumns)
            ->order('entity.' . $idColumn . ' ASC');

        $mapTable->joinOntoSelect($select, 'entity', 'entity_map', 'mapped_key');

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $entityId = (int)$row[$idColumn];
            $stores = $storesByEntityId[$entityId] ?? [];
            if (!$stores) {
                continue;
            }

            $key = $mapTable->formatExportedKey(
                isset($row['mapped_key']) ? (string)$row['mapped_key'] : null,
                $entityId
            );

            $writer->write($formatRow($row, $key, implode('|', $stores)));
        }
    }

    /**
     * @param array<int, int|string> $storeIdToCode
     * @return array<int, list<string>>
     */
    private function fetchStoreBindings(string $tableName, string $entityColumn, array $storeIdToCode): array
    {
        $select = $this->sql->select($tableName)
            ->columns([$entityColumn, 'store_id'])
            ->order([$entityColumn . ' ASC', 'store_id ASC']);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $entityId = (int)$row[$entityColumn];
            $storeId = (int)$row['store_id'];

            if ($storeId === 0) {
                $result[$entityId][] = '0';
            } elseif (isset($storeIdToCode[$storeId])) {
                $result[$entityId][] = (string)$storeIdToCode[$storeId];
            }
        }

        return $result;
    }
}
