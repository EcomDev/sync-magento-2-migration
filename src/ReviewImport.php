<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Log\Logger;
use EcomDev\MagentoMigration\Log\NullLogger;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use EcomDev\MagentoMigration\Sql\SingleTableResolver;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ReviewImport
{
    public const string REVIEW_MAP_TABLE = 'review_migration_map';

    private const int BATCH_SIZE = 2000;
    private const int AGGREGATE_PRODUCT_BATCH_SIZE = 5000;
    private const string PRODUCT_ENTITY_CODE = 'product';
    private const string DEFAULT_REMOTE_IP = '127.0.0.1';
    private const int DEFAULT_REMOTE_IP_LONG = 2130706433;

    private readonly MigrationMapTable $reviewMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly Sql $readSql,
        private readonly TableResolverFactory $resolverFactory,
        private readonly Logger $logger = new NullLogger()
    ) {
        $this->reviewMapTable = self::createReviewMapTable($info, $sql);
    }

    public static function createFromAdapter(
        Adapter $adapter,
        Adapter $readAdapter,
        Logger $logger = new NullLogger()
    ): self {
        $sql = new Sql($adapter);

        return new self(
            new MagentoEavInfo($sql),
            $sql,
            new Sql($readAdapter),
            new TableResolverFactory($sql),
            $logger
        );
    }

    public static function createReviewMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            $info,
            $sql,
            self::REVIEW_MAP_TABLE,
            'review',
            MigrationMapTable::unsignedBigIntColumn('review_id'),
            'review_key',
            'review-',
            'UNQ_REVIEW_MIGRATION_MAP_KEY',
            'FK_REVIEW_MIGRATION_MAP_REVIEW_ID'
        );
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importReviews(iterable $rows): void
    {
        $productEntityId = $this->fetchReviewEntityId(self::PRODUCT_ENTITY_CODE);
        $statusMap = $this->fetchReviewStatusMap();
        $approvedStatusId = $statusMap['approved'] ?? 1;
        $storeMap = $this->info->fetchStoreMap();
        $activeStoreMap = $this->info->fetchActiveStoreMap();
        $ratingOptionsByCode = $this->fetchProductRatingOptions();

        $reviewResolver = null;

        /** @var array<string, array{
         *     key: string,
         *     sku: string,
         *     store_ids: list<int>,
         *     status_id: int,
         *     created_at: string,
         *     nickname: string,
         *     title: string,
         *     detail: string,
         *     votes: array<int, array{rating_id: int, option_id: int, value: int}>,
         *     customer_email: string
         * }> $batch
         */
        $batch = [];
        /** @var array<int, int> $affectedProductIds */
        $affectedProductIds = [];

        foreach ($rows as $row) {
            $parsed = $this->parseRow(
                $row,
                $storeMap,
                $activeStoreMap,
                $statusMap,
                $approvedStatusId,
                $ratingOptionsByCode
            );

            if ($parsed === null) {
                continue;
            }

            if ($reviewResolver === null) {
                $this->reviewMapTable->ensureExists();
                $reviewResolver = $this->createReviewResolver($productEntityId, $approvedStatusId);
            }

            $batch[$parsed['key']] = $parsed;
            if (count($batch) >= self::BATCH_SIZE) {
                $this->flushBatch($batch, $productEntityId, $reviewResolver, $affectedProductIds);
                $batch = [];
            }
        }

        if ($batch && $reviewResolver !== null) {
            $this->flushBatch($batch, $productEntityId, $reviewResolver, $affectedProductIds);
        }

        if ($affectedProductIds) {
            $this->recomputeAggregates(array_values($affectedProductIds), $productEntityId, $approvedStatusId);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int> $storeMap
     * @param array<string, int> $activeStoreMap
     * @param array<string, int> $statusMap
     * @param array<string, array{rating_id: int, options: array<int, int>}> $ratingOptionsByCode
     * @return null|array{
     *     key: string,
     *     sku: string,
     *     store_ids: list<int>,
     *     status_id: int,
     *     created_at: string,
     *     nickname: string,
     *     title: string,
     *     detail: string,
     *     votes: array<int, array{rating_id: int, option_id: int, value: int}>,
     *     customer_email: string
     * }
     */
    private function parseRow(
        array $row,
        array $storeMap,
        array $activeStoreMap,
        array $statusMap,
        int $approvedStatusId,
        array $ratingOptionsByCode
    ): ?array {
        $sku = (string)($row['sku'] ?? '');
        $nickname = (string)($row['nickname'] ?? '');
        $title = (string)($row['title'] ?? '');
        $detail = (string)($row['detail'] ?? '');
        if ($sku === '' || $nickname === '' || $title === '' || $detail === '') {
            return null;
        }

        $rawStores = (string)($row['stores'] ?? '');
        $storeIds = ScopeCodeResolver::parseStorefrontStoreIds($rawStores, $storeMap, $activeStoreMap);
        if (!$storeIds) {
            return null;
        }

        $rawStatus = (string)($row['status'] ?? '');
        if ($rawStatus === '') {
            $statusId = $approvedStatusId;
        } else {
            $normalizedStatus = strtolower(str_replace(' ', '_', $rawStatus));
            $statusId = $statusMap[$normalizedStatus] ?? null;
            if ($statusId === null) {
                $this->logger->warning(sprintf(
                    'Skipping review for SKU "%s": unknown status "%s"',
                    $sku,
                    $rawStatus
                ));
                return null;
            }
        }

        $createdAt = (string)($row['created_at'] ?? '');
        if ($createdAt === '') {
            $createdAt = gmdate('Y-m-d H:i:s');
        }

        $reviewKey = (string)($row['key'] ?? '');
        if ($reviewKey === '') {
            $reviewKey = hash('sha256', implode('|', [$sku, $rawStores, $createdAt, $nickname, $title]));
        }

        $votes = $this->parseRatingVotes((string)($row['ratings'] ?? ''), $ratingOptionsByCode);

        return [
            'key' => $reviewKey,
            'sku' => $sku,
            'store_ids' => $storeIds,
            'status_id' => $statusId,
            'created_at' => $createdAt,
            'nickname' => $nickname,
            'title' => $title,
            'detail' => $detail,
            'votes' => $votes,
            'customer_email' => (string)($row['customer_email'] ?? ''),
        ];
    }

    /**
     * @param array<string, array{rating_id: int, options: array<int, int>}> $ratingOptionsByCode
     * @return array<int, array{rating_id: int, option_id: int, value: int}>
     */
    private function parseRatingVotes(string $rawRatings, array $ratingOptionsByCode): array
    {
        if ($rawRatings === '') {
            return [];
        }

        $votes = [];
        foreach (explode('|', $rawRatings) as $pair) {
            if ($pair === '' || !str_contains($pair, ':')) {
                continue;
            }

            [$rawCode, $rawValue] = explode(':', $pair, 2);
            if ($rawCode === '' || !ctype_digit($rawValue)) {
                continue;
            }

            $value = (int)$rawValue;
            if ($value < 1 || $value > 5) {
                continue;
            }

            $ratingEntry = $ratingOptionsByCode[strtolower($rawCode)] ?? null;
            if ($ratingEntry === null || !isset($ratingEntry['options'][$value])) {
                continue;
            }

            $ratingId = $ratingEntry['rating_id'];
            $votes[$ratingId] = [
                'rating_id' => $ratingId,
                'option_id' => $ratingEntry['options'][$value],
                'value' => $value,
            ];
        }

        return $votes;
    }

    /**
     * @param array<string, array{
     *     key: string,
     *     sku: string,
     *     store_ids: list<int>,
     *     status_id: int,
     *     created_at: string,
     *     nickname: string,
     *     title: string,
     *     detail: string,
     *     votes: array<int, array{rating_id: int, option_id: int, value: int}>,
     *     customer_email: string
     * }> $batch
     * @param array<int, int> $affectedProductIds
     */
    private function flushBatch(
        array $batch,
        int $productEntityId,
        SingleTableResolver $reviewResolver,
        array &$affectedProductIds
    ): void {
        $skus = [];
        $emails = [];
        foreach ($batch as $entry) {
            $skus[$entry['sku']] = $entry['sku'];
            if ($entry['customer_email'] !== '') {
                $emails[$entry['customer_email']] = $entry['customer_email'];
            }
        }

        $productIdsBySku = $this->fetchProductIdsBySku(array_values($skus));
        $customerIdsByEmail = $emails ? $this->fetchCustomerIdsByEmail(array_values($emails)) : [];

        $validEntries = [];
        $reviewIdentifiers = [];
        foreach ($batch as $key => $entry) {
            $productId = $productIdsBySku[$entry['sku']] ?? null;
            if ($productId === null) {
                $this->logger->warning(sprintf(
                    'Skipping review "%s": unknown SKU "%s"',
                    $key,
                    $entry['sku']
                ));
                continue;
            }

            $validEntries[$key] = $entry + ['product_id' => $productId];
            $reviewIdentifiers[$key] = $reviewResolver->unresolved($key);
        }

        if (!$validEntries) {
            return;
        }

        $resolvedReviewIds = [];
        foreach ($reviewIdentifiers as $key => $identifier) {
            $resolvedReviewIds[$key] = $reviewResolver->resolve($identifier);
        }

        $batchReviewIds = array_values($resolvedReviewIds);
        $existingDetailIds = $this->fetchDetailIdsByReviewIds($batchReviewIds);

        Transaction::run($this->sql, function () use (
            $validEntries,
            $resolvedReviewIds,
            $batchReviewIds,
            $existingDetailIds,
            $customerIdsByEmail,
            $productEntityId,
            &$affectedProductIds
        ): void {
            $reviewInsert = InsertOnDuplicate::create(
                'review',
                ['review_id', 'created_at', 'entity_id', 'entity_pk_value', 'status_id']
            )->onDuplicate(['created_at', 'entity_id', 'entity_pk_value', 'status_id']);

            $mapInsert = InsertOnDuplicate::create(
                self::REVIEW_MAP_TABLE,
                ['review_id', 'review_key']
            )->onDuplicate(['review_key']);

            $detailInsert = InsertOnDuplicate::create(
                'review_detail',
                ['detail_id', 'review_id', 'store_id', 'title', 'detail', 'nickname', 'customer_id']
            )->onDuplicate(['store_id', 'title', 'detail', 'nickname', 'customer_id']);

            $storeInsert = InsertOnDuplicate::create('review_store', ['review_id', 'store_id'])
                ->onDuplicate(['store_id']);

            $voteInsert = InsertOnDuplicate::create(
                'rating_option_vote',
                [
                    'option_id',
                    'remote_ip',
                    'remote_ip_long',
                    'customer_id',
                    'entity_pk_value',
                    'rating_id',
                    'review_id',
                    'percent',
                    'value',
                ]
            );

            foreach ($validEntries as $key => $entry) {
                $reviewId = $resolvedReviewIds[$key];
                $productId = $entry['product_id'];
                $affectedProductIds[$productId] = $productId;

                $customerId = $entry['customer_email'] !== ''
                    ? ($customerIdsByEmail[strtolower($entry['customer_email'])] ?? null)
                    : null;

                $reviewInsert = $reviewInsert
                    ->withRow(
                        $reviewId,
                        $entry['created_at'],
                        $productEntityId,
                        $productId,
                        $entry['status_id']
                    )
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);

                $mapInsert = $mapInsert
                    ->withRow($reviewId, $key)
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);

                $detailInsert = $detailInsert
                    ->withRow(
                        $existingDetailIds[$reviewId] ?? null,
                        $reviewId,
                        $entry['store_ids'][0],
                        $entry['title'],
                        $entry['detail'],
                        $entry['nickname'],
                        $customerId
                    )
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
            }

            $reviewInsert->executeIfNotEmpty($this->sql);
            $mapInsert->executeIfNotEmpty($this->sql);
            $detailInsert->executeIfNotEmpty($this->sql);

            $this->sql->prepareStatementForSqlObject(
                $this->sql->delete('review_store')->where(['review_id' => $batchReviewIds])
            )->execute();

            $this->sql->prepareStatementForSqlObject(
                $this->sql->delete('rating_option_vote')->where(['review_id' => $batchReviewIds])
            )->execute();

            foreach ($validEntries as $key => $entry) {
                $reviewId = $resolvedReviewIds[$key];
                $productId = $entry['product_id'];
                $customerId = $entry['customer_email'] !== ''
                    ? ($customerIdsByEmail[strtolower($entry['customer_email'])] ?? null)
                    : null;

                $storeInsert = $storeInsert
                    ->withRow($reviewId, 0)
                    ->flushIfLimitReached($this->sql, self::BATCH_SIZE);

                foreach ($entry['store_ids'] as $storeId) {
                    $storeInsert = $storeInsert
                        ->withRow($reviewId, $storeId)
                        ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
                }

                foreach ($entry['votes'] as $vote) {
                    $voteInsert = $voteInsert
                        ->withRow(
                            $vote['option_id'],
                            self::DEFAULT_REMOTE_IP,
                            self::DEFAULT_REMOTE_IP_LONG,
                            $customerId ?? 0,
                            $productId,
                            $vote['rating_id'],
                            $reviewId,
                            $vote['value'] * 20,
                            $vote['value']
                        )
                        ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
                }
            }

            $storeInsert->executeIfNotEmpty($this->sql);
            $voteInsert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * Recompute vote aggregates and entity summaries by streaming unbuffered MVCC SELECTs
     * from the read connection directly into batched InsertOnDuplicate writes on the write connection.
     *
     * @param list<int> $productIds
     */
    private function recomputeAggregates(array $productIds, int $productEntityId, int $approvedStatusId): void
    {
        foreach (array_chunk($productIds, self::AGGREGATE_PRODUCT_BATCH_SIZE) as $productIdChunk) {
            Transaction::run($this->sql, function () use (
                $productIdChunk,
                $productEntityId,
                $approvedStatusId
            ): void {
                $this->sql->prepareStatementForSqlObject(
                    $this->sql->delete('rating_option_vote_aggregated')
                        ->where(['entity_pk_value' => $productIdChunk])
                )->execute();

                $voteAggInsert = InsertOnDuplicate::create(
                    'rating_option_vote_aggregated',
                    [
                        'rating_id',
                        'entity_pk_value',
                        'vote_count',
                        'vote_value_sum',
                        'percent',
                        'percent_approved',
                        'store_id',
                    ]
                );

                foreach ($this->streamVoteAggregateRows($productIdChunk, $productEntityId, $approvedStatusId) as $row) {
                    $voteAggInsert = $voteAggInsert
                        ->withRow(
                            (int)$row['rating_id'],
                            (int)$row['entity_pk_value'],
                            (int)$row['vote_count'],
                            (int)$row['vote_value_sum'],
                            (int)$row['percent'],
                            (int)$row['percent_approved'],
                            (int)$row['store_id']
                        )
                        ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
                }

                $voteAggInsert->executeIfNotEmpty($this->sql);

                $this->sql->prepareStatementForSqlObject(
                    $this->sql->delete('review_entity_summary')
                        ->where([
                            'entity_type' => $productEntityId,
                            'entity_pk_value' => $productIdChunk,
                        ])
                )->execute();

                $summaryInsert = InsertOnDuplicate::create(
                    'review_entity_summary',
                    ['entity_pk_value', 'entity_type', 'reviews_count', 'rating_summary', 'store_id']
                )->onDuplicate(['reviews_count', 'rating_summary']);

                foreach ($this->streamEntitySummaryRows($productIdChunk, $productEntityId, $approvedStatusId) as $row) {
                    $summaryInsert = $summaryInsert
                        ->withRow(
                            (int)$row['entity_pk_value'],
                            (int)$row['entity_type'],
                            (int)$row['reviews_count'],
                            (int)$row['rating_summary'],
                            (int)$row['store_id']
                        )
                        ->flushIfLimitReached($this->sql, self::BATCH_SIZE);
                }

                $summaryInsert->executeIfNotEmpty($this->sql);
            });
        }
    }

    /**
     * @param list<int> $productIdChunk
     * @return iterable<array<string, mixed>>
     */
    private function streamVoteAggregateRows(
        array $productIdChunk,
        int $productEntityId,
        int $approvedStatusId
    ): iterable {
        $select = $this->readSql->select(['vote' => 'rating_option_vote'])
            ->columns([
                'rating_id',
                'entity_pk_value',
                'vote_count' => new Expression('COUNT(vote.vote_id)'),
                'vote_value_sum' => new Expression('SUM(vote.value)'),
                'percent' => new Expression('ROUND(AVG(vote.percent))'),
                'percent_approved' => new Expression(
                    'COALESCE(ROUND(AVG(CASE WHEN review.status_id = ? THEN vote.percent ELSE NULL END)), 0)',
                    [$approvedStatusId]
                ),
            ])
            ->join(
                ['review' => 'review'],
                'review.review_id = vote.review_id',
                []
            )
            ->join(
                ['review_store' => 'review_store'],
                'review_store.review_id = vote.review_id',
                ['store_id']
            )
            ->where(static function (Where $where) use ($productEntityId, $productIdChunk): void {
                $where->equalTo('review.entity_id', $productEntityId);
                $where->in('vote.entity_pk_value', $productIdChunk);
            })
            ->group(['vote.rating_id', 'vote.entity_pk_value', 'review_store.store_id']);

        return $this->readSql->prepareStatementForSqlObject($select)->execute();
    }

    /**
     * @param list<int> $productIdChunk
     * @return iterable<array<string, mixed>>
     */
    private function streamEntitySummaryRows(
        array $productIdChunk,
        int $productEntityId,
        int $approvedStatusId
    ): iterable {
        $select = $this->readSql->select(['review' => 'review'])
            ->columns([
                'entity_pk_value',
                'entity_type' => 'entity_id',
                'reviews_count' => new Expression('COUNT(DISTINCT review.review_id)'),
                'rating_summary' => new Expression('COALESCE(ROUND(AVG(vote.percent)), 0)'),
            ])
            ->join(
                ['review_store' => 'review_store'],
                'review_store.review_id = review.review_id',
                ['store_id']
            )
            ->join(
                ['vote' => 'rating_option_vote'],
                'vote.review_id = review.review_id',
                [],
                Select::JOIN_LEFT
            )
            ->where(static function (Where $where) use ($productEntityId, $approvedStatusId, $productIdChunk): void {
                $where->equalTo('review.entity_id', $productEntityId);
                $where->equalTo('review.status_id', $approvedStatusId);
                $where->in('review.entity_pk_value', $productIdChunk);
                $where->greaterThan('review_store.store_id', 0);
            })
            ->group(['review.entity_pk_value', 'review.entity_id', 'review_store.store_id']);

        return $this->readSql->prepareStatementForSqlObject($select)->execute();
    }

    private function createReviewResolver(int $productEntityId, int $approvedStatusId): SingleTableResolver
    {
        return $this->resolverFactory
            ->createSingleValueResolver(self::REVIEW_MAP_TABLE, 'review_key', 'review_id')
            ->withNativeFallback(
                fn (array $missingKeys): array => $this->resolveFallbackReviewIds($missingKeys, $productEntityId)
            )
            ->withAutoIncrementTable('review', [
                'entity_id' => $productEntityId,
                'status_id' => $approvedStatusId,
            ]);
    }

    /**
     * @param list<string> $missingKeys
     * @return array<string, int>
     */
    private function resolveFallbackReviewIds(array $missingKeys, int $productEntityId): array
    {
        $candidateKeyById = [];
        foreach ($missingKeys as $key) {
            $fallbackId = $this->reviewMapTable->extractFallbackId($key);
            if ($fallbackId !== null) {
                $candidateKeyById[$fallbackId] = $key;
            }
        }

        if (!$candidateKeyById) {
            return [];
        }

        $matched = [];
        foreach (array_chunk(array_keys($candidateKeyById), self::BATCH_SIZE) as $idChunk) {
            $select = $this->sql->select('review')
                ->columns(['review_id'])
                ->where([
                    'entity_id' => $productEntityId,
                    'review_id' => $idChunk,
                ]);

            foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                $reviewId = (int)$row['review_id'];
                $matched[$candidateKeyById[$reviewId]] = $reviewId;
            }
        }

        return $matched;
    }

    private function fetchReviewEntityId(string $entityCode): int
    {
        $select = $this->sql->select('review_entity')
            ->columns(['entity_id'])
            ->where(['entity_code' => $entityCode]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();

        return is_array($row) ? (int)$row['entity_id'] : 1;
    }

    /**
     * @return array<string, int>
     */
    private function fetchReviewStatusMap(): array
    {
        $select = $this->sql->select('review_status')
            ->columns(['status_id', 'status_code']);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $statusId = (int)$row['status_id'];
            $normalizedCode = strtolower(str_replace(' ', '_', (string)$row['status_code']));
            $map[$normalizedCode] = $statusId;
            $map[(string)$statusId] = $statusId;
        }

        return $map;
    }

    /**
     * @return array<string, array{rating_id: int, options: array<int, int>}>
     */
    private function fetchProductRatingOptions(): array
    {
        $select = $this->sql->select(['rating' => 'rating'])
            ->columns(['rating_id', 'rating_code'])
            ->join(
                ['entity' => 'rating_entity'],
                'entity.entity_id = rating.entity_id',
                []
            )
            ->join(
                ['option' => 'rating_option'],
                'option.rating_id = rating.rating_id',
                ['option_id', 'value']
            )
            ->where(['entity.entity_code' => self::PRODUCT_ENTITY_CODE]);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $normalizedCode = strtolower((string)$row['rating_code']);
            $ratingId = (int)$row['rating_id'];
            $map[$normalizedCode]['rating_id'] = $ratingId;
            $map[$normalizedCode]['options'][(int)$row['value']] = (int)$row['option_id'];
        }

        return $map;
    }

    /**
     * @param list<string> $skus
     * @return array<string, int>
     */
    private function fetchProductIdsBySku(array $skus): array
    {
        if (!$skus) {
            return [];
        }

        $select = $this->sql->select('catalog_product_entity')
            ->columns(['entity_id', 'sku'])
            ->where(['sku' => $skus]);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(string)$row['sku']] = (int)$row['entity_id'];
        }

        return $map;
    }

    /**
     * @param list<string> $emails
     * @return array<string, int>
     */
    private function fetchCustomerIdsByEmail(array $emails): array
    {
        if (!$emails) {
            return [];
        }

        $select = $this->sql->select('customer_entity')
            ->columns(['entity_id', 'email'])
            ->where(['email' => $emails])
            ->order('entity_id ASC');

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $email = strtolower((string)$row['email']);
            $map[$email] ??= (int)$row['entity_id'];
        }

        return $map;
    }

    /**
     * @param list<int> $reviewIds
     * @return array<int, int>
     */
    private function fetchDetailIdsByReviewIds(array $reviewIds): array
    {
        if (!$reviewIds) {
            return [];
        }

        $select = $this->sql->select('review_detail')
            ->columns(['review_id', 'detail_id'])
            ->where(['review_id' => $reviewIds])
            ->order('detail_id ASC');

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(int)$row['review_id']] ??= (int)$row['detail_id'];
        }

        return $map;
    }
}
