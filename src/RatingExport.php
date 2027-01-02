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

class RatingExport
{
    private const string PRODUCT_ENTITY_CODE = 'product';

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory
    ) {
    }

    public static function createFromAdapter(Adapter $adapter, CsvFactory $csvFactory): self
    {
        $sql = new Sql($adapter);

        return new self(new MagentoEavInfo($sql), $sql, $csvFactory);
    }

    public function exportRatings(string $fileName = 'rating.csv'): void
    {
        $storeIdToCode = array_flip($this->info->fetchStoreMap());
        $storesByRatingId = $this->fetchStoreCodesByRatingId($storeIdToCode);

        $writer = $this->csvFactory->createWriter(
            $fileName,
            ['code', 'entity', 'position', 'is_active', 'stores']
        );

        $select = $this->sql->select(['rating' => 'rating'])
            ->columns(['rating_id', 'rating_code', 'position', 'is_active'])
            ->join(
                ['entity' => 'rating_entity'],
                'entity.entity_id = rating.entity_id',
                ['entity_code']
            )
            ->where(['entity.entity_code' => self::PRODUCT_ENTITY_CODE])
            ->order(['rating.position ASC', 'rating.rating_id ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $ratingId = (int)$row['rating_id'];
            $stores = $storesByRatingId[$ratingId] ?? [];

            $writer->write([
                'code' => (string)$row['rating_code'],
                'entity' => (string)$row['entity_code'],
                'position' => (int)$row['position'],
                'is_active' => (int)$row['is_active'],
                'stores' => implode('|', $stores),
            ]);
        }
    }

    public function exportRatingLabels(string $fileName = 'rating_label.csv'): void
    {
        $writer = $this->csvFactory->createWriter($fileName, ['rating', 'store', 'label']);

        $select = $this->sql->select(['title' => 'rating_title'])
            ->columns(['value'])
            ->join(
                ['rating' => 'rating'],
                'rating.rating_id = title.rating_id',
                ['rating_code']
            )
            ->join(
                ['entity' => 'rating_entity'],
                'entity.entity_id = rating.entity_id',
                []
            )
            ->join(
                ['store' => 'store'],
                'store.store_id = title.store_id',
                ['store_code' => 'code']
            )
            ->where(static function (Where $where): void {
                $where->equalTo('entity.entity_code', self::PRODUCT_ENTITY_CODE);
                $where->greaterThan('store.store_id', 0);
            })
            ->order(['rating.rating_id ASC', 'store.code ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'rating' => (string)$row['rating_code'],
                'store' => (string)$row['store_code'],
                'label' => (string)$row['value'],
            ]);
        }
    }

    /**
     * @param array<int, int|string> $storeIdToCode
     * @return array<int, list<string>>
     */
    private function fetchStoreCodesByRatingId(array $storeIdToCode): array
    {
        $select = $this->sql->select('rating_store')
            ->columns(['rating_id', 'store_id'])
            ->where(static function (Where $where): void {
                $where->greaterThan('store_id', 0);
            })
            ->order(['rating_id ASC', 'store_id ASC']);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $storeId = (int)$row['store_id'];
            if (!isset($storeIdToCode[$storeId])) {
                continue;
            }

            $result[(int)$row['rating_id']][] = (string)$storeIdToCode[$storeId];
        }

        foreach ($result as &$codes) {
            sort($codes);
        }
        unset($codes);

        return $result;
    }
}
