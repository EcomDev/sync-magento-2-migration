<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RatingImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private MagentoEavInfo $eavInfo;

    private RatingImport $ratingImport;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    private RatingExport $ratingExport;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|rating)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->eavInfo = MagentoEavInfo::createFromAdapter($this->connection);
        $this->ratingImport = RatingImport::createFromAdapter($this->connection);
        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
        $this->ratingExport = RatingExport::createFromAdapter($this->connection, $this->csvFactory);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function updatesBuiltInRatingVisibilityAndPositionForAllActiveStores(): void
    {
        $this->ratingImport->importRatings([
            ['code' => 'Quality', 'entity' => 'product', 'position' => '0', 'is_active' => '1', 'stores' => 'all'],
            ['code' => 'Value', 'entity' => 'product', 'position' => '1', 'is_active' => '1', 'stores' => 'us_en|eu_en'],
            ['code' => 'Price', 'entity' => 'product', 'position' => '2', 'is_active' => '0', 'stores' => 'uk_en'],
        ]);

        $storeMap = $this->eavInfo->fetchActiveStoreMap();
        $allStoreIds = array_values($storeMap);
        sort($allStoreIds);

        $valueStoreIds = [$storeMap['us_en'], $storeMap['eu_en']];
        sort($valueStoreIds);

        $this->assertEquals(
            [
                'Quality' => ['position' => 0, 'is_active' => 1, 'stores' => $allStoreIds],
                'Value' => ['position' => 1, 'is_active' => 1, 'stores' => $valueStoreIds],
                'Price' => ['position' => 2, 'is_active' => 0, 'stores' => [$storeMap['uk_en']]],
            ],
            [
                'Quality' => $this->fetchRatingSummary('Quality'),
                'Value' => $this->fetchRatingSummary('Value'),
                'Price' => $this->fetchRatingSummary('Price'),
            ]
        );
    }

    #[Test]
    public function createsCustomRatingWithFiveStandardOptions(): void
    {
        $this->ratingImport->importRatings([
            ['code' => 'Durability', 'entity' => 'product', 'position' => '3', 'is_active' => '1', 'stores' => 'us_en'],
        ]);

        $ratingId = $this->fetchRatingId('Durability');

        $this->assertEquals(
            [
                ['code' => '1', 'value' => 1, 'position' => 1],
                ['code' => '2', 'value' => 2, 'position' => 2],
                ['code' => '3', 'value' => 3, 'position' => 3],
                ['code' => '4', 'value' => 4, 'position' => 4],
                ['code' => '5', 'value' => 5, 'position' => 5],
            ],
            $this->fetchRatingOptions($ratingId)
        );
    }

    #[Test]
    public function ignoresNonProductEntityRatings(): void
    {
        $this->ratingImport->importRatings([
            ['code' => 'ReviewHelpfulness', 'entity' => 'review', 'position' => '1', 'is_active' => '1', 'stores' => 'all'],
        ]);

        $select = $this->sql->select('rating')
            ->columns(['rating_id'])
            ->where(['rating_code' => 'ReviewHelpfulness']);

        $this->assertFalse($this->sql->prepareStatementForSqlObject($select)->execute()->current());
    }

    #[Test]
    public function replacesRatingStoreBindingsOnReImportWithoutDuplicatingOptions(): void
    {
        $this->ratingImport->importRatings([
            ['code' => 'Durability', 'entity' => 'product', 'position' => '3', 'is_active' => '1', 'stores' => 'us_en|eu_en'],
        ]);
        $initialRatingId = $this->fetchRatingId('Durability');

        $this->ratingImport->importRatings([
            ['code' => 'Durability', 'entity' => 'product', 'position' => '5', 'is_active' => '1', 'stores' => 'uk_en'],
        ]);

        $storeMap = $this->eavInfo->fetchStoreMap();

        $this->assertEquals(
            [
                'rating_id' => $initialRatingId,
                'position' => 5,
                'option_count' => 5,
                'stores' => [$storeMap['uk_en']],
            ],
            [
                'rating_id' => $this->fetchRatingId('Durability'),
                'position' => $this->fetchRatingSummary('Durability')['position'],
                'option_count' => count($this->fetchRatingOptions($initialRatingId)),
                'stores' => $this->fetchRatingSummary('Durability')['stores'],
            ]
        );
    }

    #[Test]
    public function importsAndUpdatesLocalizedRatingLabels(): void
    {
        $this->ratingImport->importRatingLabels([
            ['rating' => 'Quality', 'store' => 'eu_en', 'label' => 'Qualität'],
            ['rating' => 'Price', 'store' => 'eu_en', 'label' => 'Preis'],
        ]);

        $this->ratingImport->importRatingLabels([
            ['rating' => 'Quality', 'store' => 'eu_en', 'label' => 'Produktqualität'],
        ]);

        $this->assertEquals(
            [
                ['rating' => 'Quality', 'store' => 'eu_en', 'label' => 'Produktqualität'],
                ['rating' => 'Price', 'store' => 'eu_en', 'label' => 'Preis'],
            ],
            $this->fetchRatingLabels()
        );
    }

    #[Test]
    public function exportsRatingsAndLocalizedLabelsToCsv(): void
    {
        $this->ratingImport->importRatings([
            ['code' => 'Quality', 'entity' => 'product', 'position' => '0', 'is_active' => '1', 'stores' => 'us_en|eu_en'],
            ['code' => 'Durability', 'entity' => 'product', 'position' => '3', 'is_active' => '1', 'stores' => 'uk_en'],
        ]);
        $this->ratingImport->importRatingLabels([
            ['rating' => 'Quality', 'store' => 'eu_en', 'label' => 'Qualität'],
            ['rating' => 'Durability', 'store' => 'uk_en', 'label' => 'Build Quality'],
        ]);

        $this->ratingExport->exportRatings();
        $this->ratingExport->exportRatingLabels();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('rating.csv')),
            $this->logicalAnd(
                $this->containsEqual([
                    'code' => 'Quality',
                    'entity' => 'product',
                    'position' => '0',
                    'is_active' => '1',
                    'stores' => 'eu_en|us_en',
                ]),
                $this->containsEqual([
                    'code' => 'Durability',
                    'entity' => 'product',
                    'position' => '3',
                    'is_active' => '1',
                    'stores' => 'uk_en',
                ])
            )
        );
        $this->assertEquals(
            [
                ['rating' => 'Quality', 'store' => 'eu_en', 'label' => 'Qualität'],
                ['rating' => 'Durability', 'store' => 'uk_en', 'label' => 'Build Quality'],
            ],
            iterator_to_array($this->csvFactory->createReader('rating_label.csv'))
        );
    }

    private function fetchRatingId(string $code): int
    {
        $select = $this->sql->select('rating')
            ->columns(['rating_id'])
            ->where(['rating_code' => $code]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['rating_id'];
    }

    /**
     * @return array{position: int, is_active: int, stores: list<int>}
     */
    private function fetchRatingSummary(string $code): array
    {
        $select = $this->sql->select('rating')
            ->columns(['rating_id', 'position', 'is_active'])
            ->where(['rating_code' => $code]);
        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        $ratingId = (int)$row['rating_id'];
        $storeSelect = $this->sql->select('rating_store')
            ->columns(['store_id'])
            ->where(['rating_id' => $ratingId])
            ->order('store_id ASC');

        $stores = array_map(
            static fn (array $storeRow): int => (int)$storeRow['store_id'],
            iterator_to_array($this->sql->prepareStatementForSqlObject($storeSelect)->execute())
        );

        return [
            'position' => (int)$row['position'],
            'is_active' => (int)$row['is_active'],
            'stores' => $stores,
        ];
    }

    /**
     * @return list<array{code: string, value: int, position: int}>
     */
    private function fetchRatingOptions(int $ratingId): array
    {
        $select = $this->sql->select('rating_option')
            ->columns(['code', 'value', 'position'])
            ->where(['rating_id' => $ratingId])
            ->order('position ASC');

        return array_map(
            static fn (array $row): array => [
                'code' => (string)$row['code'],
                'value' => (int)$row['value'],
                'position' => (int)$row['position'],
            ],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }

    /**
     * @return list<array{rating: string, store: string, label: string}>
     */
    private function fetchRatingLabels(): array
    {
        $select = $this->sql->select(['title' => 'rating_title'])
            ->columns(['label' => 'value'])
            ->join(['rating' => 'rating'], 'rating.rating_id = title.rating_id', ['rating' => 'rating_code'])
            ->join(['store' => 'store'], 'store.store_id = title.store_id', ['store' => 'code'])
            ->order(['rating.rating_id ASC', 'store.code ASC']);

        return array_values(iterator_to_array(
            $this->sql->prepareStatementForSqlObject($select)->execute()
        ));
    }
}
