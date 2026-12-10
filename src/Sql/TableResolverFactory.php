<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;


use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class TableResolverFactory
{
    public function __construct(private readonly Sql $sql)
    {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        return new self(new Sql($adapter));
    }

    public function createSingleValueResolver(string $tableName, string $searchField, string $targetField): SingleTableResolver
    {
        return new SingleTableResolver($this->sql, $tableName, $searchField, $targetField);
    }

    public function createCombinedValueResolver(
        string $tableName,
        string $targetField,
        string $searchField,
        string $foreignField,
        IdResolver $foreignResolver
    ): CombinedTableResolver {
        return new CombinedTableResolver(
            $this->sql,
            $tableName,
            $searchField,
            $targetField,
            $foreignField,
            $foreignResolver
        );
    }

    /**
     * @param array<string, IdResolver> $columnResolvers
     */
    public function createMultiSourceResolver(
        string $tableName,
        string $targetField,
        array $columnResolvers
    ): MultiSourceResolver {
        return new MultiSourceResolver(
            $this->sql,
            $tableName,
            $targetField,
            $columnResolvers
        );
    }
}
