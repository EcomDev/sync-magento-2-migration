<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use EcomDev\MagentoMigration\MagentoEavInfo;
use Laminas\Db\Sql\Ddl\Column\BigInteger;
use Laminas\Db\Sql\Ddl\Column\ColumnInterface;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Column\Varchar;
use Laminas\Db\Sql\Ddl\Constraint\ForeignKey;
use Laminas\Db\Sql\Ddl\Constraint\PrimaryKey;
use Laminas\Db\Sql\Ddl\Constraint\UniqueKey;
use Laminas\Db\Sql\Ddl\CreateTable;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;

class MigrationMapTable
{
    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly string $mapTable,
        private readonly string $entityTable,
        private readonly ColumnInterface $entityIdColumn,
        private readonly string $keyColumn,
        private readonly string $fallbackPrefix,
        private readonly string $uniqueKeyName,
        private readonly string $foreignKeyName,
        private readonly ?ColumnInterface $parentIdColumn = null
    ) {
    }

    public static function unsignedIntColumn(string $name): Integer
    {
        return new Integer($name, false, null, ['length' => 10, 'unsigned' => true]);
    }

    public static function unsignedBigIntColumn(string $name): BigInteger
    {
        return new BigInteger($name, false, null, ['unsigned' => true]);
    }

    public static function smallIntColumn(string $name): SmallInteger
    {
        return new SmallInteger($name, false, null, ['length' => 6]);
    }

    public function getMapTable(): string
    {
        return $this->mapTable;
    }

    public function ensureExists(): string
    {
        if (!$this->info->hasTable($this->mapTable)) {
            $entityIdColumnName = (string)$this->entityIdColumn->getName();

            $table = new CreateTable($this->mapTable);
            $table->addColumn($this->entityIdColumn);

            $uniqueColumns = [$this->keyColumn];
            if ($this->parentIdColumn !== null) {
                $table->addColumn($this->parentIdColumn);
                $uniqueColumns = [(string)$this->parentIdColumn->getName(), $this->keyColumn];
            }

            $table
                ->addColumn(new Varchar($this->keyColumn, 255, false))
                ->addConstraint(new PrimaryKey($entityIdColumnName))
                ->addConstraint(new UniqueKey($uniqueColumns, $this->uniqueKeyName))
                ->addConstraint(new ForeignKey(
                    $this->foreignKeyName,
                    $entityIdColumnName,
                    $this->entityTable,
                    $entityIdColumnName,
                    'CASCADE'
                ));

            $this->sql->getAdapter()->getDriver()->createStatement(
                $this->sql->buildSqlString($table)
            )->execute();
            $this->info->resetTableCache();
        }

        return $this->mapTable;
    }

    public function joinOntoSelect(
        Select $select,
        string $entityAlias,
        string $mapAlias,
        string $mappedKeyAlias
    ): void {
        if (!$this->info->hasTable($this->mapTable)) {
            return;
        }

        $entityIdColumnName = (string)$this->entityIdColumn->getName();
        $select->join(
            [$mapAlias => $this->mapTable],
            sprintf('%s.%s = %s.%s', $mapAlias, $entityIdColumnName, $entityAlias, $entityIdColumnName),
            [$mappedKeyAlias => $this->keyColumn],
            Select::JOIN_LEFT
        );
    }

    public function formatExportedKey(?string $mappedKey, int $entityId): string
    {
        if ($mappedKey !== null && $mappedKey !== '') {
            return $mappedKey;
        }

        return $this->fallbackPrefix . $entityId;
    }

    public function extractFallbackId(string $key): ?int
    {
        if (!str_starts_with($key, $this->fallbackPrefix)) {
            return null;
        }

        $candidateId = (int)substr($key, strlen($this->fallbackPrefix));
        return $candidateId > 0 ? $candidateId : null;
    }

    /**
     * @return \Closure(array<string, array{source: string, foreign_id: int}>): array<string, int>
     */
    public function createScopedNativeFallback(int $batchSize = 2000): \Closure
    {
        return function (array $unresolvedPairs) use ($batchSize): array {
            if ($this->parentIdColumn === null || !$unresolvedPairs) {
                return [];
            }

            $entityIdColumnName = (string)$this->entityIdColumn->getName();
            $parentIdColumnName = (string)$this->parentIdColumn->getName();

            $candidates = [];
            $parentIds = [];
            foreach ($unresolvedPairs as $combinedKey => $pair) {
                $candidateId = $this->extractFallbackId($pair['source']);
                if ($candidateId !== null) {
                    $candidates[$combinedKey] = [
                        'candidate_id' => $candidateId,
                        'parent_id' => $pair['foreign_id'],
                    ];
                    $parentIds[$pair['foreign_id']] = $pair['foreign_id'];
                }
            }

            if (!$candidates) {
                return [];
            }

            $existingByParent = [];
            foreach (array_chunk(array_values($parentIds), $batchSize) as $parentIdChunk) {
                $select = $this->sql->select($this->entityTable)
                    ->columns([$entityIdColumnName, $parentIdColumnName])
                    ->where([$parentIdColumnName => $parentIdChunk]);

                foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                    $existingByParent[(int)$row[$parentIdColumnName]][(int)$row[$entityIdColumnName]] = true;
                }
            }

            $matched = [];
            foreach ($candidates as $combinedKey => $candidate) {
                if (isset($existingByParent[$candidate['parent_id']][$candidate['candidate_id']])) {
                    $matched[$combinedKey] = $candidate['candidate_id'];
                }
            }

            return $matched;
        };
    }
}
