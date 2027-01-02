<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

class MagentoExport
{
    public function __construct(
        private readonly StoreExport $storeExport,
        private readonly ConfigExport $configExport,
        private readonly TaxExport $taxExport,
        private readonly EavMetadataExport $eavMetadataExport,
        private readonly CategoryExport $categoryExport,
        private readonly CmsExport $cmsExport,
        private readonly ProductExport $productExport,
        private readonly InventoryExport $inventoryExport,
        private readonly CustomerExport $customerExport,
        private readonly RatingExport $ratingExport,
        private readonly ReviewExport $reviewExport
    ) {
    }

    public function exportAll(): void
    {
        $this->exportStores();
        $this->exportConfig();
        $this->exportTax();
        $this->exportAttributes();
        $this->exportCategories();
        $this->exportCms();
        $this->exportProducts();
        $this->exportInventory();
        $this->exportCustomers();
        $this->exportReviews();
    }

    public function exportStores(): void
    {
        $this->storeExport->exportWebsites('store_website.csv');
        $this->storeExport->exportGroups('store_group.csv');
        $this->storeExport->exportStores('store.csv');
    }

    public function exportConfig(): void
    {
        $this->configExport->exportConfig('config.csv');
        $this->configExport->exportCurrencyRates('currency_rate.csv');
    }

    public function exportTax(): void
    {
        $this->taxExport->exportTaxClasses('tax_class.csv');
        $this->taxExport->exportTaxRates('tax_rate.csv');
        $this->taxExport->exportTaxRules('tax_rule.csv');
        $this->taxExport->exportTaxCalculations('tax_calculation.csv');
        $this->exportCustomerGroups();
    }

    public function exportCustomerGroups(): void
    {
        $this->taxExport->exportCustomerGroups('customer_group.csv');
    }

    public function exportAttributes(): void
    {
        $this->eavMetadataExport->exportAttributes('attribute.csv');
        $this->eavMetadataExport->exportAttributeLabels('attribute_label.csv');
        $this->eavMetadataExport->exportAttributeSets('attribute_set.csv');
        $this->eavMetadataExport->exportAttributeOptions('attribute_option.csv');
        $this->eavMetadataExport->exportAttributeOptionLabels('attribute_option_label.csv');
        $this->eavMetadataExport->exportAttributeOptionSwatches('attribute_option_swatch.csv');
    }

    public function exportCategories(): void
    {
        $this->categoryExport->exportCategoryList('category.csv');
        $this->categoryExport->exportCategoryData('category_data.csv');
    }

    public function exportCms(): void
    {
        $this->cmsExport->exportBlocks('cms_block.csv');
        $this->cmsExport->exportPages('cms_page.csv');
    }

    public function exportProducts(): void
    {
        $this->productExport->exportProductList('product.csv');
        $this->productExport->exportProductData('product_data.csv');
        $this->productExport->exportTierPrices('product_tier_prices.csv');
        $this->productExport->exportProductWebsite('product_website.csv');
        $this->productExport->exportProductCategory('product_category.csv');
        $this->productExport->exportProductStock('stock.csv');
        $this->productExport->exportProductImages('product_image.csv');
        $this->productExport->exportProductImageValues('product_image_label.csv');
        $this->productExport->exportProductUrls('product_urls.csv');
        $this->productExport->exportConfigurableAttributes('product_configurable_attribute.csv');
        $this->productExport->exportConfigurableRelations('product_configurable_relation.csv');
        $this->productExport->exportGroupedProductRelations('product_grouped_relation.csv');
        $this->productExport->exportProductLinks('product_link.csv');
        $this->productExport->exportBundleOptions('product_bundle_option.csv');
        $this->productExport->exportBundleSelections('product_bundle_selection.csv');
        $this->productExport->exportBundleSelectionPrices('product_bundle_selection_price.csv');
        $this->productExport->exportCustomOptions('product_custom_option.csv');
        $this->productExport->exportCustomOptionValues('product_custom_option_value.csv');
        $this->productExport->exportDownloadableLinks('product_downloadable_link.csv');
    }

    public function exportProductsDataOnly(): void
    {
        $this->productExport->exportProductList('product.csv');
        $this->productExport->exportProductData('product_data.csv');
    }

    public function exportInventory(): void
    {
        $this->inventoryExport->exportSources('inventory_source.csv');
        $this->inventoryExport->exportStocks('inventory_stock.csv');
        $this->inventoryExport->exportSourceStockLinks('inventory_source_stock_link.csv');
        $this->inventoryExport->exportSalesChannels('inventory_stock_sales_channel.csv');
        $this->inventoryExport->exportSourceItems('inventory_source_item.csv');
    }

    public function exportCustomers(): void
    {
        $this->customerExport->exportCustomers('customer.csv');
        $this->customerExport->exportCustomerAddresses('customer_address.csv');
    }

    public function exportRatings(): void
    {
        $this->ratingExport->exportRatings('rating.csv');
        $this->ratingExport->exportRatingLabels('rating_label.csv');
    }

    public function exportReviews(): void
    {
        $this->exportRatings();
        $this->reviewExport->exportReviews('product_review.csv');
    }
}
