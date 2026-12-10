<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;


class ProductExport
{
    public function __construct(
        private readonly ProductInfo $productInfo,
        private readonly SelectConditionGenerator $conditionGenerator,
        private readonly CsvFactory $csvFactory
    ) {
    }

    public function exportProductList(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'type', 'set'], $this->productInfo->fetchProducts($this->conditionGenerator));
    }

    public function exportProductData(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'attribute', 'store', 'value'], $this->productInfo->fetchProductAttributes($this->conditionGenerator));
    }

    public function exportProductWebsite(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'store'], $this->productInfo->fetchProductWebsite($this->conditionGenerator));
    }

    public function exportProductCategory(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'category', 'position'], $this->productInfo->fetchProductCategories($this->conditionGenerator));
    }

    public function exportProductStock(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'stock', 'in_stock', 'qty'], $this->productInfo->fetchProductStock($this->conditionGenerator));
    }

    public function exportProductImages(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'image'], $this->productInfo->fetchProductGallery($this->conditionGenerator));
    }

    public function exportProductImageValues(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'image', 'store', 'label', 'position'], $this->productInfo->fetchProductGalleryValues($this->conditionGenerator));
    }

    public function exportProductUrls(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'store', 'url'], $this->productInfo->fetchProductUrls($this->conditionGenerator));
    }

    public function exportConfigurableAttributes(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'attribute', 'position', 'label'], $this->productInfo->fetchProductConfigurableAttributes($this->conditionGenerator));
    }

    public function exportConfigurableRelations(string $fileName): void
    {
        $this->writeFeed($fileName, ['sku', 'child_sku'], $this->productInfo->fetchProductConfigurableRelations($this->conditionGenerator));
    }

    public function exportGroupedProductRelations(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            ['product_sku', 'linked_product_sku', 'position', 'qty'],
            $this->productInfo->fetchGroupedProductRelations($this->conditionGenerator)
        );
    }

    public function exportProductLinks(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            ['product_sku', 'linked_product_sku', 'link_type', 'position', 'qty'],
            $this->productInfo->fetchProductLinks($this->conditionGenerator)
        );
    }

    public function exportCustomOptions(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            [
                'sku',
                'option_key',
                'type',
                'is_require',
                'sort_order',
                'store',
                'title',
                'price',
                'price_type',
                'sku_suffix',
                'max_characters',
                'file_extension',
                'image_size_x',
                'image_size_y',
            ],
            $this->productInfo->fetchCustomOptions($this->conditionGenerator)
        );
    }

    public function exportCustomOptionValues(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            [
                'sku',
                'option_key',
                'value_key',
                'sort_order',
                'store',
                'title',
                'price',
                'price_type',
                'sku_suffix',
            ],
            $this->productInfo->fetchCustomOptionValues($this->conditionGenerator)
        );
    }

    public function exportDownloadableLinks(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            [
                'sku',
                'link_key',
                'sort_order',
                'store',
                'title',
                'price',
                'number_of_downloads',
                'is_shareable',
                'link_type',
                'link_url',
                'link_file',
                'sample_type',
                'sample_url',
                'sample_file',
                'website',
            ],
            $this->productInfo->fetchDownloadableLinks($this->conditionGenerator)
        );
    }

    public function exportTierPrices(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            ['sku', 'customer_group_id', 'website', 'all_groups', 'qty', 'value', 'percentage_value'],
            $this->productInfo->fetchProductTierPrices($this->conditionGenerator)
        );
    }

    public function exportBundleOptions(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            ['sku', 'option_key', 'type', 'required', 'position', 'store', 'title'],
            $this->productInfo->fetchBundleOptions($this->conditionGenerator)
        );
    }

    public function exportBundleSelections(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            [
                'sku',
                'option_key',
                'child_sku',
                'position',
                'is_default',
                'selection_price_type',
                'selection_price_value',
                'selection_qty',
                'selection_can_change_qty',
            ],
            $this->productInfo->fetchBundleSelections($this->conditionGenerator)
        );
    }

    public function exportBundleSelectionPrices(string $fileName): void
    {
        $this->writeFeed(
            $fileName,
            ['sku', 'option_key', 'child_sku', 'website', 'selection_price_type', 'selection_price_value'],
            $this->productInfo->fetchBundleSelectionPrices($this->conditionGenerator)
        );
    }

    /**
     * @param list<string> $headers
     * @param iterable<array<string, mixed>> $rows
     */
    private function writeFeed(string $fileName, array $headers, iterable $rows): void
    {
        $writer = $this->csvFactory->createWriter($fileName, $headers);
        foreach ($rows as $row) {
            $writer->write($row);
        }
    }
}
