<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Log\MemoryLogger;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use League\CLImate\CLImate;
use League\CLImate\Util\Output;
use League\CLImate\Util\Writer\Buffer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ReviewImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private MagentoEavInfo $eavInfo;

    private ProductImport $productImport;

    private CustomerImport $customerImport;

    private RatingImport $ratingImport;

    private ReviewImport $reviewImport;

    private MemoryLogger $logger;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    private RatingExport $ratingExport;

    private ReviewExport $reviewExport;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|catalog_product_|customer_|rating|review)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->eavInfo = MagentoEavInfo::createFromAdapter($this->connection);
        $this->productImport = ProductImport::createFromAdapter($this->connection);
        $this->customerImport = CustomerImport::createFromAdapter($this->connection);
        $this->ratingImport = RatingImport::createFromAdapter($this->connection);
        $this->logger = new MemoryLogger();
        $this->reviewImport = ReviewImport::createFromAdapter(
            $this->connection,
            $this->testDb->createMagentoTwoConnection(),
            $this->logger
        );

        $this->productImport->importProducts([
            ['sku' => 'coffee-beans', 'type' => 'simple', 'set' => 'Default'],
            ['sku' => 'espresso-maker', 'type' => 'simple', 'set' => 'Default'],
        ]);

        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
        $this->ratingExport = RatingExport::createFromAdapter($this->connection, $this->csvFactory);
        $this->reviewExport = ReviewExport::createFromAdapter($this->connection, $this->csvFactory);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsApprovedProductReviewWithRatingsAndStoreScopes(): void
    {
        $this->reviewImport->importReviews([
            [
                'key' => 'rev-coffee-1',
                'sku' => 'coffee-beans',
                'stores' => 'us_en|eu_en',
                'status' => 'approved',
                'created_at' => '2026-05-10 14:30:00',
                'nickname' => 'Alice',
                'title' => 'Rich aroma',
                'detail' => 'Best espresso roast we tried.',
                'ratings' => 'quality:5|Value:4|PRICE:5',
                'customer_email' => '',
            ],
        ]);

        $storeMap = $this->eavInfo->fetchStoreMap();
        $expectedStores = [0, $storeMap['us_en'], $storeMap['eu_en']];
        sort($expectedStores);

        $reviewId = $this->fetchReviewIdByKey('rev-coffee-1');
        $detail = $this->fetchReviewDetail($reviewId);

        $this->assertEquals(
            [
                'store_id' => min($storeMap['us_en'], $storeMap['eu_en']),
                'nickname' => 'Alice',
                'title' => 'Rich aroma',
                'detail' => 'Best espresso roast we tried.',
                'customer_id' => null,
                'stores' => $expectedStores,
                'votes' => [
                    ['rating_code' => 'Quality', 'value' => 5, 'percent' => 100, 'customer_id' => 0, 'remote_ip' => '127.0.0.1', 'remote_ip_long' => 2130706433],
                    ['rating_code' => 'Value', 'value' => 4, 'percent' => 80, 'customer_id' => 0, 'remote_ip' => '127.0.0.1', 'remote_ip_long' => 2130706433],
                    ['rating_code' => 'Price', 'value' => 5, 'percent' => 100, 'customer_id' => 0, 'remote_ip' => '127.0.0.1', 'remote_ip_long' => 2130706433],
                ],
            ],
            [
                'store_id' => (int)$detail['store_id'],
                'nickname' => $detail['nickname'],
                'title' => $detail['title'],
                'detail' => $detail['detail'],
                'customer_id' => $detail['customer_id'],
                'stores' => $this->fetchReviewStores($reviewId),
                'votes' => $this->fetchReviewVotes($reviewId),
            ]
        );
    }

    #[Test]
    public function updatesExistingReviewIdempotentlyByKeyWithoutDuplicatingDetailsOrVotes(): void
    {
        $this->reviewImport->importReviews([
            [
                'key' => 'rev-coffee-1',
                'sku' => 'coffee-beans',
                'stores' => 'us_en|eu_en',
                'status' => 'approved',
                'created_at' => '2026-05-10 14:30:00',
                'nickname' => 'Alice',
                'title' => 'Initial title',
                'detail' => 'Initial body',
                'ratings' => 'Quality:4|Value:3',
                'customer_email' => '',
            ],
        ]);
        $initialReviewId = $this->fetchReviewIdByKey('rev-coffee-1');
        $initialDetailId = (int)$this->fetchReviewDetail($initialReviewId)['detail_id'];

        $this->reviewImport->importReviews([
            [
                'key' => 'rev-coffee-1',
                'sku' => 'coffee-beans',
                'stores' => 'uk_en',
                'status' => 'approved',
                'created_at' => '2026-05-10 14:30:00',
                'nickname' => 'Alice',
                'title' => 'Updated title',
                'detail' => 'Updated body',
                'ratings' => 'Quality:5',
                'customer_email' => '',
            ],
        ]);

        $storeMap = $this->eavInfo->fetchStoreMap();
        $updatedDetail = $this->fetchReviewDetail($initialReviewId);

        $this->assertEquals(
            [
                'review_id' => $initialReviewId,
                'detail_id' => $initialDetailId,
                'detail_count' => 1,
                'title' => 'Updated title',
                'stores' => [0, $storeMap['uk_en']],
                'votes' => [
                    ['rating_code' => 'Quality', 'value' => 5, 'percent' => 100, 'customer_id' => 0, 'remote_ip' => '127.0.0.1', 'remote_ip_long' => 2130706433],
                ],
            ],
            [
                'review_id' => $this->fetchReviewIdByKey('rev-coffee-1'),
                'detail_id' => (int)$updatedDetail['detail_id'],
                'detail_count' => $this->countRows('review_detail', ['review_id' => $initialReviewId]),
                'title' => $updatedDetail['title'],
                'stores' => $this->fetchReviewStores($initialReviewId),
                'votes' => $this->fetchReviewVotes($initialReviewId),
            ]
        );
    }

    #[Test]
    public function derivesDeterministicKeyWhenKeyColumnIsEmpty(): void
    {
        $row = [
            'key' => '',
            'sku' => 'coffee-beans',
            'stores' => 'us_en',
            'status' => 'approved',
            'created_at' => '2026-05-11 08:00:00',
            'nickname' => 'Bob',
            'title' => 'Great roast',
            'detail' => 'Smooth finish',
            'ratings' => 'Quality:5',
            'customer_email' => '',
        ];

        $this->reviewImport->importReviews([$row]);
        $this->reviewImport->importReviews([$row]);

        $expectedKey = hash('sha256', 'coffee-beans|us_en|2026-05-11 08:00:00|Bob|Great roast');

        $this->assertEquals(
            ['review_count' => 1, 'has_derived_key' => true],
            [
                'review_count' => $this->countRows('review'),
                'has_derived_key' => $this->fetchReviewIdByKey($expectedKey) > 0,
            ]
        );
    }

    #[Test]
    public function linksReviewToCustomerByEmailAndLeavesGuestNull(): void
    {
        $this->customerImport->importCustomers([
            [
                'email' => 'alice@example.com',
                'website' => 'us',
                'store' => 'us_en',
                'firstname' => 'Alice',
                'lastname' => 'Roaster',
                'group' => 'General',
                'prefix' => '',
                'middlename' => '',
                'suffix' => '',
                'dob' => '',
                'taxvat' => '',
                'gender' => '',
                'password_hash' => '',
            ],
        ]);
        $customerId = $this->fetchCustomerIdByEmail('alice@example.com');

        $this->reviewImport->importReviews([
            [
                'key' => 'rev-customer',
                'sku' => 'coffee-beans',
                'stores' => 'us_en',
                'status' => '1',
                'created_at' => '2026-05-12 09:00:00',
                'nickname' => 'Alice',
                'title' => 'Verified buyer',
                'detail' => 'Bought twice already.',
                'ratings' => 'Quality:5',
                'customer_email' => 'alice@example.com',
            ],
            [
                'key' => 'rev-guest',
                'sku' => 'coffee-beans',
                'stores' => 'us_en',
                'status' => 'approved',
                'created_at' => '2026-05-12 10:00:00',
                'nickname' => 'Guest',
                'title' => 'Quick review',
                'detail' => 'Good flavor.',
                'ratings' => 'Quality:4',
                'customer_email' => '',
            ],
        ]);

        $customerReviewId = $this->fetchReviewIdByKey('rev-customer');
        $guestReviewId = $this->fetchReviewIdByKey('rev-guest');

        $this->assertEquals(
            [
                'customer_detail_id' => $customerId,
                'customer_vote_id' => $customerId,
                'guest_detail_id' => null,
                'guest_vote_id' => 0,
            ],
            [
                'customer_detail_id' => (int)$this->fetchReviewDetail($customerReviewId)['customer_id'],
                'customer_vote_id' => $this->fetchReviewVotes($customerReviewId)[0]['customer_id'],
                'guest_detail_id' => $this->fetchReviewDetail($guestReviewId)['customer_id'],
                'guest_vote_id' => $this->fetchReviewVotes($guestReviewId)[0]['customer_id'],
            ]
        );
    }

    #[Test]
    public function skipsReviewsForUnknownProductSkuWithWarning(): void
    {
        $this->reviewImport->importReviews([
            [
                'key' => 'rev-missing-sku',
                'sku' => 'does-not-exist',
                'stores' => 'us_en',
                'status' => 'approved',
                'created_at' => '2026-05-12 11:00:00',
                'nickname' => 'Ghost',
                'title' => 'Missing product',
                'detail' => 'Should be skipped',
                'ratings' => 'Quality:5',
                'customer_email' => '',
            ],
        ]);

        $this->assertEquals(
            ['review_count' => 0, 'warning_count' => 1],
            [
                'review_count' => $this->countRows('review'),
                'warning_count' => count($this->logger->warnings()),
            ]
        );
    }

    #[Test]
    public function recomputesVoteAggregatesAndExcludesPendingReviewsFromEntitySummary(): void
    {
        $this->reviewImport->importReviews([
            [
                'key' => 'rev-approved-1',
                'sku' => 'coffee-beans',
                'stores' => 'us_en|eu_en',
                'status' => 'approved',
                'created_at' => '2026-05-10 10:00:00',
                'nickname' => 'Alice',
                'title' => 'Excellent',
                'detail' => 'Five stars.',
                'ratings' => 'Quality:5|Value:4',
                'customer_email' => '',
            ],
            [
                'key' => 'rev-approved-2',
                'sku' => 'coffee-beans',
                'stores' => 'us_en',
                'status' => '1',
                'created_at' => '2026-05-10 11:00:00',
                'nickname' => 'Bob',
                'title' => 'Solid',
                'detail' => 'Three stars.',
                'ratings' => 'Quality:3|Value:4',
                'customer_email' => '',
            ],
            [
                'key' => 'rev-pending',
                'sku' => 'coffee-beans',
                'stores' => 'us_en|eu_en',
                'status' => 'pending',
                'created_at' => '2026-05-10 12:00:00',
                'nickname' => 'Charlie',
                'title' => 'Awaiting moderation',
                'detail' => 'One star pending.',
                'ratings' => 'Quality:1',
                'customer_email' => '',
            ],
        ]);

        $storeMap = $this->eavInfo->fetchStoreMap();
        $productId = $this->fetchProductId('coffee-beans');

        $this->assertEquals(
            [
                'summary' => [
                    $storeMap['us_en'] => ['reviews_count' => 2, 'rating_summary' => 80],
                    $storeMap['eu_en'] => ['reviews_count' => 1, 'rating_summary' => 90],
                ],
                'quality_aggregates' => [
                    0 => ['vote_count' => 3, 'vote_value_sum' => 9, 'percent' => 60, 'percent_approved' => 80],
                    $storeMap['us_en'] => ['vote_count' => 3, 'vote_value_sum' => 9, 'percent' => 60, 'percent_approved' => 80],
                    $storeMap['eu_en'] => ['vote_count' => 2, 'vote_value_sum' => 6, 'percent' => 60, 'percent_approved' => 100],
                ],
            ],
            [
                'summary' => $this->fetchReviewEntitySummary($productId),
                'quality_aggregates' => $this->fetchVoteAggregates($productId, 'Quality'),
            ]
        );
    }

    #[Test]
    public function removesSummaryRowWhenApprovedReviewChangesToNotApproved(): void
    {
        $row = [
            'key' => 'rev-moderated',
            'sku' => 'espresso-maker',
            'stores' => 'us_en',
            'status' => 'approved',
            'created_at' => '2026-05-10 10:00:00',
            'nickname' => 'Dana',
            'title' => 'Initially approved',
            'detail' => 'Later rejected.',
            'ratings' => 'Quality:5',
            'customer_email' => '',
        ];
        $this->reviewImport->importReviews([$row]);

        $row['status'] = 'not_approved';
        $this->reviewImport->importReviews([$row]);

        $productId = $this->fetchProductId('espresso-maker');

        $this->assertEquals([], $this->fetchReviewEntitySummary($productId));
    }

    #[Test]
    public function roundTripsRatingsLabelsAndReviewsThroughExportAndImport(): void
    {
        $this->ratingImport->importRatings([
            ['code' => 'Quality', 'entity' => 'product', 'position' => '0', 'is_active' => '1', 'stores' => 'us_en|eu_en'],
            ['code' => 'Durability', 'entity' => 'product', 'position' => '3', 'is_active' => '1', 'stores' => 'us_en|eu_en'],
        ]);
        $this->ratingImport->importRatingLabels([
            ['rating' => 'Durability', 'store' => 'eu_en', 'label' => 'Haltbarkeit'],
        ]);
        $this->reviewImport->importReviews([
            [
                'key' => 'rev-roundtrip',
                'sku' => 'coffee-beans',
                'stores' => 'us_en|eu_en',
                'status' => 'approved',
                'created_at' => '2026-05-15 16:00:00',
                'nickname' => 'Elena',
                'title' => 'Round trip',
                'detail' => 'Consistent across export and import.',
                'ratings' => 'Quality:5|Durability:4',
                'customer_email' => '',
            ],
        ]);

        $this->ratingExport->exportRatings();
        $this->ratingExport->exportRatingLabels();
        $this->reviewExport->exportReviews();

        $exportedReviews = iterator_to_array($this->csvFactory->createReader('product_review.csv'));

        $this->ratingImport->importRatings($this->csvFactory->createReader('rating.csv'));
        $this->ratingImport->importRatingLabels($this->csvFactory->createReader('rating_label.csv'));
        $this->reviewImport->importReviews($this->csvFactory->createReader('product_review.csv'));

        $reExportDir = TestDirectory::create();
        $reExportCsv = new CsvFactory($reExportDir->resolvePath(''));
        ReviewExport::createFromAdapter($this->connection, $reExportCsv)->exportReviews();

        $this->assertEquals(
            [
                'first_export' => [
                    [
                        'key' => 'rev-roundtrip',
                        'sku' => 'coffee-beans',
                        'stores' => 'eu_en|us_en',
                        'status' => 'approved',
                        'created_at' => '2026-05-15 16:00:00',
                        'nickname' => 'Elena',
                        'title' => 'Round trip',
                        'detail' => 'Consistent across export and import.',
                        'ratings' => 'Quality:5|Durability:4',
                        'customer_email' => '',
                    ],
                ],
                're_export' => $exportedReviews,
            ],
            [
                'first_export' => $exportedReviews,
                're_export' => iterator_to_array($reExportCsv->createReader('product_review.csv')),
            ]
        );
    }

    #[Test]
    public function runsStandaloneReviewsOnlyCliStageForImportAndExport(): void
    {
        $inputDir = TestDirectory::create();
        $inputCsv = new CsvFactory($inputDir->resolvePath(''));

        $ratingWriter = $inputCsv->createWriter('rating.csv', ['code', 'entity', 'position', 'is_active', 'stores']);
        $ratingWriter->write(['code' => 'Craftsmanship', 'entity' => 'product', 'position' => '4', 'is_active' => '1', 'stores' => 'all']);
        unset($ratingWriter);

        $labelWriter = $inputCsv->createWriter('rating_label.csv', ['rating', 'store', 'label']);
        $labelWriter->write(['rating' => 'Craftsmanship', 'store' => 'eu_en', 'label' => 'Verarbeitung']);
        unset($labelWriter);

        $reviewWriter = $inputCsv->createWriter(
            'product_review.csv',
            ['key', 'sku', 'stores', 'status', 'created_at', 'nickname', 'title', 'detail', 'ratings', 'customer_email']
        );
        $reviewWriter->write([
            'key' => 'cli-rev-1',
            'sku' => 'coffee-beans',
            'stores' => 'us_en',
            'status' => 'approved',
            'created_at' => '2026-06-01 12:00:00',
            'nickname' => 'CLI User',
            'title' => 'CLI review',
            'detail' => 'Imported via --reviews-only',
            'ratings' => 'Craftsmanship:5',
            'customer_email' => '',
        ]);
        unset($reviewWriter);

        $settings = $this->testDb->getCleanSettings();
        $hostWithPort = $settings->host . ':' . $settings->port;

        ImportApplication::create()->run(
            $this->createSilentCli(),
            [
                'ecomdev-import',
                '-h', $hostWithPort,
                '-u', $settings->user,
                '-p', $settings->password,
                '--reviews-only',
                $settings->database,
                $inputDir->resolvePath(''),
            ]
        );

        $outputDir = TestDirectory::create();
        ExportApplication::create()->run(
            $this->createSilentCli(),
            [
                'ecomdev-export',
                '-h', $hostWithPort,
                '-u', $settings->user,
                '-p', $settings->password,
                '--reviews-only',
                $settings->database,
                $outputDir->resolvePath(''),
            ]
        );

        $outputCsv = new CsvFactory($outputDir->resolvePath(''));

        $this->assertEquals(
            [
                'has_product_csv' => false,
                'labels' => [
                    ['rating' => 'Craftsmanship', 'store' => 'eu_en', 'label' => 'Verarbeitung'],
                ],
                'reviews' => [
                    [
                        'key' => 'cli-rev-1',
                        'sku' => 'coffee-beans',
                        'stores' => 'us_en',
                        'status' => 'approved',
                        'created_at' => '2026-06-01 12:00:00',
                        'nickname' => 'CLI User',
                        'title' => 'CLI review',
                        'detail' => 'Imported via --reviews-only',
                        'ratings' => 'Craftsmanship:5',
                        'customer_email' => '',
                    ],
                ],
            ],
            [
                'has_product_csv' => $outputCsv->hasFile('product.csv'),
                'labels' => iterator_to_array($outputCsv->createReader('rating_label.csv')),
                'reviews' => iterator_to_array($outputCsv->createReader('product_review.csv')),
            ]
        );
    }

    private function createSilentCli(): CLImate
    {
        $output = new Output();
        $output->add('buffer', new Buffer());
        $output->defaultTo('buffer');

        $cli = new CLImate();
        $cli->setOutput($output);

        return $cli;
    }

    private function fetchReviewIdByKey(string $key): int
    {
        $select = $this->sql->select(ReviewImport::REVIEW_MAP_TABLE)
            ->columns(['review_id'])
            ->where(['review_key' => $key]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['review_id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchReviewDetail(int $reviewId): array
    {
        $select = $this->sql->select('review_detail')
            ->where(['review_id' => $reviewId]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * @return list<int>
     */
    private function fetchReviewStores(int $reviewId): array
    {
        $select = $this->sql->select('review_store')
            ->columns(['store_id'])
            ->where(['review_id' => $reviewId])
            ->order('store_id ASC');

        return array_map(
            static fn (array $row): int => (int)$row['store_id'],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }

    /**
     * @return list<array{rating_code: string, value: int, percent: int, customer_id: int, remote_ip: string, remote_ip_long: int}>
     */
    private function fetchReviewVotes(int $reviewId): array
    {
        $select = $this->sql->select(['vote' => 'rating_option_vote'])
            ->columns(['value', 'percent', 'customer_id', 'remote_ip', 'remote_ip_long'])
            ->join(['rating' => 'rating'], 'rating.rating_id = vote.rating_id', ['rating_code'])
            ->where(['vote.review_id' => $reviewId])
            ->order('vote.rating_id ASC');

        return array_map(
            static fn (array $row): array => [
                'rating_code' => (string)$row['rating_code'],
                'value' => (int)$row['value'],
                'percent' => (int)$row['percent'],
                'customer_id' => (int)$row['customer_id'],
                'remote_ip' => (string)$row['remote_ip'],
                'remote_ip_long' => (int)$row['remote_ip_long'],
            ],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }

    /**
     * @return array<int, array{reviews_count: int, rating_summary: int}>
     */
    private function fetchReviewEntitySummary(int $productId): array
    {
        $select = $this->sql->select('review_entity_summary')
            ->columns(['store_id', 'reviews_count', 'rating_summary'])
            ->where(['entity_type' => 1, 'entity_pk_value' => $productId])
            ->order('store_id ASC');

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(int)$row['store_id']] = [
                'reviews_count' => (int)$row['reviews_count'],
                'rating_summary' => (int)$row['rating_summary'],
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array{vote_count: int, vote_value_sum: int, percent: int, percent_approved: int}>
     */
    private function fetchVoteAggregates(int $productId, string $ratingCode): array
    {
        $select = $this->sql->select(['agg' => 'rating_option_vote_aggregated'])
            ->columns(['store_id', 'vote_count', 'vote_value_sum', 'percent', 'percent_approved'])
            ->join(['rating' => 'rating'], 'rating.rating_id = agg.rating_id', [])
            ->where([
                'agg.entity_pk_value' => $productId,
                'rating.rating_code' => $ratingCode,
            ])
            ->order('agg.store_id ASC');

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(int)$row['store_id']] = [
                'vote_count' => (int)$row['vote_count'],
                'vote_value_sum' => (int)$row['vote_value_sum'],
                'percent' => (int)$row['percent'],
                'percent_approved' => (int)$row['percent_approved'],
            ];
        }

        return $result;
    }

    private function fetchProductId(string $sku): int
    {
        $select = $this->sql->select('catalog_product_entity')
            ->columns(['entity_id'])
            ->where(['sku' => $sku]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['entity_id'];
    }

    private function fetchCustomerIdByEmail(string $email): int
    {
        $select = $this->sql->select('customer_entity')
            ->columns(['entity_id'])
            ->where(['email' => $email]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['entity_id'];
    }

    /**
     * @param array<string, mixed> $where
     */
    private function countRows(string $table, array $where = []): int
    {
        $select = $this->sql->select($table)->columns(['*']);
        if ($where) {
            $select->where($where);
        }

        return count(iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute()));
    }
}
