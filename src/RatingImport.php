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
use Laminas\Db\Sql\Sql;

class RatingImport
{
    private const int BATCH_SIZE = 2000;
    private const string PRODUCT_ENTITY_CODE = 'product';
    private const array STANDARD_OPTION_VALUES = [1, 2, 3, 4, 5];

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql
    ) {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $sql = new Sql($adapter);

        return new self(new MagentoEavInfo($sql), $sql);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importRatings(iterable $rows): void
    {
        $productEntityId = $this->fetchProductEntityId();
        $storeMap = $this->info->fetchStoreMap();
        $activeStoreMap = $this->info->fetchActiveStoreMap();

        Transaction::run($this->sql, function () use ($rows, $productEntityId, $storeMap, $activeStoreMap): void {
            $ratingInsert = InsertOnDuplicate::create(
                'rating',
                ['entity_id', 'rating_code', 'position', 'is_active']
            )->onDuplicate(['position', 'is_active']);

            /** @var array<string, list<int>> $storesByRatingCode */
            $storesByRatingCode = [];

            foreach ($rows as $row) {
                $code = (string)($row['code'] ?? '');
                if ($code === '') {
                    continue;
                }

                $entityCode = (string)($row['entity'] ?? '');
                if ($entityCode !== '' && $entityCode !== self::PRODUCT_ENTITY_CODE) {
                    continue;
                }

                $position = isset($row['position']) && $row['position'] !== '' ? (int)$row['position'] : 0;
                $isActive = isset($row['is_active']) && $row['is_active'] !== ''
                    ? ((int)$row['is_active'] !== 0 ? 1 : 0)
                    : 1;

                $ratingInsert = $ratingInsert
                    ->withRow($productEntityId, $code, $position, $isActive)
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);

                $storesByRatingCode[$code] = ScopeCodeResolver::parseStorefrontStoreIds(
                    (string)($row['stores'] ?? ''),
                    $storeMap,
                    $activeStoreMap
                );
            }

            $ratingInsert->executeIfNotEmpty($this->sql);

            if (!$storesByRatingCode) {
                return;
            }

            $ratingIdByCode = $this->fetchRatingIdsByCodes(array_keys($storesByRatingCode), $productEntityId);
            if (!$ratingIdByCode) {
                return;
            }

            $ratingIds = array_values($ratingIdByCode);
            $this->ensureStandardOptions($ratingIds);
            $this->replaceRatingStores($ratingIdByCode, $storesByRatingCode);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importRatingLabels(iterable $rows): void
    {
        $productEntityId = $this->fetchProductEntityId();
        $ratingMap = $this->fetchProductRatingIdsByCode($productEntityId);
        $storeMap = $this->info->fetchStoreMap();

        if (!$ratingMap || !$storeMap) {
            return;
        }

        Transaction::run($this->sql, function () use ($rows, $ratingMap, $storeMap): void {
            $insert = InsertOnDuplicate::create('rating_title', ['rating_id', 'store_id', 'value'])
                ->onDuplicate(['value']);

            foreach ($rows as $row) {
                $ratingCode = (string)($row['rating'] ?? '');
                $storeCode = (string)($row['store'] ?? '');
                $label = (string)($row['label'] ?? '');

                if ($ratingCode === '' || $storeCode === '' || $label === '') {
                    continue;
                }

                $ratingId = $ratingMap[$ratingCode] ?? null;
                $storeId = $storeMap[$storeCode] ?? null;
                if ($ratingId === null || $storeId === null) {
                    continue;
                }

                $insert = $insert
                    ->withRow($ratingId, $storeId, $label)
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param list<int> $ratingIds
     */
    private function ensureStandardOptions(array $ratingIds): void
    {
        $ratingsWithOptions = [];
        foreach (array_chunk($ratingIds, self::BATCH_SIZE) as $ratingIdChunk) {
            $select = $this->sql->select('rating_option')
                ->columns(['rating_id'])
                ->quantifier('DISTINCT')
                ->where(['rating_id' => $ratingIdChunk]);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $ratingsWithOptions[(int)$row['rating_id']] = true;
            }
        }

        $optionInsert = InsertOnDuplicate::create('rating_option', ['rating_id', 'code', 'value', 'position']);
        foreach ($ratingIds as $ratingId) {
            if (isset($ratingsWithOptions[$ratingId])) {
                continue;
            }

            foreach (self::STANDARD_OPTION_VALUES as $value) {
                $optionInsert = $optionInsert
                    ->withRow($ratingId, (string)$value, $value, $value)
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
            }
        }

        $optionInsert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param array<string, int> $ratingIdByCode
     * @param array<string, list<int>> $storesByRatingCode
     */
    private function replaceRatingStores(array $ratingIdByCode, array $storesByRatingCode): void
    {
        $ratingIds = array_values($ratingIdByCode);
        foreach (array_chunk($ratingIds, self::BATCH_SIZE) as $ratingIdChunk) {
            $delete = $this->sql->delete('rating_store')
                ->where(['rating_id' => $ratingIdChunk]);
            $this->sql->prepareStatementForSqlObject($delete)->execute();
        }

        $storeInsert = InsertOnDuplicate::create('rating_store', ['rating_id', 'store_id'])
            ->onDuplicate(['store_id']);

        foreach ($storesByRatingCode as $code => $storeIds) {
            $ratingId = $ratingIdByCode[$code] ?? null;
            if ($ratingId === null) {
                continue;
            }

            foreach ($storeIds as $storeId) {
                $storeInsert = $storeInsert
                    ->withRow($ratingId, $storeId)
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
            }
        }

        $storeInsert->executeIfNotEmpty($this->sql);
    }

    private function fetchProductEntityId(): int
    {
        $select = $this->sql->select('rating_entity')
            ->columns(['entity_id'])
            ->where(['entity_code' => self::PRODUCT_ENTITY_CODE]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();

        return is_array($row) ? (int)$row['entity_id'] : 1;
    }

    /**
     * @param list<string> $codes
     * @return array<string, int>
     */
    private function fetchRatingIdsByCodes(array $codes, int $productEntityId): array
    {
        $map = [];
        foreach (array_chunk($codes, self::BATCH_SIZE) as $codeChunk) {
            $select = $this->sql->select('rating')
                ->columns(['rating_id', 'rating_code'])
                ->where([
                    'entity_id' => $productEntityId,
                    'rating_code' => $codeChunk,
                ]);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $map[(string)$row['rating_code']] = (int)$row['rating_id'];
            }
        }

        return $map;
    }

    /**
     * @return array<string, int>
     */
    private function fetchProductRatingIdsByCode(int $productEntityId): array
    {
        $select = $this->sql->select('rating')
            ->columns(['rating_id', 'rating_code'])
            ->where(['entity_id' => $productEntityId]);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(string)$row['rating_code']] = (int)$row['rating_id'];
        }

        return $map;
    }
}
