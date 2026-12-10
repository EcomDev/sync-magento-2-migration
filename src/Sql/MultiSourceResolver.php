<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Sql\Sql;

class MultiSourceResolver implements IdResolver
{
    private const int DEFAULT_BATCH_SIZE = 2000;

    /** @var array<string, Identifier> */
    private array $unresolvedValues = [];

    /** @var array<string, array<string, string>> */
    private array $pendingColumnKeys = [];

    /** @var array<string, array<string, Identifier>> */
    private array $sourceIdentifiers = [];

    /** @var array<string, int> */
    private array $resolvedValues = [];

    /** @var array<int, true> */
    private array $allocatedIds = [];

    /** @var array<string, mixed> */
    private array $defaultValues = [];

    private ?string $autoIncrementTable = null;

    private bool $autoIncrementEnabled = true;

    private int $batchSize = self::DEFAULT_BATCH_SIZE;

    /**
     * @param array<string, IdResolver> $columnResolvers
     */
    public function __construct(
        private readonly Sql $sql,
        private readonly string $tableName,
        private readonly string $targetField,
        private readonly array $columnResolvers
    ) {
    }

    /**
     * @param array<string, mixed> $defaultValues
     */
    public function withDefaultValues(array $defaultValues): self
    {
        $resolver = clone $this;
        $resolver->defaultValues = $defaultValues;
        return $resolver;
    }

    /**
     * @param array<string, mixed> $defaultValues
     */
    public function withAutoIncrementTable(string $targetTable, array $defaultValues = []): self
    {
        $resolver = clone $this;
        $resolver->autoIncrementTable = $targetTable;
        $resolver->defaultValues = $defaultValues;
        $resolver->autoIncrementEnabled = true;
        return $resolver;
    }

    public function withoutAutoIncrement(): self
    {
        $resolver = clone $this;
        $resolver->autoIncrementEnabled = false;
        return $resolver;
    }

    public function withBatchSize(int $batchSize): self
    {
        $resolver = clone $this;
        $resolver->batchSize = max(1, $batchSize);
        return $resolver;
    }

    public function isAllocatedId(int $id): bool
    {
        return isset($this->allocatedIds[$id]);
    }

    /**
     * @throws IdentifierNotResolved when value does not exist and cannot be generated
     */
    public function resolve(Identifier $value): int
    {
        $this->resolveValues();

        return $value->findValue($this->resolvedValues);
    }

    /**
     * Creates a new resolvable id from an associative map of column => source value.
     *
     * @param array<string, mixed> $value
     */
    public function unresolved($value): Identifier
    {
        $columnKeys = [];
        foreach ($this->columnResolvers as $columnName => $columnResolver) {
            if (!isset($value[$columnName])) {
                throw new \InvalidArgumentException(
                    sprintf('Missing source value for column "%s"', $columnName)
                );
            }

            $columnKeys[$columnName] = $this->formatKey($value[$columnName]);
        }

        $combinedKey = json_encode($columnKeys, JSON_THROW_ON_ERROR);

        if (isset($this->resolvedValues[$combinedKey])) {
            return new ResolvedIdentifier($this->resolvedValues[$combinedKey]);
        }

        foreach ($this->columnResolvers as $columnName => $columnResolver) {
            $columnKey = $columnKeys[$columnName];
            $this->sourceIdentifiers[$columnName][$columnKey] ??= $columnResolver->unresolved($value[$columnName]);
        }

        $this->pendingColumnKeys[$combinedKey] = $columnKeys;
        $this->unresolvedValues[$combinedKey] ??= new UnresolvedIdentifier($combinedKey, $this->removeId(...));

        return $this->unresolvedValues[$combinedKey];
    }

    private function removeId(string $value): void
    {
        unset(
            $this->resolvedValues[$value],
            $this->unresolvedValues[$value],
            $this->pendingColumnKeys[$value]
        );
    }

    private function resolveValues(): void
    {
        if (!$this->unresolvedValues) {
            return;
        }

        $pendingColumnKeys = $this->pendingColumnKeys;
        $sourceIdentifiers = $this->sourceIdentifiers;

        $this->unresolvedValues = [];
        $this->pendingColumnKeys = [];
        $this->sourceIdentifiers = [];

        $resolvedByColumn = [];
        foreach ($this->columnResolvers as $columnName => $columnResolver) {
            $resolvedColumnIds = [];
            foreach ($sourceIdentifiers[$columnName] ?? [] as $columnKey => $identifier) {
                try {
                    $resolvedColumnIds[$columnKey] = $columnResolver->resolve($identifier);
                } catch (IdentifierNotResolved) {
                    continue;
                }
            }

            if (!$resolvedColumnIds) {
                return;
            }

            $resolvedByColumn[$columnName] = $resolvedColumnIds;
        }

        $columns = array_keys($this->columnResolvers);
        $pendingTuples = [];
        $keysBySignature = [];
        $distinctIdsByColumn = [];

        foreach ($pendingColumnKeys as $combinedKey => $columnKeys) {
            $resolvedRow = [];
            $signatureParts = [];
            foreach ($columns as $columnName) {
                $columnKey = $columnKeys[$columnName];
                if (!isset($resolvedByColumn[$columnName][$columnKey])) {
                    continue 2;
                }

                $resolvedId = $resolvedByColumn[$columnName][$columnKey];
                $resolvedRow[$columnName] = $resolvedId;
                $signatureParts[] = (string)$resolvedId;
                $distinctIdsByColumn[$columnName][$resolvedId] = $resolvedId;
            }

            $signature = implode('|', $signatureParts);
            $pendingTuples[$combinedKey] = $resolvedRow;
            $keysBySignature[$signature][] = $combinedKey;
        }

        if (!$pendingTuples) {
            return;
        }

        $selectColumns = array_merge([$this->targetField], $columns);
        foreach ($this->chunkColumnFilters($distinctIdsByColumn) as $where) {
            $select = $this->sql->select($this->tableName)
                ->columns($selectColumns)
                ->where($where);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $signatureParts = [];
                foreach ($columns as $columnName) {
                    $signatureParts[] = (string)(int)$row[$columnName];
                }

                $signature = implode('|', $signatureParts);
                $targetId = (int)$row[$this->targetField];

                foreach ($keysBySignature[$signature] ?? [] as $combinedKey) {
                    $this->resolvedValues[$combinedKey] = $targetId;
                    unset($pendingTuples[$combinedKey]);
                }
            }
        }

        if (!$this->autoIncrementEnabled || !$pendingTuples) {
            return;
        }

        $this->allocateMissingIds($pendingTuples);
    }

    /**
     * @param array<string, array<string, int>> $pendingTuples
     */
    private function allocateMissingIds(array $pendingTuples): void
    {
        $targetTable = $this->autoIncrementTable ?? $this->tableName;
        $connection = $this->sql->getAdapter()->getDriver()->getConnection();
        $connection->beginTransaction();

        try {
            foreach ($pendingTuples as $combinedKey => $resolvedColumns) {
                $values = $this->autoIncrementTable !== null
                    ? $this->defaultValues
                    : $resolvedColumns + $this->defaultValues;

                $generatedId = (int)$this->sql->prepareStatementForSqlObject(
                    $this->sql->insert($targetTable)->values($values)
                )->execute()->getGeneratedValue();

                $this->resolvedValues[$combinedKey] = $generatedId;
                $this->allocatedIds[$generatedId] = true;
            }
        } finally {
            $connection->rollback();
        }
    }

    /**
     * @param array<string, array<int, int>> $distinctIdsByColumn
     * @return \Generator<int, array<string, list<int>>>
     */
    private function chunkColumnFilters(array $distinctIdsByColumn): \Generator
    {
        $combinations = [[]];
        foreach ($distinctIdsByColumn as $columnName => $ids) {
            $chunks = array_chunk(array_values($ids), $this->batchSize);
            $nextCombinations = [];
            foreach ($combinations as $combination) {
                foreach ($chunks as $chunk) {
                    $nextCombinations[] = $combination + [$columnName => $chunk];
                }
            }
            $combinations = $nextCombinations;
        }

        foreach ($combinations as $where) {
            yield $where;
        }
    }

    private function formatKey(mixed $value): string
    {
        if (is_array($value)) {
            $formatted = [];
            foreach ($value as $key => $part) {
                $formatted[$key] = $this->formatKey($part);
            }
            return json_encode($formatted, JSON_THROW_ON_ERROR);
        }

        return (string)$value;
    }
}
