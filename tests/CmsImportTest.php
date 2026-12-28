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

class CmsImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private CmsImport $cmsImport;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    private CmsExport $cmsExport;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);

        $this->testDb->createSnapshot(
            $this->testDb->listTablesLike('/^(store|cms_|catalog_category_|url_)/', $this->connection),
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);

        $this->cmsImport = CmsImport::createFromAdapter($this->connection);
        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
        $this->cmsExport = CmsExport::createFromAdapter($this->connection, $this->csvFactory);
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsMultiStoreSameIdentifierCmsPagesWithoutClobberingDefaultHome(): void
    {
        $this->cmsImport->importPages($this->localizedHomePages());

        $this->assertCount(3, $this->fetchPageIdsByIdentifier('home'));
    }

    #[Test]
    public function updatesExistingCmsPagesInPlaceWithoutDuplicatingRows(): void
    {
        $this->cmsImport->importPages($this->localizedHomePages());
        $initialPageIds = $this->fetchPageIdsByIdentifier('home');

        $updated = $this->localizedHomePages();
        $updated[0]['title'] = 'Home (EN Updated)';
        $this->cmsImport->importPages($updated);

        $this->assertEquals(
            ['ids' => $initialPageIds, 'title' => 'Home (EN Updated)'],
            ['ids' => $this->fetchPageIdsByIdentifier('home'), 'title' => $this->fetchPageTitleByKey('home_en')]
        );
    }

    #[Test]
    public function importsMultiStoreSameIdentifierCmsBlocks(): void
    {
        $this->cmsImport->importBlocks($this->localizedCoffeeHeroBlocks());

        $this->assertCount(2, $this->fetchBlockIdsByIdentifier('hero_coffee'));
    }

    #[Test]
    public function updatesExistingCmsBlocksInPlaceWithoutDuplicatingRows(): void
    {
        $this->cmsImport->importBlocks($this->localizedCoffeeHeroBlocks());
        $initialBlockIds = $this->fetchBlockIdsByIdentifier('hero_coffee');

        $updated = $this->localizedCoffeeHeroBlocks();
        $updated[1]['content'] = '<div>Coffee EU Updated</div>';
        $this->cmsImport->importBlocks($updated);

        $this->assertEquals(
            ['ids' => $initialBlockIds, 'content' => '<div>Coffee EU Updated</div>'],
            ['ids' => $this->fetchBlockIdsByIdentifier('hero_coffee'), 'content' => $this->fetchBlockContentByKey('hero_coffee_eu')]
        );
    }

    #[Test]
    public function resolvesCategoryPlaceholdersInCmsBlockContent(): void
    {
        $this->importCoffeeCategories();
        $espressoEntityId = $this->fetchMappedCategoryEntityId('cat_espresso');

        $this->cmsImport->importBlocks([
            [
                'key' => 'hero_widget',
                'identifier' => 'hero_widget',
                'stores' => 'us_en',
                'title' => 'Hero Widget',
                'content' => '{{widget type="Magento\\CatalogWidget\\Block\\Product\\ProductsList" category_id="%category_id:cat_espresso%"}}',
                'is_active' => '1',
            ],
        ]);

        $this->assertThat(
            $this->fetchBlockContentByKey('hero_widget'),
            $this->stringContains('category_id="' . $espressoEntityId . '"')
        );
    }

    #[Test]
    public function resolvesCategoryPlaceholdersInCmsPageContent(): void
    {
        $this->importCoffeeCategories();
        $coffeeEntityId = $this->fetchMappedCategoryEntityId('cat_coffee');
        $espressoEntityId = $this->fetchMappedCategoryEntityId('cat_espresso');

        $this->cmsImport->importPages([
            [
                'key' => 'coffee_guide',
                'identifier' => 'coffee-guide',
                'stores' => 'us_en',
                'title' => 'Coffee Guide',
                'page_layout' => '1column',
                'content_heading' => 'Coffee Guide',
                'content' => 'Featured: %category_id:cat_coffee% / %category_id:cat_espresso%',
                'meta_title' => 'Coffee Guide',
                'meta_description' => 'Guide',
                'is_active' => '1',
            ],
        ]);

        $this->assertEquals(
            sprintf('Featured: %d / %d', $coffeeEntityId, $espressoEntityId),
            $this->fetchPageContentByKey('coffee_guide')
        );
    }

    #[Test]
    public function fallsBackToRootCategoryWhenPlaceholderCategoryIsUnmapped(): void
    {
        $this->cmsImport->importBlocks([
            [
                'key' => 'fallback_block',
                'identifier' => 'fallback_block',
                'stores' => 'eu_en',
                'title' => 'Fallback Block',
                'content' => 'Fallback category %category_id:missing_cat%',
                'is_active' => '1',
            ],
        ]);

        $this->assertEquals('Fallback category 2', $this->fetchBlockContentByKey('fallback_block'));
    }

    #[Test]
    public function resolvesCategoryLandingPageIdentifiersPerStoreInFullPipeline(): void
    {
        $csvDirectory = $this->createCategoryAndCmsCsvDirectory();

        (new ImportFactory())->create($csvDirectory->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $coffeeEntityId = $this->fetchMappedCategoryEntityId('cat_coffee');
        $usBlockId = $this->fetchBlockIdByKey('hero_coffee_us');
        $euBlockId = $this->fetchBlockIdByKey('hero_coffee_eu');
        $storeMap = MagentoEavInfo::createFromAdapter($this->connection)->fetchStoreMap();

        $this->assertEquals(
            [
                0 => $usBlockId,
                $storeMap['us_en'] => $usBlockId,
                $storeMap['eu_en'] => $euBlockId,
            ],
            $this->fetchCategoryLandingPageValues($coffeeEntityId)
        );
    }

    #[Test]
    public function preservesNumericLandingPageBlockIdForBackwardCompatibility(): void
    {
        $this->importCoffeeCategories();
        $this->cmsImport->importBlocks($this->localizedCoffeeHeroBlocks());
        $euBlockId = $this->fetchBlockIdByKey('hero_coffee_eu');
        $categoryImport = CategoryImport::createFromAdapter(
            $this->connection,
            $this->testDb->createMagentoTwoConnection()
        );

        $categoryImport->importCategoryAttributes([
            ['id' => 'cat_coffee', 'attribute' => 'landing_page', 'store' => '', 'value' => (string)$euBlockId],
        ]);

        $coffeeEntityId = $this->fetchMappedCategoryEntityId('cat_coffee');
        $this->assertEquals([0 => $euBlockId], $this->fetchCategoryLandingPageValues($coffeeEntityId));
    }

    #[Test]
    public function exportsCmsPagesToCsv(): void
    {
        $csvDirectory = $this->createCategoryAndCmsCsvDirectory();
        (new ImportFactory())->create($csvDirectory->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $this->cmsExport->exportPages();

        $this->assertThat(
            array_column(iterator_to_array($this->csvFactory->createReader('cms_page.csv')), null, 'key'),
            $this->arrayHasKey('coffee_guide_us')
        );
    }

    #[Test]
    public function exportsCmsBlocksToCsv(): void
    {
        $csvDirectory = $this->createCategoryAndCmsCsvDirectory();
        (new ImportFactory())->create($csvDirectory->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $this->cmsExport->exportBlocks();

        $this->assertThat(
            array_column(iterator_to_array($this->csvFactory->createReader('cms_block.csv')), null, 'key'),
            $this->logicalAnd(
                $this->arrayHasKey('hero_coffee_us'),
                $this->arrayHasKey('hero_coffee_eu')
            )
        );
    }

    #[Test]
    public function exportsCategoryLandingPagesAsPortableIdentifiers(): void
    {
        $csvDirectory = $this->createCategoryAndCmsCsvDirectory();
        (new ImportFactory())->create($csvDirectory->resolvePath(''), $this->testDb->createCleanConnectionPool())->importAll();

        $categoryInfo = CategoryInfoFactory::createFromAdapter($this->connection)
            ->withStoreFilter(['us_en', 'eu_en'])
            ->withStoreMap(['us_en' => 'us_en', 'eu_en' => 'eu_en'])
            ->create();

        $exportedLandingPages = array_values(array_filter(
            iterator_to_array($categoryInfo->fetchCategoryData(['landing_page'])),
            static fn (array $row): bool => $row['attribute'] === 'landing_page'
        ));

        $this->assertEquals(
            ['hero_coffee', 'hero_coffee', 'hero_coffee'],
            array_column($exportedLandingPages, 'value')
        );
    }

    private function importCoffeeCategories(): void
    {
        $categoryImport = CategoryImport::createFromAdapter(
            $this->connection,
            $this->testDb->createMagentoTwoConnection()
        );
        $categoryImport->importCategories([
            ['name' => 'Coffee', 'id' => 'cat_coffee', 'parent_path' => ''],
            ['name' => 'Espresso', 'id' => 'cat_espresso', 'parent_path' => 'cat_coffee'],
        ]);
    }

    private function createCategoryAndCmsCsvDirectory(): TestDirectory
    {
        $csvDirectory = TestDirectory::create();
        $csvFactory = new CsvFactory($csvDirectory->resolvePath(''));

        $categoryWriter = $csvFactory->createWriter('category.csv', ['name', 'id', 'parent_path']);
        $categoryWriter->write(['name' => 'Coffee', 'id' => 'cat_coffee', 'parent_path' => '']);
        $categoryWriter->write(['name' => 'Espresso', 'id' => 'cat_espresso', 'parent_path' => 'cat_coffee']);
        unset($categoryWriter);

        $blockWriter = $csvFactory->createWriter('cms_block.csv', ['key', 'identifier', 'stores', 'title', 'content', 'is_active']);
        $blockWriter->write([
            'key' => 'hero_coffee_us',
            'identifier' => 'hero_coffee',
            'stores' => 'us_en',
            'title' => 'Coffee Hero US',
            'content' => 'US Coffee Hero',
            'is_active' => '1',
        ]);
        $blockWriter->write([
            'key' => 'hero_coffee_eu',
            'identifier' => 'hero_coffee',
            'stores' => 'eu_en',
            'title' => 'Coffee Hero EU',
            'content' => 'EU Coffee Hero',
            'is_active' => '1',
        ]);
        unset($blockWriter);

        $pageWriter = $csvFactory->createWriter(
            'cms_page.csv',
            ['key', 'identifier', 'stores', 'title', 'page_layout', 'content_heading', 'content', 'meta_title', 'meta_description', 'is_active']
        );
        $pageWriter->write([
            'key' => 'coffee_guide_us',
            'identifier' => 'coffee-guide',
            'stores' => 'us_en',
            'title' => 'Coffee Guide',
            'page_layout' => '1column',
            'content_heading' => 'Coffee Guide',
            'content' => 'Coffee Guide Content',
            'meta_title' => 'Coffee Guide',
            'meta_description' => 'Guide',
            'is_active' => '1',
        ]);
        unset($pageWriter);

        $categoryDataWriter = $csvFactory->createWriter('category_data.csv', ['id', 'attribute', 'store', 'value']);
        $categoryDataWriter->write(['id' => 'cat_coffee', 'attribute' => 'display_mode', 'store' => '', 'value' => 'PRODUCTS_AND_PAGE']);
        $categoryDataWriter->write(['id' => 'cat_coffee', 'attribute' => 'landing_page', 'store' => '', 'value' => 'hero_coffee']);
        $categoryDataWriter->write(['id' => 'cat_coffee', 'attribute' => 'landing_page', 'store' => 'us_en', 'value' => 'hero_coffee']);
        $categoryDataWriter->write(['id' => 'cat_coffee', 'attribute' => 'landing_page', 'store' => 'eu_en', 'value' => 'hero_coffee']);
        unset($categoryDataWriter);

        return $csvDirectory;
    }

    /**
     * @return list<array<string, string>>
     */
    private function localizedHomePages(): array
    {
        return [
            [
                'key' => 'home_en',
                'identifier' => 'home',
                'stores' => 'us_en|uk_en',
                'title' => 'Home (EN)',
                'page_layout' => '1column',
                'content_heading' => 'Welcome',
                'content' => '<p>English Home</p>',
                'meta_title' => 'English Home',
                'meta_description' => 'EN Meta',
                'is_active' => '1',
                'sort_order' => '10',
            ],
            [
                'key' => 'home_eu',
                'identifier' => 'home',
                'stores' => 'eu_en',
                'title' => 'Startseite (EU)',
                'page_layout' => '1column',
                'content_heading' => 'Willkommen',
                'content' => '<p>European Home</p>',
                'meta_title' => 'EU Home',
                'meta_description' => 'EU Meta',
                'is_active' => '1',
                'sort_order' => '20',
            ],
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function localizedCoffeeHeroBlocks(): array
    {
        return [
            [
                'key' => 'hero_coffee_en',
                'identifier' => 'hero_coffee',
                'stores' => 'us_en,uk_en',
                'title' => 'Coffee Hero (EN)',
                'content' => '<div>Coffee EN</div>',
                'is_active' => '1',
            ],
            [
                'key' => 'hero_coffee_eu',
                'identifier' => 'hero_coffee',
                'stores' => 'eu_en',
                'title' => 'Coffee Hero (EU)',
                'content' => '<div>Coffee EU</div>',
                'is_active' => '1',
            ],
        ];
    }

    /**
     * @return list<int>
     */
    private function fetchPageIdsByIdentifier(string $identifier): array
    {
        $select = $this->sql->select('cms_page')
            ->columns(['page_id'])
            ->where(['identifier' => $identifier])
            ->order('page_id ASC');

        return array_map(
            static fn (array $row): int => (int)$row['page_id'],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }

    /**
     * @return list<int>
     */
    private function fetchBlockIdsByIdentifier(string $identifier): array
    {
        $select = $this->sql->select('cms_block')
            ->columns(['block_id'])
            ->where(['identifier' => $identifier])
            ->order('block_id ASC');

        return array_map(
            static fn (array $row): int => (int)$row['block_id'],
            iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute())
        );
    }

    private function fetchMappedCategoryEntityId(string $foreignId): int
    {
        $select = $this->sql->select('catalog_category_migration_m1_category_map')
            ->columns(['entity_id'])
            ->where(['foreign_id' => $foreignId]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['entity_id'];
    }

    private function fetchBlockIdByKey(string $blockKey): int
    {
        $select = $this->sql->select(CmsImport::CMS_BLOCK_MAP_TABLE)
            ->columns(['block_id'])
            ->where(['block_key' => $blockKey]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (int)$row['block_id'];
    }

    private function fetchBlockContentByKey(string $blockKey): string
    {
        $select = $this->sql->select(['block' => 'cms_block'])
            ->columns(['content'])
            ->join(
                ['block_map' => CmsImport::CMS_BLOCK_MAP_TABLE],
                'block_map.block_id = block.block_id',
                []
            )
            ->where(['block_map.block_key' => $blockKey]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (string)$row['content'];
    }

    private function fetchPageTitleByKey(string $pageKey): string
    {
        $select = $this->sql->select(['page' => 'cms_page'])
            ->columns(['title'])
            ->join(
                ['page_map' => CmsImport::CMS_PAGE_MAP_TABLE],
                'page_map.page_id = page.page_id',
                []
            )
            ->where(['page_map.page_key' => $pageKey]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (string)$row['title'];
    }

    private function fetchPageContentByKey(string $pageKey): string
    {
        $select = $this->sql->select(['page' => 'cms_page'])
            ->columns(['content'])
            ->join(
                ['page_map' => CmsImport::CMS_PAGE_MAP_TABLE],
                'page_map.page_id = page.page_id',
                []
            )
            ->where(['page_map.page_key' => $pageKey]);

        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();
        $this->assertIsArray($row);

        return (string)$row['content'];
    }

    /**
     * @return array<int, int>
     */
    private function fetchCategoryLandingPageValues(int $categoryEntityId): array
    {
        $eavInfo = MagentoEavInfo::createFromAdapter($this->connection);
        $landingPageAttributeId = $eavInfo->fetchAttributeIds('catalog_category', ['landing_page'])['landing_page'];

        $select = $this->sql->select('catalog_category_entity_int')
            ->columns(['store_id', 'value'])
            ->where([
                'entity_id' => $categoryEntityId,
                'attribute_id' => $landingPageAttributeId,
            ]);

        $values = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $values[(int)$row['store_id']] = (int)$row['value'];
        }

        return $values;
    }
}
