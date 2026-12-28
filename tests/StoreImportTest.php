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

        $this->assertEquals(
            [
                'nl_default_group_id' => $groupMap['nl_shop_store'],
                'be_default_store_id' => $storeMap['be_nl'],
                'has_be_fr' => true,
            ],
            [
                'nl_default_group_id' => (int)$this->fetchWebsiteRow('nl_shop')['default_group_id'],
                'be_default_store_id' => (int)$this->fetchGroupRow('be_shop_store')['default_store_id'],
                'has_be_fr' => isset($storeMap['be_fr']),
            ]
        );
    }

    #[Test]
    public function preservesPrimaryKeysOnRepeatedStoreImport(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );
        $initial = [
            'websites' => $this->eavInfo->fetchDirectWebsiteMap(),
            'groups' => $this->eavInfo->fetchGroupMap(),
            'stores' => $this->eavInfo->fetchStoreMap(),
        ];

        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $this->assertEquals(
            $initial,
            [
                'websites' => $this->eavInfo->fetchDirectWebsiteMap(),
                'groups' => $this->eavInfo->fetchGroupMap(),
                'stores' => $this->eavInfo->fetchStoreMap(),
            ]
        );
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

        $this->assertEquals(
            ['website_id' => 0, 'name' => 'Admin', 'is_default' => 0],
            [
                'website_id' => (int)$adminWebsite['website_id'],
                'name' => $adminWebsite['name'],
                'is_default' => (int)$adminWebsite['is_default'],
            ]
        );
    }

    #[Test]
    public function coercesMultipleDefaultWebsitesToSingleDefaultWebsite(): void
    {
        $websites = $this->beneluxWebsites();
        $websites[0]['is_default'] = 1;
        $websites[1]['is_default'] = 1;

        $this->import->importStores($websites, $this->beneluxGroups(), $this->beneluxStores());

        $this->assertEquals(
            ['nl_shop' => 1, 'be_shop' => 0, 'default_count' => 1],
            [
                'nl_shop' => (int)$this->fetchWebsiteRow('nl_shop')['is_default'],
                'be_shop' => (int)$this->fetchWebsiteRow('be_shop')['is_default'],
                'default_count' => $this->countDefaultWebsites(),
            ]
        );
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

        $this->assertEquals(
            [
                'nl_default_group' => $groupMap['nl_shop_store'],
                'be_default_group' => $groupMap['be_shop_store'],
                'nl_default_store' => $storeMap['nl'],
                'be_default_store' => $storeMap['be_nl'],
            ],
            [
                'nl_default_group' => (int)$this->fetchWebsiteRow('nl_shop')['default_group_id'],
                'be_default_group' => (int)$this->fetchWebsiteRow('be_shop')['default_group_id'],
                'nl_default_store' => (int)$this->fetchGroupRow('nl_shop_store')['default_store_id'],
                'be_default_store' => (int)$this->fetchGroupRow('be_shop_store')['default_store_id'],
            ]
        );
    }

    #[Test]
    public function provisionsSalesSequenceTablesForImportedStores(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $nlStoreId = $this->eavInfo->fetchStoreMap()['nl'];
        $this->eavInfo->resetTableCache();

        $entityTypes = ['order', 'invoice', 'creditmemo', 'shipment'];
        $existing = [];
        foreach ($entityTypes as $entityType) {
            $existing[$entityType] = $this->eavInfo->hasTable(sprintf('sequence_%s_%d', $entityType, $nlStoreId));
        }

        $this->assertEquals(
            ['order' => true, 'invoice' => true, 'creditmemo' => true, 'shipment' => true],
            $existing
        );
    }

    #[Test]
    public function provisionsSalesSequenceMetadataIdempotently(): void
    {
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );
        $this->import->importStores(
            $this->beneluxWebsites(),
            $this->beneluxGroups(),
            $this->beneluxStores()
        );

        $nlStoreId = $this->eavInfo->fetchStoreMap()['nl'];
        $metaSelect = $this->sql->select(['meta' => 'sales_sequence_meta'])
            ->columns(['entity_type'])
            ->join(
                ['profile' => 'sales_sequence_profile'],
                'profile.meta_id = meta.meta_id',
                ['is_active']
            )
            ->where(['meta.store_id' => $nlStoreId])
            ->order('meta.entity_type ASC');

        $this->assertEquals(
            [
                ['entity_type' => 'creditmemo', 'is_active' => 1],
                ['entity_type' => 'invoice', 'is_active' => 1],
                ['entity_type' => 'order', 'is_active' => 1],
                ['entity_type' => 'shipment', 'is_active' => 1],
            ],
            array_map(
                static fn (array $row): array => [
                    'entity_type' => (string)$row['entity_type'],
                    'is_active' => (int)$row['is_active'],
                ],
                array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($metaSelect)->execute()))
            )
        );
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

        $this->assertEquals(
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

        $this->assertEquals(
            ['existing_default' => 1, 'eu_delta' => 0, 'default_count' => 1],
            [
                'existing_default' => (int)$this->fetchWebsiteRow($existingDefaultCode)['is_default'],
                'eu_delta' => (int)$this->fetchWebsiteRow('eu_delta')['is_default'],
                'default_count' => $this->countDefaultWebsites(),
            ]
        );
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
