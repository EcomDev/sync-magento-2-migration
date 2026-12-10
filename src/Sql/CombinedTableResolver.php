<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;

use Laminas\Db\Sql\Sql;

class CombinedTableResolver implements IdResolver
{
    private const int DEFAULT_BATCH_SIZE = 2000;

    /** @var array<string, Identifier> */
    private array $unresolvedValues = [];

    /** @var array<string, int> */
    private array $resolvedValues = [];

    /** @var array<int, true> */
    private array $allocatedIds = [];

    /** @var array<string, Identifier> */
    private array $foreignValues = [];

    /** @var array<string, mixed> */
    private array $defaultValues = [];

    private ?string $autoIncrementTable = null;

    private bool $autoIncrementEnabled = true;

    private bool $caseInsensitive = false;

    /** @var null|\Closure(array<string, array{source: string, foreign_id: int}>): array<string, int> */
    private ?\Closure $nativeFallback = null;

    private int $batchSize = self::DEFAULT_BATCH_SIZE;

    public function __construct(
        private readonly Sql $sql,
        private readonly string $tableName,
        private readonly string $sourceField,
        private readonly string $targetField,
        private readonly string $foreignField,
        private readonly IdResolver $foreignResolver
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

    public function withCaseInsensitiveKeys(): self
    {
        $resolver = clone $this;
        $resolver->caseInsensitive = true;
        return $resolver;
    }

    /**
     * @param callable(array<string, array{source: string, foreign_id: int}>): array<string, int> $fallback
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
        [$source, $foreignKey] = $value;
        $normalizedSource = $this->normalizeSourceKey((string)$source);
        $foreignKeyString = $this->formatForeignKey($foreignKey);
        $key = $normalizedSource . '|' . $foreignKeyString;

        if (isset($this->resolvedValues[$key])) {
            return new ResolvedIdentifier($this->resolvedValues[$key]);
        }

        $this->foreignValues[$foreignKeyString] = $this->foreignValues[$foreignKeyString]
            ?? $this->foreignResolver->unresolved($foreignKey);
        $this->unresolvedValues[$key] = $this->unresolvedValues[$key]
            ?? new UnresolvedIdentifier($key, $this->removeId(...));

        return $this->unresolvedValues[$key];
    }

    private function removeId(string $value): void
    {
        unset($this->resolvedValues[$value], $this->unresolvedValues[$value]);
    }

    private function resolveValues(): void
    {
        if (!$this->unresolvedValues) {
            return;
        }

        $pending = $this->unresolvedValues;
        $sourceValues = array_values(array_unique(array_map(
            static fn (string $combinedKey): string => explode('|', $combinedKey, 2)[0],
            array_keys($pending)
        )));

        $resolvedForeignIds = [];
        foreach ($this->foreignValues as $foreignKey => $identifier) {
            try {
                $resolvedForeignIds[$foreignKey] = $this->foreignResolver->resolve($identifier);
            } catch (IdentifierNotResolved) {
                continue;
            }
        }

        $this->unresolvedValues = [];
        $this->foreignValues = [];

        if (!$resolvedForeignIds || !$pending) {
            return;
        }

        $foreignKeysById = [];
        foreach ($resolvedForeignIds as $foreignKey => $foreignId) {
            $foreignKeysById[$foreignId][] = $foreignKey;
        }

        $uniqueForeignIds = array_keys($foreignKeysById);
        foreach (array_chunk($uniqueForeignIds, $this->batchSize) as $foreignIdChunk) {
            foreach (array_chunk($sourceValues, $this->batchSize) as $sourceChunk) {
                $select = $this->sql->select($this->tableName)
                    ->columns([$this->targetField, $this->sourceField, $this->foreignField])
                    ->where([$this->sourceField => $sourceChunk, $this->foreignField => $foreignIdChunk]);

                foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                    $matchedSource = $this->normalizeSourceKey((string)$row[$this->sourceField]);
                    $foreignId = (int)$row[$this->foreignField];
                    $targetId = (int)$row[$this->targetField];

                    foreach ($foreignKeysById[$foreignId] ?? [] as $foreignKey) {
                        $combinedKey = $matchedSource . '|' . $foreignKey;
                        $this->resolvedValues[$combinedKey] = $targetId;
                        unset($pending[$combinedKey]);
                    }
                }
            }
        }

        if ($pending && $this->nativeFallback !== null) {
            $fallbackInput = [];
            foreach (array_keys($pending) as $combinedKey) {
                [$source, $foreignKey] = explode('|', $combinedKey, 2);
                if (isset($resolvedForeignIds[$foreignKey])) {
                    $fallbackInput[$combinedKey] = [
                        'source' => $source,
                        'foreign_id' => $resolvedForeignIds[$foreignKey],
                    ];
                }
            }

            if ($fallbackInput) {
                foreach (($this->nativeFallback)($fallbackInput) as $combinedKey => $nativeId) {
                    if (isset($pending[$combinedKey])) {
                        $this->resolvedValues[$combinedKey] = (int)$nativeId;
                        unset($pending[$combinedKey]);
                    }
                }
            }
        }

        if (!$this->autoIncrementEnabled || !$pending) {
            return;
        }

        $this->allocateMissingIds(array_keys($pending), $resolvedForeignIds);
    }

    /**
     * @param list<string> $missingKeys
     * @param array<string, int> $resolvedForeignIds
     */
    private function allocateMissingIds(array $missingKeys, array $resolvedForeignIds): void
    {
        $targetTable = $this->autoIncrementTable ?? $this->tableName;
        $connection = $this->sql->getAdapter()->getDriver()->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($missingKeys as $combinedKey) {
                [$source, $foreignKey] = explode('|', $combinedKey, 2);

                if (!isset($resolvedForeignIds[$foreignKey])) {
                    continue;
                }

                if ($this->autoIncrementTable !== null) {
                    $values = [$this->foreignField => $resolvedForeignIds[$foreignKey]] + $this->defaultValues;
                } else {
                    $values = [
                        $this->sourceField => $source,
                        $this->foreignField => $resolvedForeignIds[$foreignKey],
                    ] + $this->defaultValues;
                }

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

    private function normalizeSourceKey(string $source): string
    {
        return $this->caseInsensitive ? strtolower($source) : $source;
    }

    /**
     * @param mixed $foreignKey
     */
    private function formatForeignKey(mixed $foreignKey): string
    {
        if (is_array($foreignKey)) {
            return implode('|', array_map(fn (mixed $part): string => $this->formatForeignKey($part), $foreignKey));
        }

        return (string)$foreignKey;
    }
}
