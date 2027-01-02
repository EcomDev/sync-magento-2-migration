<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

class Import
{
    public function __construct(
        private readonly CsvFactory $csvFactory,
        private readonly StoreImport $storeImport,
        private readonly ConfigImport $configImport,
        private readonly TaxImport $taxImport,
        private readonly EavMetadataImport $eavMetadataImport,
        private readonly CategoryImport $categoryImport,
        private readonly CmsImport $cmsImport,
        private readonly ProductImport $productImport,
        private readonly InventoryImport $inventoryImport,
        private readonly CustomerImport $customerImport,
        private readonly RatingImport $ratingImport,
        private readonly ReviewImport $reviewImport
    ) {
    }

    public function importAll(): void
    {
        $this->importStores();
        $this->importConfig();
        $this->importTax();
        $this->importAttributes();
        $this->categoryImport->importCategories($this->csvFactory->createReader('category.csv'));
        $this->importCms();
        $this->categoryImport->importCategoryAttributes($this->csvFactory->createReader('category_data.csv'));
        $this->importProducts();
        $this->importInventory();
        $this->importCustomers();
        $this->importReviews();
    }

    public function importStores(): void
    {
        $this->storeImport->importStores(
            $this->csvFactory->createReader('store_website.csv'),
            $this->csvFactory->createReader('store_group.csv'),
            $this->csvFactory->createReader('store.csv')
        );
    }

    public function importConfig(): void
    {
        $this->configImport->importConfig($this->csvFactory->createReader('config.csv'));
        $this->configImport->importCurrencyRates($this->csvFactory->createReader('currency_rate.csv'));
    }

    public function importTax(): void
    {
        $this->taxImport->importTaxClasses($this->csvFactory->createReader('tax_class.csv'));
        $this->taxImport->importTaxRates($this->csvFactory->createReader('tax_rate.csv'));
        $this->taxImport->importTaxRules($this->csvFactory->createReader('tax_rule.csv'));
        $this->taxImport->importTaxCalculations($this->csvFactory->createReader('tax_calculation.csv'));
        $this->importCustomerGroups();
    }

    public function importCustomerGroups(): void
    {
        $this->taxImport->importCustomerGroups($this->csvFactory->createReader('customer_group.csv'));
    }

    public function importAttributesOnly(): void
    {
        $this->importAttributes();
    }

    public function importAttributes(): void
    {
        $this->eavMetadataImport->importAttributes($this->csvFactory->createReader('attribute.csv'));
        $this->eavMetadataImport->importAttributeLabels($this->csvFactory->createReader('attribute_label.csv'));
        $this->eavMetadataImport->importAttributeSets($this->csvFactory->createReader('attribute_set.csv'));
        $this->eavMetadataImport->importAttributeOptions($this->csvFactory->createReader('attribute_option.csv'));
        $this->eavMetadataImport->importAttributeOptionLabels($this->csvFactory->createReader('attribute_option_label.csv'));
        $this->eavMetadataImport->importAttributeOptionSwatches($this->csvFactory->createReader('attribute_option_swatch.csv'));
    }

    public function importCategories(): void
    {
        $this->categoryImport->importCategories($this->csvFactory->createReader('category.csv'));
        $this->categoryImport->importCategoryAttributes($this->csvFactory->createReader('category_data.csv'));
    }

    public function importCms(): void
    {
        $this->cmsImport->importCms(
            $this->csvFactory->createReader('cms_block.csv'),
            $this->csvFactory->createReader('cms_page.csv')
        );
    }

    public function importProductsDataOnly(): void
    {
        $this->productImport->importProducts($this->csvFactory->createReader('product.csv'));
        $this->productImport->importProductData($this->csvFactory->createReader('product_data.csv'));
    }

    public function importProducts(): void
    {
        $this->productImport->importProducts($this->csvFactory->createReader('product.csv'));

        $this->productImport->importProductData($this->csvFactory->createReader('product_data.csv'));
        $this->productImport->importTierPrices($this->csvFactory->createReader('product_tier_prices.csv'));
        $this->productImport->importProductWebsite($this->csvFactory->createReader('product_website.csv'));
        $this->productImport->importProductCategory($this->csvFactory->createReader('product_category.csv'));
        $this->productImport->importStock(
            $this->csvFactory->createReader('stock.csv'),
            !$this->csvFactory->hasFile('inventory_source_item.csv')
        );
        $this->productImport->importGallery($this->csvFactory->createReader('product_image.csv'));
        $this->productImport->importGalleryValues($this->csvFactory->createReader('product_image_label.csv'));
        $this->productImport->importProductUrls($this->csvFactory->createReader('product_urls.csv'));
        $this->productImport->importProductConfigurableAttributes(
            $this->csvFactory->createReader('product_configurable_attribute.csv')
        );
        $this->productImport->importProductConfigurableRelation(
            $this->csvFactory->createReader('product_configurable_relation.csv')
        );
        $this->productImport->importGroupedProductRelation(
            $this->csvFactory->createReader('product_grouped_relation.csv')
        );
        $this->productImport->importProductLinks(
            $this->csvFactory->createReader('product_link.csv')
        );
        $this->productImport->importBundleOptions(
            $this->csvFactory->createReader('product_bundle_option.csv')
        );
        $this->productImport->importBundleSelections(
            $this->csvFactory->createReader('product_bundle_selection.csv')
        );
        $this->productImport->importBundleSelectionPrices(
            $this->csvFactory->createReader('product_bundle_selection_price.csv')
        );
        $this->productImport->importCustomOptions(
            $this->csvFactory->createReader('product_custom_option.csv')
        );
        $this->productImport->importCustomOptionValues(
            $this->csvFactory->createReader('product_custom_option_value.csv')
        );
        $this->productImport->importDownloadableLinks(
            $this->csvFactory->createReader('product_downloadable_link.csv')
        );
    }

    public function importInventory(): void
    {
        $this->inventoryImport->importSources($this->csvFactory->createReader('inventory_source.csv'));
        $this->inventoryImport->importStocks($this->csvFactory->createReader('inventory_stock.csv'));
        $this->inventoryImport->importSourceStockLinks($this->csvFactory->createReader('inventory_source_stock_link.csv'));
        $this->inventoryImport->importSalesChannels($this->csvFactory->createReader('inventory_stock_sales_channel.csv'));
        $this->inventoryImport->importSourceItems($this->csvFactory->createReader('inventory_source_item.csv'));
    }

    public function importCustomers(): void
    {
        $this->customerImport->importCustomers($this->csvFactory->createReader('customer.csv'));
        $this->customerImport->importCustomerAddresses($this->csvFactory->createReader('customer_address.csv'));
        $this->customerImport->importCustomerBalance($this->csvFactory->createReader('customer_balance.csv'));
    }

    public function importRatings(): void
    {
        $this->ratingImport->importRatings($this->csvFactory->createReader('rating.csv'));
        $this->ratingImport->importRatingLabels($this->csvFactory->createReader('rating_label.csv'));
    }

    public function importReviews(): void
    {
        $this->importRatings();
        $this->reviewImport->importReviews($this->csvFactory->createReader('product_review.csv'));
    }
}
