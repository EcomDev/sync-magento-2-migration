<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ReviewExport
{
    private const string PRODUCT_ENTITY_CODE = 'product';

    private readonly MigrationMapTable $reviewMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory,
        private readonly ?SelectConditionGenerator $conditionGenerator = null
    ) {
        $this->reviewMapTable = ReviewImport::createReviewMapTable($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        $sql = new Sql($adapter);

        return new self(
            new MagentoEavInfo($sql),
            $sql,
            $csvFactory
        );
    }

    public function exportReviews(string $fileName = 'product_review.csv'): void
    {
        $this->info->resetTableCache();
        $productEntityId = $this->fetchReviewEntityId(self::PRODUCT_ENTITY_CODE);
        $statusCodeById = $this->fetchStatusCodeById();
        $storeIdToCode = array_flip($this->info->fetchStoreMap());
        $conditionGenerator = $this->conditionGenerator
            ?? (new TableRangeConditionGeneratorFactory($this->sql, new SelectConditionFactory()))
                ->createForTable('review', 'review_id');

        $writer = $this->csvFactory->createWriter(
            $fileName,
            [
                'key',
                'sku',
                'stores',
                'status',
                'created_at',
                'nickname',
                'title',
                'detail',
                'ratings',
                'customer_email',
            ]
        );

        foreach ($conditionGenerator->conditions() as $condition) {
            $batchRows = $this->fetchReviewBatch($condition, $productEntityId);
            if (!$batchRows) {
                continue;
            }

            $reviewIds = array_map(static fn (array $row): int => (int)$row['review_id'], $batchRows);
            $storesByReviewId = $this->fetchStoreCodesByReviewIds($reviewIds, $storeIdToCode);
            $ratingsByReviewId = $this->fetchRatingsByReviewIds($reviewIds);

            foreach ($batchRows as $row) {
                $reviewId = (int)$row['review_id'];
                $stores = $storesByReviewId[$reviewId] ?? [];
                if (!$stores) {
                    continue;
                }

                $key = $this->reviewMapTable->formatExportedKey(
                    isset($row['mapped_key']) ? (string)$row['mapped_key'] : null,
                    $reviewId
                );

                $statusId = (int)$row['status_id'];

                $writer->write([
                    'key' => $key,
                    'sku' => (string)$row['sku'],
                    'stores' => implode('|', $stores),
                    'status' => $statusCodeById[$statusId] ?? (string)$statusId,
                    'created_at' => (string)$row['created_at'],
                    'nickname' => (string)$row['nickname'],
                    'title' => (string)$row['title'],
                    'detail' => (string)$row['detail'],
                    'ratings' => implode('|', $ratingsByReviewId[$reviewId] ?? []),
                    'customer_email' => (string)($row['customer_email'] ?? ''),
                ]);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchReviewBatch(SelectCondition $condition, int $productEntityId): array
    {
        $select = $this->sql->select(['review' => 'review'])
            ->columns(['review_id', 'created_at', 'status_id'])
            ->join(
                ['detail' => 'review_detail'],
                'detail.review_id = review.review_id',
                ['title', 'detail', 'nickname']
            )
            ->join(
                ['product' => 'catalog_product_entity'],
                'product.entity_id = review.entity_pk_value',
                ['sku']
            )
            ->join(
                ['customer' => 'customer_entity'],
                'customer.entity_id = detail.customer_id',
                ['customer_email' => 'email'],
                Select::JOIN_LEFT
            )
            ->where(static function (Where $where) use ($condition, $productEntityId): void {
                $condition->apply('review.review_id', $where);
                $where->equalTo('review.entity_id', $productEntityId);
            })
            ->order('review.review_id ASC');

        $this->reviewMapTable->joinOntoSelect($select, 'review', 'review_map', 'mapped_key');

        return array_values(iterator_to_array(
            $this->sql->prepareStatementForSqlObject($select)->execute()
        ));
    }

    /**
     * @param list<int> $reviewIds
     * @param array<int, int|string> $storeIdToCode
     * @return array<int, list<string>>
     */
    private function fetchStoreCodesByReviewIds(array $reviewIds, array $storeIdToCode): array
    {
        $select = $this->sql->select('review_store')
            ->columns(['review_id', 'store_id'])
            ->where(static function (Where $where) use ($reviewIds): void {
                $where->in('review_id', $reviewIds);
                $where->greaterThan('store_id', 0);
            })
            ->order(['review_id ASC', 'store_id ASC']);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $storeId = (int)$row['store_id'];
            if (!isset($storeIdToCode[$storeId])) {
                continue;
            }

            $result[(int)$row['review_id']][] = (string)$storeIdToCode[$storeId];
        }

        foreach ($result as &$codes) {
            sort($codes);
        }
        unset($codes);

        return $result;
    }

    /**
     * @param list<int> $reviewIds
     * @return array<int, list<string>>
     */
    private function fetchRatingsByReviewIds(array $reviewIds): array
    {
        $select = $this->sql->select(['vote' => 'rating_option_vote'])
            ->columns(['review_id', 'rating_id', 'value'])
            ->join(
                ['rating' => 'rating'],
                'rating.rating_id = vote.rating_id',
                ['rating_code']
            )
            ->where(['vote.review_id' => $reviewIds])
            ->order(['vote.review_id ASC', 'vote.rating_id ASC']);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(int)$row['review_id']][] = sprintf(
                '%s:%d',
                (string)$row['rating_code'],
                (int)$row['value']
            );
        }

        return $result;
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
     * @return array<int, string>
     */
    private function fetchStatusCodeById(): array
    {
        $select = $this->sql->select('review_status')
            ->columns(['status_id', 'status_code']);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(int)$row['status_id']] = strtolower(str_replace(' ', '_', (string)$row['status_code']));
        }

        return $map;
    }
}
