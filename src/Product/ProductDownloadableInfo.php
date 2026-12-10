<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\MagentoEavInfo;
use EcomDev\MagentoMigration\ScopeCodeResolver;
use EcomDev\MagentoMigration\SelectConditionGenerator;
use EcomDev\MagentoMigration\Sql\MigrationMapTable;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

class ProductDownloadableInfo
{
    private readonly MigrationMapTable $linkMapTable;

    /**
     * @param array<string, string> $storeMap
     */
    public function __construct(
        private readonly MagentoEavInfo $eavInfo,
        private readonly Sql $sql,
        private readonly array $storeMap
    ) {
        $this->linkMapTable = ProductDownloadableImport::createLinkMapTable($eavInfo, $sql);
    }

    public function fetchLinks(SelectConditionGenerator $conditionGenerator): iterable
    {
        if (!$this->eavInfo->hasTable('downloadable_link')) {
            return;
        }

        $storeIdToCode = array_flip(array_intersect_key($this->eavInfo->fetchStoreMap(), $this->storeMap) + ['' => 0]);
        $websiteIdToCode = array_flip($this->eavInfo->fetchDirectWebsiteMap());

        foreach ($conditionGenerator->conditions() as $condition) {
            $select = $this->sql->select(['product' => 'catalog_product_entity'])
                ->columns(['sku'])
                ->join(
                    ['link' => 'downloadable_link'],
                    'link.product_id = product.entity_id',
                    [
                        'link_id',
                        'sort_order',
                        'number_of_downloads',
                        'is_shareable',
                        'link_type',
                        'link_url',
                        'link_file',
                        'sample_type',
                        'sample_url',
                        'sample_file',
                    ]
                )
                ->where(static function (Where $where) use ($condition): void {
                    $condition->apply('product.entity_id', $where);
                })
                ->order(['link.product_id ASC', 'link.sort_order ASC', 'link.link_id ASC']);

            $this->linkMapTable->joinOntoSelect($select, 'link', 'link_map', 'mapped_link_key');

            $links = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute()));
            if (!$links) {
                continue;
            }

            $linkIds = array_map(static fn (array $linkRow): int => (int)$linkRow['link_id'], $links);
            $titlesByLink = $this->fetchTitles($linkIds, array_keys($storeIdToCode));
            $pricesByLink = $this->fetchPrices($linkIds);

            foreach ($links as $linkRow) {
                $linkId = (int)$linkRow['link_id'];
                $linkKey = $this->linkMapTable->formatExportedKey(
                    isset($linkRow['mapped_link_key']) ? (string)$linkRow['mapped_link_key'] : null,
                    $linkId
                );

                $titles = $titlesByLink[$linkId] ?? [0 => ''];
                $prices = $pricesByLink[$linkId] ?? [0 => 0.0];
                $defaultTitle = $titles[0] ?? (string)reset($titles);
                $defaultPrice = $prices[0] ?? 0.0;

                $baseRow = [
                    'sku' => (string)$linkRow['sku'],
                    'link_key' => $linkKey,
                    'sort_order' => (int)$linkRow['sort_order'],
                    'number_of_downloads' => $linkRow['number_of_downloads'] !== null ? (int)$linkRow['number_of_downloads'] : 0,
                    'is_shareable' => (int)$linkRow['is_shareable'],
                    'link_type' => $linkRow['link_type'] !== null ? (string)$linkRow['link_type'] : '',
                    'link_url' => $linkRow['link_url'] !== null ? (string)$linkRow['link_url'] : '',
                    'link_file' => $linkRow['link_file'] !== null ? (string)$linkRow['link_file'] : '',
                    'sample_type' => $linkRow['sample_type'] !== null ? (string)$linkRow['sample_type'] : '',
                    'sample_url' => $linkRow['sample_url'] !== null ? (string)$linkRow['sample_url'] : '',
                    'sample_file' => $linkRow['sample_file'] !== null ? (string)$linkRow['sample_file'] : '',
                ];

                yield $baseRow + [
                    'store' => '',
                    'title' => $defaultTitle,
                    'price' => $defaultPrice,
                    'website' => '',
                ];

                foreach ($titles as $storeId => $title) {
                    if ($storeId === 0) {
                        continue;
                    }
                    $storeCode = ScopeCodeResolver::resolveExportedStoreCode($storeId, $storeIdToCode, $this->storeMap);
                    if ($storeCode === '') {
                        continue;
                    }

                    yield $baseRow + [
                        'store' => $storeCode,
                        'title' => $title,
                        'price' => '',
                        'website' => '',
                    ];
                }

                foreach ($prices as $websiteId => $price) {
                    if ($websiteId === 0 || !isset($websiteIdToCode[$websiteId])) {
                        continue;
                    }

                    yield $baseRow + [
                        'store' => '',
                        'title' => $defaultTitle,
                        'price' => $price,
                        'website' => (string)$websiteIdToCode[$websiteId],
                    ];
                }
            }
        }
    }

    /**
     * @param list<int> $linkIds
     * @param list<int> $storeIds
     * @return array<int, array<int, string>>
     */
    private function fetchTitles(array $linkIds, array $storeIds): array
    {
        $select = $this->sql->select('downloadable_link_title')
            ->columns(['link_id', 'store_id', 'title'])
            ->where([
                'link_id' => $linkIds,
                'store_id' => $storeIds,
            ])
            ->order(['link_id ASC', 'store_id ASC']);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(int)$row['link_id']][(int)$row['store_id']] = (string)($row['title'] ?? '');
        }

        return $result;
    }

    /**
     * @param list<int> $linkIds
     * @return array<int, array<int, float>>
     */
    private function fetchPrices(array $linkIds): array
    {
        $select = $this->sql->select('downloadable_link_price')
            ->columns(['link_id', 'website_id', 'price'])
            ->where(['link_id' => $linkIds])
            ->order(['link_id ASC', 'website_id ASC']);

        $result = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $result[(int)$row['link_id']][(int)$row['website_id']] = (float)$row['price'];
        }

        return $result;
    }
}
