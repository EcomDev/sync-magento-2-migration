<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class StoreExport
{
    public function __construct(
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory
    ) {
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        return new self(new Sql($adapter), $csvFactory);
    }

    public function exportWebsites(string $fileName = 'store_website.csv'): void
    {
        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['code', 'name', 'sort_order', 'default_group_code', 'is_default']
        );

        $select = $this->sql->select(['website' => 'store_website'])
            ->columns(['code', 'name', 'sort_order', 'is_default'])
            ->join(
                ['default_group' => 'store_group'],
                (new Predicate())
                    ->literal('default_group.group_id = website.default_group_id')
                    ->greaterThan('default_group.group_id', 0),
                ['default_group_code' => 'code'],
                Select::JOIN_LEFT
            )
            ->where(static function (Where $where): void {
                $where->greaterThan('website.website_id', 0);
            })
            ->order(['website.sort_order ASC', 'website.website_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'code' => $row['code'],
                'name' => $row['name'],
                'sort_order' => (int)$row['sort_order'],
                'default_group_code' => $row['default_group_code'] ?? '',
                'is_default' => (int)$row['is_default'],
            ]);
        }
    }

    public function exportGroups(string $fileName = 'store_group.csv'): void
    {
        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['code', 'website_code', 'name', 'root_category_id', 'default_store_code']
        );

        $select = $this->sql->select(['store_group' => 'store_group'])
            ->columns(['code', 'name', 'root_category_id'])
            ->join(
                ['website' => 'store_website'],
                'website.website_id = store_group.website_id',
                ['website_code' => 'code']
            )
            ->join(
                ['default_store' => 'store'],
                (new Predicate())
                    ->literal('default_store.store_id = store_group.default_store_id')
                    ->greaterThan('default_store.store_id', 0),
                ['default_store_code' => 'code'],
                Select::JOIN_LEFT
            )
            ->where(static function (Where $where): void {
                $where->greaterThan('store_group.group_id', 0);
                $where->greaterThan('store_group.website_id', 0);
                $where->isNotNull('store_group.code');
                $where->notEqualTo('store_group.code', '');
            })
            ->order('store_group.group_id ASC');

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'code' => $row['code'],
                'website_code' => $row['website_code'],
                'name' => $row['name'],
                'root_category_id' => (int)$row['root_category_id'],
                'default_store_code' => $row['default_store_code'] ?? '',
            ]);
        }
    }

    public function exportStores(string $fileName = 'store.csv'): void
    {
        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['code', 'website_code', 'group_code', 'name', 'sort_order', 'is_active']
        );

        $select = $this->sql->select(['store' => 'store'])
            ->columns(['code', 'name', 'sort_order', 'is_active'])
            ->join(
                ['website' => 'store_website'],
                'website.website_id = store.website_id',
                ['website_code' => 'code']
            )
            ->join(
                ['store_group' => 'store_group'],
                'store_group.group_id = store.group_id',
                ['group_code' => 'code']
            )
            ->where(static function (Where $where): void {
                $where->greaterThan('store.store_id', 0);
                $where->greaterThan('store.website_id', 0);
                $where->greaterThan('store.group_id', 0);
                $where->isNotNull('store_group.code');
                $where->notEqualTo('store_group.code', '');
            })
            ->order(['store.sort_order ASC', 'store.store_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'code' => $row['code'],
                'website_code' => $row['website_code'],
                'group_code' => $row['group_code'],
                'name' => $row['name'],
                'sort_order' => (int)$row['sort_order'],
                'is_active' => (int)$row['is_active'],
            ]);
        }
    }
}
