<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Sql\Sql;

class SingleTableResolver implements IdResolver
{
    private const int DEFAULT_BATCH_SIZE = 2000;

    /** @var array<string, Identifier> */
    private array $unresolvedValues = [];

    /** @var array<string, int> */
    private array $resolvedValues = [];

    /** @var array<int, true> */
    private array $allocatedIds = [];

    /** @var array<string, mixed> */
    private array $defaultValues = [];

    private ?string $autoIncrementTable = null;

    private bool $autoIncrementEnabled = false;

    private bool $caseInsensitive = false;

    /** @var null|\Closure(list<string>): array<string, int> */
    private ?\Closure $nativeFallback = null;

    /** @var array<int|string, mixed> */
    private array $filter = [];

    private int $batchSize = self::DEFAULT_BATCH_SIZE;

    public function __construct(
        private readonly Sql $sql,
        private readonly string $tableName,
        private readonly string $sourceField,
        private readonly string $targetField
    ) {
    }

    /**
     * @param array<string, mixed> $defaultValues
     */
    public function withAutoIncrement(array $defaultValues): self
    {
        $resolver = clone $this;
        $resolver->defaultValues = $defaultValues;
        $resolver->autoIncrementTable = null;
        $resolver->autoIncrementEnabled = true;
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

    public function withCaseInsensitiveKeys(): self
    {
        $resolver = clone $this;
        $resolver->caseInsensitive = true;
        return $resolver;
    }

    /**
     * @param callable(list<string>): array<string, int> $fallback
     */
    public function withNativeFallback(callable $fallback): self
    {
        $resolver = clone $this;
        $resolver->nativeFallback = $fallback(...);
        return $resolver;
    }

    public function withBatchSize(int $batchSize): self
    {
        $resolver = clone $this;
        $resolver->batchSize = max(1, $batchSize);
        return $resolver;
    }

    /**
     * @param array<int|string, mixed> $filter
     */
    public function withFilter(array $filter): self
    {
        $resolver = clone $this;
        $resolver->filter = $filter;
        return $resolver;
    }

    public function isAllocatedId(int $id): bool
    {
        return isset($this->allocatedIds[$id]);
    }

    /**
     * @throws IdentifierNotResolved when value does not exists and cannot be generated
     */
    public function resolve(Identifier $value): int
    {
        $this->resolveValues();

        return $value->findValue($this->resolvedValues);
    }

    /**
     * Creates a new resolvable id
     */
    public function unresolved($value): Identifier
    {
        $key = $this->normalizeKey((string)$value);

        if (isset($this->resolvedValues[$key])) {
            return new ResolvedIdentifier($this->resolvedValues[$key]);
        }

        $this->unresolvedValues[$key] = $this->unresolvedValues[$key]
            ?? new UnresolvedIdentifier($key, $this->removeId(...));

        return $this->unresolvedValues[$key];
    }

    private function removeId(string $value): void
    {
        $key = $this->normalizeKey($value);
        unset($this->resolvedValues[$key], $this->unresolvedValues[$key]);
    }

    private function resolveValues(): void
    {
        if (!$this->unresolvedValues) {
            return;
        }

        $pending = $this->unresolvedValues;
        $this->unresolvedValues = [];

        $lookupKeys = array_map('strval', array_keys($pending));

        foreach (array_chunk($lookupKeys, $this->batchSize) as $chunk) {
            $select = $this->sql->select($this->tableName)
                ->columns([$this->targetField, $this->sourceField])
                ->where([$this->sourceField => $chunk] + $this->filter);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $matchedKey = $this->normalizeKey((string)$row[$this->sourceField]);
                $this->resolvedValues[$matchedKey] = (int)$row[$this->targetField];
                unset($pending[$matchedKey]);
            }
        }

        if ($pending && $this->nativeFallback !== null) {
            $fallbackMatches = ($this->nativeFallback)(array_map('strval', array_keys($pending)));
            foreach ($fallbackMatches as $rawKey => $entityId) {
                $matchedKey = $this->normalizeKey((string)$rawKey);
                if (isset($pending[$matchedKey])) {
                    $this->resolvedValues[$matchedKey] = (int)$entityId;
                    unset($pending[$matchedKey]);
                }
            }
        }

        if ($this->autoIncrementEnabled && $pending) {
            $this->allocateMissingIds(array_map('strval', array_keys($pending)));
        }
    }

    /**
     * @param list<string> $missingKeys
     */
    private function allocateMissingIds(array $missingKeys): void
    {
        $connection = $this->sql->getAdapter()->getDriver()->getConnection();
        $connection->beginTransaction();
        try {
            if ($this->autoIncrementTable !== null) {
                foreach ($missingKeys as $key) {
                    $insert = $this->sql->insert($this->autoIncrementTable)->values($this->defaultValues);
                    $generatedId = (int)$this->sql->prepareStatementForSqlObject($insert)
                        ->execute()
                        ->getGeneratedValue();
                    $this->resolvedValues[$key] = $generatedId;
                    $this->allocatedIds[$generatedId] = true;
                }

                return;
            }

            $defaultValues = $this->defaultValues;
            unset($defaultValues[$this->sourceField]);

            $columns = array_keys($defaultValues);
            $columns[] = $this->sourceField;
            $baseRow = array_values($defaultValues);

            $insert = InsertOnDuplicate::create($this->tableName, $columns);
            foreach ($missingKeys as $key) {
                $row = $baseRow;
                $row[] = $key;
                $insert = $insert->withRow(...$row)
                    ->flushIfLimitReached($this->sql, $this->batchSize);
            }

            $insert->executeIfNotEmpty($this->sql);

            foreach (array_chunk($missingKeys, $this->batchSize) as $chunk) {
                $select = $this->sql->select($this->tableName)
                    ->columns([$this->targetField, $this->sourceField])
                    ->where([$this->sourceField => $chunk] + $this->filter);

                foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                    $matchedKey = $this->normalizeKey((string)$row[$this->sourceField]);
                    $generatedId = (int)$row[$this->targetField];
                    $this->resolvedValues[$matchedKey] = $generatedId;
                    $this->allocatedIds[$generatedId] = true;
                }
            }
        } finally {
            $connection->rollback();
        }
    }

    private function normalizeKey(string $key): string
    {
        return $this->caseInsensitive ? strtolower($key) : $key;
    }
}
