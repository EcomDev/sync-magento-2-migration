# Upgrading from 1.x to 2.0

## Staying on 1.x

If you are migrating from **Magento 1** or running **PHP 8.1–8.3**, stay on the `1.x` release line:

```bash
# Git clone / checkout
git checkout v1.0.0
# or track maintenance branch
git checkout 1.x
```

Because `2.0` requires `"php": "^8.4"`, Composer installs on PHP 8.1–8.3 will not upgrade to `2.0` automatically.

## Breaking Changes in 2.0

1. **PHP 8.4+ Required**
   - Minimum PHP version raised to `^8.4` with strict typing across the codebase.
   - Test suite upgraded to PHPUnit 13 + ParaTest + Testcontainers (`ecomdev/testcontainers-magento-data` and `ecomdev/mysql-to-jsonl`).

2. **Magento 1 Compatibility Removed**
   - Removed all Magento 1 export branches (`core_store`, `core_url_rewrite`, `enterprise_*`, `isMagentoTwo()`).
   - `2.0` exclusively targets **Magento 2.4+ / Mage-OS** for both export and import.

3. **RFC 4180 CSV Escaping**
   - `CsvReader` and `CsvWriter` now use empty escape (`''`) per RFC 4180 (required for PHP 8.4 deprecation-free `fgetcsv`/`fputcsv`).
   - Re-export CSVs with `2.0` if your `1.x` CSVs relied on backslash-escaped quotes (`\"`).

4. **Default Security Filtering on `core_config_data`**
   - Both `ConfigExport` and `ConfigImport` block environment base URLs, cookie domains, admin URLs, `payment/`, secret/key/password paths, and encrypted values (`0:3:...`) by default.
   - Pass `--allow-encrypted-config` only when transferring between environments sharing the same `app/etc/env.php` crypt key.

5. **Single-Stage `--*-only` CLI Behavior**
   - Passing any `--*-only` flag (`--stores-only`, `--config-only`, `--tax-only`, `--customer-groups-only`, `--attributes-only`, `--category-only`, `--cms-only`, `--products-data-only`, `--inventory-only`) executes only that stage and exits.

6. **Programmatic API Changes**
   - Importer warning callbacks (`?callable $warningLogger`) are replaced by `EcomDev\MagentoMigration\Log\Logger` (`NullLogger`, `ClimateLogger`, `MemoryLogger`).
   - Attribute value lookups in `CategoryImport`/`CategoryInfo` and `ProductImport`/`ProductInfo` now use `EcomDev\MagentoMigration\Attribute\ResolverRegistry` and its entity factories.
   - `InventoryImport` manages MSI tables (`inventory_*`) exclusively and blocks writes to `stock_id <= 1`; legacy `cataloginventory_stock_item` (`stock_id = 1`) is imported via `stock.csv` (`ProductImport::importStock()`).

## Backward-Compatible CSV Behavior

Existing `1.x` Magento 2 CSV directories remain compatible with `2.0`:

- Every new CSV file (`store_*.csv`, `config.csv`, `currency_rate.csv`, `tax_*.csv`, `customer_group.csv`, `cms_*.csv`, `product_bundle_*.csv`, `product_custom_option*.csv`, `product_downloadable_link.csv`, `inventory_*.csv`) is optional and skipped when absent.
- Legacy numeric IDs continue to work alongside portable names/codes for `tax_class_id`, `customer_group_id`, category `landing_page`, and `product_website.csv` (`store` accepts either website code or store code).
- When `inventory_source_item.csv` is absent, `stock.csv` continues to sync non-composite product quantities into MSI's `default` source automatically.
