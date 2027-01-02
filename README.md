# Magento 2 / Mage-OS Sync Migration Tool

High-speed, streaming CSV export and import pipeline for **Magento 2.4+ / Mage-OS** databases with no Magento framework runtime dependency.

> **Looking for Magento 1 or PHP 8.1–8.3 support?**
> Version `2.0+` targets **Magento 2.4+ / Mage-OS** and **PHP 8.4+**. If you still need Magento 1 export support or older PHP versions, pin to the [`1.x` branch](../../tree/1.x) or the `v1.0.0` tag. See [UPGRADING.md](UPGRADING.md) for migration notes from v1 to v2.

## Overview

Data is exported without coupling to target database auto-increment IDs, and repeated delta imports remain idempotent via natural keys or lightweight migration map tables:

- **Stores & Config:** Website / store group / store view codes, scoped `core_config_data`, and currency exchange rates
- **Tax & Customer Groups:** Tax classes, rates, rules, calculations, and customer group codes
- **EAV Metadata:** Attributes, localized labels, attribute sets/groups, options, localized option labels, and swatches
- **Categories & CMS:** Category hierarchy (`children_count` recalculated), multi-store CMS blocks & pages (`%category_id:<foreign_id>%` placeholders), and store-scoped `landing_page` block identifiers
- **Products:** Base products, EAV attributes, websites, tier prices, legacy stock, links (related / up-sell / cross-sell / grouped), configurables, bundles, custom options, and downloadable links
- **Inventory (MSI):** Sources, stocks, source-stock links, sales channels, and source items (skipped automatically when MSI tables are absent)
- **Customers:** Customers, addresses, and optional store credit balances
- **Ratings & Reviews:** Rating definitions, localized rating labels, product reviews, star votes, and SQL summary/aggregation tables

Every CSV file is optional during import—missing files are skipped automatically.

## Requirements

- PHP `^8.4` (`pdo_mysql`)
- MariaDB `10.6+` / `11.4` or MySQL `8.0+`
- Docker (only required to run the Testcontainers integration test suite)

```bash
composer require ecomdev/sync-magento-2-migration
```

Or run directly from a checkout:

```bash
composer install
```

## CLI Usage

Composer exposes `vendor/bin/ecomdev-export` and `vendor/bin/ecomdev-import` (or run `./bin/ecomdev-export` / `./bin/ecomdev-import` from a local checkout; `bin/export.php` and `bin/import.php` remain supported as aliases).

### Export

```bash
# Full export
vendor/bin/ecomdev-export -h 127.0.0.1 -u magento -p magento magento /path/to/export-dir

# Export with JSON configuration (filtering, path mapping, custom mappers)
vendor/bin/ecomdev-export -h 127.0.0.1 -u magento -p magento -c configuration.json magento /path/to/export-dir

# Export a single stage
vendor/bin/ecomdev-export -h 127.0.0.1 -u magento -p magento --config-only magento /path/to/export-dir
```

### Import

```bash
# Full import (runs all stages in dependency order)
vendor/bin/ecomdev-import -h 127.0.0.1 -u magento -p magento magento /path/to/csv-dir

# Import a single stage
vendor/bin/ecomdev-import -h 127.0.0.1 -u magento -p magento --products-data-only magento /path/to/csv-dir
```

### Stage Flags (both `ecomdev-export` and `ecomdev-import`)

Passing a `--*-only` flag executes only that stage:

| Flag | Short | Scope |
| :--- | :--- | :--- |
| `--stores-only` | `-so` | Websites, store groups, store views, and sales sequences |
| `--config-only` | `-cfo` | Scoped `core_config_data` and currency exchange rates |
| `--tax-only` | `-txo` | Tax classes, rates, rules, calculations, and customer groups |
| `--customer-groups-only` | `-cgo` | Customer groups only |
| `--attributes-only` | `-a` | EAV attributes, labels, sets, options, option labels, and swatches |
| `--category-only` | `-co` | Categories, attributes, and URL rewrites |
| `--cms-only` | `-cmso` | CMS blocks and pages |
| `--products-data-only` | `-po` | Product entities, EAV data, relations, options, and legacy stock |
| `--inventory-only` | `-io` | MSI sources, stocks, source-stock links, channels, and source items |
| `--ratings-only` | `-ro` | Rating definitions and localized labels (`rating.csv`, `rating_label.csv`) |
| `--reviews-only` | `-rvo` | Rating metadata and product reviews (`rating.csv`, `rating_label.csv`, `product_review.csv`) |

### Additional Options

- `--allow-encrypted-config`: Allow exporting/importing encrypted `core_config_data` payloads. Use **only** when source and target share the exact same `app/etc/env.php` crypt key.
- `-ed` / `--encode_data` (export) and `-dd` / `--decode-data` (import): Base64-encode/decode CSV cell values.
- `-c` / `--configuration` (export): Path to a `configuration.json` file.

## Configuration (`configuration.json`)

Use `configuration.json` with `ecomdev-export -c configuration.json` to filter config paths, map or skip CSV values, or attach custom row mappers:

```json
{
  "config": {
    "allow_paths": ["catalog/", "currency/", "general/"],
    "extra_deny_paths": ["catalog/internal/"],
    "map_paths": {
      "catalog/legacy/path": "catalog/modern/path"
    }
  },
  "product_data.csv": {
    "map": {
      "attribute": {
        "manufacturer": "brand"
      }
    },
    "skip": [
      {
        "store": ["pl", "sk"]
      }
    ]
  },
  "product": {
    "mappers": {
      "product_attributes": [
        {
          "class": "EcomDev\\MagentoMigration\\CustomMappers\\PriceMapper",
          "setup": [
            ["withStore", "us_en", 1.0],
            ["withStore", "uk_en", 0.76],
            ["withStore", "eu_en", 0.89]
          ]
        }
      ]
    }
  }
}
```

By default, both export and import block environment-specific URLs (`web/{unsecure,secure}/base_*`, `web/cookie/cookie_domain`, `admin/url/`), payment settings (`payment/`), secret/key/password paths (`secret`, `private_key`, `api_key`, `api_password`), and encrypted payloads.

## Tests

The test suite uses PHPUnit 13, ParaTest, and Testcontainers (`ecomdev/testcontainers-magento-data`) to spin up clean and sample-data MariaDB containers automatically:

```bash
# Run full unit & integration test suite in parallel
./vendor/bin/paratest --display-deprecations --display-warnings --display-notices

# Run a single test class
./vendor/bin/phpunit --display-deprecations --display-warnings --display-notices tests/StoreImportTest.php
```
