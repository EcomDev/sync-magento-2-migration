<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class CatalogLookup
{
    private const string CATEGORY_MAP_TABLE = 'catalog_category_migration_m1_category_map';

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql
    ) {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter)
        );
    }

    /**
     * @return array<string, int>
     */
    public function fetchCombinedWebsiteMap(): array
    {
        return $this->info->fetchDirectWebsiteMap()
            + $this->info->fetchWebsiteMap($this->info->fetchStoreMap());
    }

    /**
     * @return array<string, int>
     */
    public function fetchCategoryForeignIdMap(): array
    {
        if (!$this->info->hasTable(self::CATEGORY_MAP_TABLE)) {
            return [];
        }

        $select = $this->sql->select(self::CATEGORY_MAP_TABLE)
            ->columns(['foreign_id', 'entity_id']);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(string)$row['foreign_id']] = (int)$row['entity_id'];
        }

        return $map;
    }

    /**
     * @return array<string, int>
     */
    public function fetchTaxClassMap(?string $classType = null): array
    {
        $select = $this->sql->select('tax_class')
            ->columns(['class_id', 'class_name', 'class_type']);

        if ($classType !== null) {
            $select->where(['class_type' => strtoupper($classType)]);
        }

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $className = strtolower((string)$row['class_name']);
            $key = $classType !== null
                ? $className
                : $className . '|' . strtoupper((string)$row['class_type']);
            $map[$key] = (int)$row['class_id'];
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    public function fetchTaxClassNameById(string $classType): array
    {
        $select = $this->sql->select('tax_class')
            ->columns(['class_id', 'class_name'])
            ->where(['class_type' => strtoupper($classType)]);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(int)$row['class_id']] = (string)$row['class_name'];
        }

        return $map;
    }

    /**
     * @return array<string, int>
     */
    public function fetchCustomerGroupMap(bool $includeNotLoggedIn = true): array
    {
        $select = $this->sql->select('customer_group')
            ->columns(['customer_group_id', 'customer_group_code']);

        if (!$includeNotLoggedIn) {
            $select->where(static function (Where $where): void {
                $where->greaterThan('customer_group_id', 0);
            });
        }

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[strtolower((string)$row['customer_group_code'])] = (int)$row['customer_group_id'];
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    public function fetchCustomerGroupCodeById(bool $includeNotLoggedIn = false): array
    {
        $select = $this->sql->select('customer_group')
            ->columns(['customer_group_id', 'customer_group_code']);

        if (!$includeNotLoggedIn) {
            $select->where(static function (Where $where): void {
                $where->greaterThan('customer_group_id', 0);
            });
        }

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(int)$row['customer_group_id']] = (string)$row['customer_group_code'];
        }

        return $map;
    }

    public function fetchZeroCustomerGroupCode(): ?string
    {
        $select = $this->sql->select('customer_group')
            ->columns(['customer_group_code'])
            ->where(['customer_group_id' => 0]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        if (!is_array($row)) {
            return null;
        }

        return (string)$row['customer_group_code'];
    }
}
