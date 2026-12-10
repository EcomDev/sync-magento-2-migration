<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\CatalogLookup;
use EcomDev\MagentoMigration\MagentoEavInfo;
use EcomDev\MagentoMigration\ScopeCodeResolver;
use EcomDev\MagentoMigration\Sql\CombinedTableResolver;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use EcomDev\MagentoMigration\Sql\SingleTableResolver;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Predicate\Predicate;
use Laminas\Db\Sql\Sql;

class ProductDownloadableImport
{
    public const string LINK_MAP_TABLE = 'catalog_product_migration_downloadable_link_map';

    private const int BATCH_SIZE = 2000;

    private readonly CatalogLookup $lookup;
    private readonly MigrationMapTable $linkMapTable;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly TableResolverFactory $resolverFactory,
        ?CatalogLookup $lookup = null
    ) {
        $this->lookup = $lookup ?? new CatalogLookup($info, $sql);
        $this->linkMapTable = self::createLinkMapTable($info, $sql);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $info = MagentoEavInfo::createFromAdapter($adapter);
        $sql = new Sql($adapter);
        return new self($info, $sql, new TableResolverFactory($sql), new CatalogLookup($info, $sql));
    }

    public static function createLinkMapTable(MagentoEavInfo $info, Sql $sql): MigrationMapTable
    {
        return new MigrationMapTable(
            info: $info,
            sql: $sql,
            mapTable: self::LINK_MAP_TABLE,
            entityTable: 'downloadable_link',
            entityIdColumn: MigrationMapTable::unsignedIntColumn('link_id'),
            keyColumn: 'link_key',
            fallbackPrefix: 'link_',
            uniqueKeyName: 'UNQ_DL_LINK_MAP_PRODUCT_KEY',
            foreignKeyName: 'FK_DL_LINK_MAP_LINK_ID',
            parentIdColumn: MigrationMapTable::unsignedIntColumn('product_id')
        );
    }

    public function ensureLinkMapTableExists(): string
    {
        return $this->linkMapTable->ensureExists();
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importLinks(iterable $rows): void
    {
        if (!$this->info->hasTable('downloadable_link')) {
            return;
        }

        $storeMap = $this->info->fetchStoreMap();
        $websiteMap = $this->lookup->fetchCombinedWebsiteMap();
        $requiredDownloadableSkus = $this->fetchLinksPurchasedSeparatelySkus();

        $productResolver = $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity',
            'sku',
            'entity_id'
        );
        $linkResolver = $this->createLinkResolver($productResolver);
        $priceResolver = $this->resolverFactory
            ->createCombinedValueResolver(
                'downloadable_link_price',
                'price_id',
                'website_id',
                'link_id',
                $linkResolver
            )
            ->withDefaultValues(['price' => 0.0]);

        $linkColumns = [
            'link_id',
            'product_id',
            'sort_order',
            'number_of_downloads',
            'is_shareable',
            'link_url',
            'link_file',
            'link_type',
            'sample_url',
            'sample_file',
            'sample_type',
        ];

        $linkInsert = InsertOnDuplicate::create('downloadable_link', $linkColumns)
            ->withResolver($linkResolver)
            ->withResolver($productResolver)
            ->onDuplicate([
                'sort_order',
                'number_of_downloads',
                'is_shareable',
                'link_url',
                'link_file',
                'link_type',
                'sample_url',
                'sample_file',
                'sample_type',
            ]);

        $fallbackLinkInsert = InsertOnDuplicate::create('downloadable_link', $linkColumns)
            ->withResolver($linkResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['link_id']);

        $mapInsert = InsertOnDuplicate::create(
            self::LINK_MAP_TABLE,
            ['link_id', 'product_id', 'link_key']
        )
            ->withResolver($linkResolver)
            ->withResolver($productResolver)
            ->onDuplicate(['link_id']);

        $titleInsert = InsertOnDuplicate::create(
            'downloadable_link_title',
            ['link_id', 'store_id', 'title']
        )
            ->withResolver($linkResolver)
            ->onDuplicate(['title']);

        $fallbackTitleInsert = InsertOnDuplicate::create(
            'downloadable_link_title',
            ['link_id', 'store_id', 'title']
        )
            ->withResolver($linkResolver)
            ->onDuplicate(['store_id']);

        $priceInsert = InsertOnDuplicate::create(
            'downloadable_link_price',
            ['price_id', 'link_id', 'website_id', 'price']
        )
            ->withResolver($priceResolver)
            ->withResolver($linkResolver)
            ->onDuplicate(['price']);

        $fallbackPriceInsert = InsertOnDuplicate::create(
            'downloadable_link_price',
            ['price_id', 'link_id', 'website_id', 'price']
        )
            ->withResolver($priceResolver)
            ->withResolver($linkResolver)
            ->onDuplicate(['price_id']);

        $hasOptionsInsert = InsertOnDuplicate::create(
            'catalog_product_entity',
            ['entity_id', 'sku', 'has_options']
        )
            ->withResolver($productResolver)
            ->onDuplicate(['has_options']);

        $requiredOptionsInsert = InsertOnDuplicate::create(
            'catalog_product_entity',
            ['entity_id', 'sku', 'has_options', 'required_options']
        )
            ->withResolver($productResolver)
            ->onDuplicate(['has_options', 'required_options']);

        $inserts = [
            $linkInsert,
            $fallbackLinkInsert,
            $mapInsert,
            $titleInsert,
            $fallbackTitleInsert,
            $priceInsert,
            $fallbackPriceInsert,
            $hasOptionsInsert,
            $requiredOptionsInsert,
        ];

        $queuedRows = 0;

        foreach ($rows as $row) {
            $sku = (string)($row['sku'] ?? '');
            $linkKey = (string)($row['link_key'] ?? '');
            if ($sku === '' || $linkKey === '') {
                continue;
            }

            $storeId = ScopeCodeResolver::resolveStoreId((string)($row['store'] ?? ''), $storeMap);
            $websiteId = ScopeCodeResolver::resolveWebsiteId((string)($row['website'] ?? ''), $websiteMap);
            if ($storeId === null || $websiteId === null) {
                continue;
            }

            $this->linkMapTable->ensureExists();

            $linkId = $linkResolver->unresolved([$linkKey, $sku]);
            $productId = $productResolver->unresolved($sku);
            $meta = $this->extractLinkMeta($row);
            $linkRow = [
                $linkId,
                $productId,
                $meta['sort_order'],
                $meta['number_of_downloads'],
                $meta['is_shareable'],
                $meta['link_url'],
                $meta['link_file'],
                $meta['link_type'],
                $meta['sample_url'],
                $meta['sample_file'],
                $meta['sample_type'],
            ];

            if ($storeId === 0) {
                $linkInsert->withRow(...$linkRow);
            } else {
                $fallbackLinkInsert->withRow(...$linkRow);
            }

            $mapInsert->withRow($linkId, $productId, $linkKey);

            $title = (string)($row['title'] ?? '');
            if (isset($row['title']) && ($storeId > 0 || $title !== '')) {
                $titleInsert->withRow($linkId, $storeId, $title);
            }

            if ($storeId !== 0 || $title === '') {
                $fallbackTitleInsert->withRow($linkId, 0, $title !== '' ? $title : $linkKey);
            }

            $hasPrice = isset($row['price']) && $row['price'] !== '';
            if ($hasPrice) {
                $priceInsert->withRow(
                    $priceResolver->unresolved([(string)$websiteId, [$linkKey, $sku]]),
                    $linkId,
                    $websiteId,
                    (float)$row['price']
                );
            }

            if ($websiteId !== 0 || !$hasPrice) {
                $fallbackPriceInsert->withRow(
                    $priceResolver->unresolved(['0', [$linkKey, $sku]]),
                    $linkId,
                    0,
                    0.0
                );
            }

            if (isset($requiredDownloadableSkus[$sku])) {
                $requiredOptionsInsert->withRow($productId, $sku, 1, 1);
            } else {
                $hasOptionsInsert->withRow($productId, $sku, 1);
            }

            $queuedRows++;
            if ($queuedRows >= self::BATCH_SIZE) {
                $this->flushInserts($inserts);
                $queuedRows = 0;
            }
        }

        if ($queuedRows > 0) {
            $this->flushInserts($inserts);
        }
    }

    /**
     * @param list<InsertOnDuplicate> $inserts
     */
    private function flushInserts(array $inserts): void
    {
        foreach ($inserts as $insert) {
            $insert->executeIfNotEmpty($this->sql);
        }
    }

    /**
     * @return array<string, true>
     */
    private function fetchLinksPurchasedSeparatelySkus(): array
    {
        $attributeIds = $this->info->fetchAttributeIds('catalog_product', ['links_purchased_separately']);
        $attributeId = $attributeIds['links_purchased_separately'] ?? null;
        if ($attributeId === null) {
            return [];
        }

        $select = $this->sql->select(['product' => 'catalog_product_entity'])
            ->columns(['sku'])
            ->join(
                ['links_separately' => 'catalog_product_entity_int'],
                (new Predicate())
                    ->literal('links_separately.entity_id = product.entity_id')
                    ->equalTo('links_separately.attribute_id', $attributeId)
                    ->equalTo('links_separately.store_id', 0)
                    ->equalTo('links_separately.value', 1),
                []
            );

        $skus = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $skus[(string)$row['sku']] = true;
        }

        return $skus;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function extractLinkMeta(array $row): array
    {
        return [
            'sort_order' => (int)($row['sort_order'] ?? 0),
            'number_of_downloads' => isset($row['number_of_downloads']) && $row['number_of_downloads'] !== ''
                ? (int)$row['number_of_downloads']
                : 0,
            'is_shareable' => isset($row['is_shareable']) && $row['is_shareable'] !== ''
                ? (int)$row['is_shareable']
                : 0,
            'link_type' => isset($row['link_type']) && $row['link_type'] !== '' ? (string)$row['link_type'] : 'url',
            'link_url' => isset($row['link_url']) && $row['link_url'] !== '' ? (string)$row['link_url'] : null,
            'link_file' => isset($row['link_file']) && $row['link_file'] !== '' ? (string)$row['link_file'] : null,
            'sample_type' => isset($row['sample_type']) && $row['sample_type'] !== '' ? (string)$row['sample_type'] : null,
            'sample_url' => isset($row['sample_url']) && $row['sample_url'] !== '' ? (string)$row['sample_url'] : null,
            'sample_file' => isset($row['sample_file']) && $row['sample_file'] !== '' ? (string)$row['sample_file'] : null,
        ];
    }

    private function createLinkResolver(SingleTableResolver $productResolver): CombinedTableResolver
    {
        return $this->resolverFactory
            ->createCombinedValueResolver(
                self::LINK_MAP_TABLE,
                'link_id',
                'link_key',
                'product_id',
                $productResolver
            )
            ->withCaseInsensitiveKeys()
            ->withNativeFallback($this->linkMapTable->createScopedNativeFallback())
            ->withAutoIncrementTable('downloadable_link', [
                'sort_order' => 0,
                'number_of_downloads' => 0,
                'is_shareable' => 0,
            ]);
    }
}
