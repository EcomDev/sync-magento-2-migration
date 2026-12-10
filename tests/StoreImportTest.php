<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\DropTableIfExists;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Sql;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StoreImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private StoreImport $import;

    private MagentoEavInfo $eavInfo;

    /** @var list<string> */
    private array $initialSequenceTables = [];

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);
        $this->import = StoreImport::createFromAdapter($this->connection);
        $this->eavInfo = MagentoEavInfo::createFromAdapter($this->connection);
        $this->initialSequenceTables = $this->testDb->listTablesLike('/^sequence_/', $this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|sales_sequence_|inventory_stock_sales_channel$)/', $this->connection),
            $this->connection
        );
    }

    protected function tearDown(): void
    {
        $currentSequenceTables = $this->testDb->listTablesLike('/^sequence_/', $this->connection);
        foreach (array_diff($currentSequenceTables, $this->initialSequenceTables) as $createdTable) {
            $this->connection->getDriver()->getConnection()->execute(
                $this->sql->buildSqlString(new DropTableIfExists($createdTable))
            );
        }

        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsWebsitesGroupsAndStoresWithCircularDefaultPointers(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $groupMap = $this->eavInfo->fetchGroupMap();
        $storeMap = $this->eavInfo->fetchStoreMap();

        $this->assertSame($groupMap['nl_shop_store'], (int)$this->fetchWebsiteRow('nl_shop')['default_group_id']);
        $this->assertSame($storeMap['be_nl'], (int)$this->fetchGroupRow('be_shop_store')['default_store_id']);
        $this->assertArrayHasKey('be_fr', $storeMap);
    }

    #[Test]
    public function preservesPrimaryKeysOnRepeatedStoreImport(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );
        $initialWebsites = $this->eavInfo->fetchDirectWebsiteMap();
        $initialGroups = $this->eavInfo->fetchGroupMap();
        $initialStores = $this->eavInfo->fetchStoreMap();

        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $this->assertSame($initialWebsites, $this->eavInfo->fetchDirectWebsiteMap());
        $this->assertSame($initialGroups, $this->eavInfo->fetchGroupMap());
        $this->assertSame($initialStores, $this->eavInfo->fetchStoreMap());
    }

    #[Test]
    public function ignoresAdminAndZeroGroupRowsDuringStoreImport(): void
    {
        $this->import->importStores(
            [
                ['code' => 'admin', 'name' => 'Mutated Admin', 'sort_order' => 99, 'default_group_code' => '', 'is_default' => 1],
            ],
            [
                ['code' => 'default', 'website_code' => 'admin', 'name' => 'Mutated Zero Group', 'root_category_id' => 2, 'default_store_code' => 'admin'],
            ],
            [
                ['code' => 'admin', 'website_code' => 'admin', 'group_code' => 'default', 'name' => 'Mutated Admin Store', 'sort_order' => 99, 'is_active' => 0],
            ]
        );

        $adminWebsite = $this->fetchWebsiteRow('admin');
        $this->assertSame(0, (int)$adminWebsite['website_id']);
        $this->assertSame('Admin', $adminWebsite['name']);
        $this->assertSame(0, (int)$adminWebsite['is_default']);
    }

    #[Test]
    public function coercesMultipleDefaultWebsitesToSingleDefaultWebsite(): void
    {
        $websites = $this->beneluxWebsites();
        $websites[0]['is_default'] = 1;
        $websites[1]['is_default'] = 1;

        $this->import->importStores($websites, $this->beneluxGroups(), $this->beneluxStores());

        $this->assertSame(1, (int)$this->fetchWebsiteRow('nl_shop')['is_default']);
        $this->assertSame(0, (int)$this->fetchWebsiteRow('be_shop')['is_default']);
        $this->assertSame(1, $this->countDefaultWebsites());
    }

    #[Test]
    public function fallsBackToFirstChildWhenDefaultCodesAreEmpty(): void
    {
        $websites = $this->beneluxWebsites();
        $websites[0]['default_group_code'] = '';
        $websites[1]['default_group_code'] = '';

        $groups = $this->beneluxGroups();
        $groups[0]['default_store_code'] = '';
        $groups[1]['default_store_code'] = '';

        $this->import->importStores($websites, $groups, $this->beneluxStores());

        $groupMap = $this->eavInfo->fetchGroupMap();
        $storeMap = $this->eavInfo->fetchStoreMap();

        $this->assertSame($groupMap['nl_shop_store'], (int)$this->fetchWebsiteRow('nl_shop')['default_group_id']);
        $this->assertSame($groupMap['be_shop_store'], (int)$this->fetchWebsiteRow('be_shop')['default_group_id']);
        $this->assertSame($storeMap['nl'], (int)$this->fetchGroupRow('nl_shop_store')['default_store_id']);
        $this->assertSame($storeMap['be_nl'], (int)$this->fetchGroupRow('be_shop_store')['default_store_id']);
    }

    #[Test]
    public function provisionsSalesSequenceTablesAndMetadataForImportedStores(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $storeMap = $this->eavInfo->fetchStoreMap();
        $nlStoreId = $storeMap['nl'];

        $this->eavInfo->resetTableCache();
        foreach (['order', 'invoice', 'creditmemo', 'shipment'] as $entityType) {
            $tableName = sprintf('sequence_%s_%d', $entityType, $nlStoreId);
            $this->assertTrue($this->eavInfo->hasTable($tableName), "Expected {$tableName} to exist");
        }

        $metaSelect = $this->sql->select(['meta' => 'sales_sequence_meta'])
            ->columns(['entity_type', 'sequence_table'])
            ->join(
                ['profile' => 'sales_sequence_profile'],
                'profile.meta_id = meta.meta_id',
                ['start_value', 'is_active']
            )
            ->where(['meta.store_id' => $nlStoreId])
            ->order('meta.entity_type ASC');
        $metaRows = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($metaSelect)->execute()));
        $this->assertCount(4, $metaRows);
        $this->assertSame(1, (int)$metaRows[0]['is_active']);

        // Re-importing must be idempotent without duplicate sequence metadata
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );
        $metaAfterSelect = $this->sql->select('sales_sequence_meta')
            ->columns(['meta_id'])
            ->where(['store_id' => $nlStoreId]);
        $metaRowsAfter = iterator_to_array($this->sql->prepareStatementForSqlObject($metaAfterSelect)->execute());
        $this->assertCount(4, $metaRowsAfter);
    }

    #[Test]
    public function assignsNewWebsitesToDefaultMsiStockWithoutOverwritingExistingChannels(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $channelSelect = $this->sql->select('inventory_stock_sales_channel')
            ->columns(['code', 'stock_id'])
            ->where([
                'type' => 'website',
                'code' => ['be_shop', 'nl_shop'],
            ])
            ->order('code ASC');
        $rows = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($channelSelect)->execute()));
        $this->assertSame(
            [
                ['code' => 'be_shop', 'stock_id' => 1],
                ['code' => 'nl_shop', 'stock_id' => 1],
            ],
            array_map(
                static fn (array $row): array => ['code' => (string)$row['code'], 'stock_id' => (int)$row['stock_id']],
                $rows
            )
        );
    }

    #[Test]
    public function preservesExistingDefaultWebsiteWhenDeltaOmitsIsDefault(): void
    {
        $defaultSelect = $this->sql->select('store_website')
            ->columns(['code', 'name', 'sort_order'])
            ->where(['is_default' => 1]);
        $existingDefault = array_values(
            iterator_to_array($this->sql->prepareStatementForSqlObject($defaultSelect)->execute())
        )[0];
        $existingDefaultCode = (string)$existingDefault['code'];

        $this->import->importStores(
            [
                ['code' => 'eu_delta', 'name' => 'EU Delta', 'sort_order' => 10, 'default_group_code' => ''],
                [
                    'code' => $existingDefaultCode,
                    'name' => (string)$existingDefault['name'],
                    'sort_order' => (int)$existingDefault['sort_order'],
                    'default_group_code' => '',
                ],
            ],
            [],
            []
        );

        $this->assertSame(1, (int)$this->fetchWebsiteRow($existingDefaultCode)['is_default']);
        $this->assertSame(0, (int)$this->fetchWebsiteRow('eu_delta')['is_default']);
        $this->assertSame(1, $this->countDefaultWebsites());
    }

    /**
     * @return array<int, array<string, int|string>>
     */
    private function beneluxWebsites(): array
    {
        return [
            [
                'code' => 'nl_shop',
                'name' => 'Netherlands Shop',
                'sort_order' => 10,
                'default_group_code' => 'nl_shop_store',
                'is_default' => 1,
            ],
            [
                'code' => 'be_shop',
                'name' => 'Belgium Shop',
                'sort_order' => 20,
                'default_group_code' => 'be_shop_store',
                'is_default' => 0,
            ],
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function beneluxGroups(): array
    {
        return [
            [
                'code' => 'nl_shop_store',
                'website_code' => 'nl_shop',
                'name' => 'Netherlands Store',
                'root_category_id' => '',
                'default_store_code' => 'nl',
            ],
            [
                'code' => 'be_shop_store',
                'website_code' => 'be_shop',
                'name' => 'Belgium Store',
                'root_category_id' => '2',
                'default_store_code' => 'be_nl',
            ],
        ];
    }

    /**
     * @return array<int, array<string, int|string>>
     */
    private function beneluxStores(): array
    {
        return [
            [
                'code' => 'nl',
                'website_code' => 'nl_shop',
                'group_code' => 'nl_shop_store',
                'name' => 'Nederlands',
                'sort_order' => 10,
                'is_active' => 1,
            ],
            [
                'code' => 'be_nl',
                'website_code' => 'be_shop',
                'group_code' => 'be_shop_store',
                'name' => 'België (NL)',
                'sort_order' => 10,
                'is_active' => 1,
            ],
            [
                'code' => 'be_fr',
                'website_code' => 'be_shop',
                'group_code' => 'be_shop_store',
                'name' => 'Belgique (FR)',
                'sort_order' => 20,
                'is_active' => 1,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchWebsiteRow(string $code): array
    {
        $select = $this->sql->select('store_website')
            ->where(['code' => $code]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchGroupRow(string $code): array
    {
        $select = $this->sql->select('store_group')
            ->where(['code' => $code]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return $row;
    }

    private function countDefaultWebsites(): int
    {
        $select = $this->sql->select('store_website')
            ->columns(['count' => new Expression('COUNT(*)')])
            ->where(['is_default' => 1]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['count'];
    }
}
