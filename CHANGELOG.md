# Changelog

## [2.0.0](https://github.com/EcomDev/sync-magento-2-migration/compare/v1.0.0...v2.0.0) (2027-01-02)


### ⚠ BREAKING CHANGES

* drop Magento 1 compatibility
* switch test harness to Testcontainers JSONL snapshots and DropTable DDL
* upgrade PHP 8.4, PHPUnit 13, ParaTest, and Testcontainers dependencies

### Features

* **attribute:** add AttributeValueResolver, ResolverRegistry, and entity factories ([b5c9bcd](https://github.com/EcomDev/sync-magento-2-migration/commit/b5c9bcd568092a4310d98496bbc44a8ffbbb565d))
* **category:** recalculate children_count and resolve landing_page blocks ([42e2547](https://github.com/EcomDev/sync-magento-2-migration/commit/42e254761e29787df3a7d0ddac8e545a04b25f70))
* **cli:** expose ecomdev-import and ecomdev-export Composer binaries ([9d5970e](https://github.com/EcomDev/sync-magento-2-migration/commit/9d5970ef5ad1c5a12525375c5d3659d7f81da964))
* **cms:** add multi-store CMS page and block import/export ([725d873](https://github.com/EcomDev/sync-magento-2-migration/commit/725d873b915590fb6ed709d313348679d398b924))
* **config:** add configuration and currency rate import/export ([55d5e98](https://github.com/EcomDev/sync-magento-2-migration/commit/55d5e98530cf70731e8da884b7392779e5e18a6d))
* **customer-group:** add CustomerGroupImport and CustomerGroupExport ([e40fc36](https://github.com/EcomDev/sync-magento-2-migration/commit/e40fc36c662be8da90607c7154b96741bec3fa6d))
* drop Magento 1 compatibility ([1b2a0d0](https://github.com/EcomDev/sync-magento-2-migration/commit/1b2a0d010d1e2732648ea3d9d6b93b5d05b97db3))
* **eav:** add live table inspection and extended store/label/swatch queries to MagentoEavInfo ([32ca9cc](https://github.com/EcomDev/sync-magento-2-migration/commit/32ca9cc13c8ea6f1c8623410945d96a8d07a1735))
* **eav:** add localized labels, swatches, additional_data, and backend_model auto-generation ([74626da](https://github.com/EcomDev/sync-magento-2-migration/commit/74626da72c922cd70e0033bc002dd7cc28caaf9f))
* **eav:** expose input, attribute data for category, and unify option input processing ([0b07341](https://github.com/EcomDev/sync-magento-2-migration/commit/0b07341a4b952e420943ed16d57524d58106eaf0))
* **inventory:** add Multi-Source Inventory (MSI) import/export ([1d1bf10](https://github.com/EcomDev/sync-magento-2-migration/commit/1d1bf10167497adf4c35d9538fd2352464240945))
* **log:** add Logger interface, NullLogger, ClimateLogger, and MemoryLogger ([2c93878](https://github.com/EcomDev/sync-magento-2-migration/commit/2c9387888364e1c5630a65940a0c3bd4891da101))
* **lookup:** add CatalogLookup and ScopeCodeResolver helpers ([41290a8](https://github.com/EcomDev/sync-magento-2-migration/commit/41290a8f89e18a1166f94dd41e3d626dc0ccc036))
* **pipeline:** Full import/export pipeline, new CLI flags, and end-to-end tests ([c36aefd](https://github.com/EcomDev/sync-magento-2-migration/commit/c36aefdb8a855f2e2551fe269a5520dc09abf88a))
* **product:** add ProductBundleImport and ProductBundleInfo for bundle options and selections ([ea7547f](https://github.com/EcomDev/sync-magento-2-migration/commit/ea7547faea8845fafc520d1b8bccb51a6077ba1e))
* **product:** add ProductCustomOptionImport and ProductCustomOptionInfo for custom options ([a436704](https://github.com/EcomDev/sync-magento-2-migration/commit/a436704d9a9341f492ebd764f2718c885a9af971))
* **product:** add ProductDownloadableImport and ProductDownloadableInfo for downloadable links ([8b55acc](https://github.com/EcomDev/sync-magento-2-migration/commit/8b55acc019e320251add219e91fa5916bfb72d3b))
* **product:** add ProductLinkImport and ProductLinkInfo for product links and grouped attributes ([0e1b6ba](https://github.com/EcomDev/sync-magento-2-migration/commit/0e1b6ba43bdb562c1d349cbf1d73a6a2e8c27e4f))
* **product:** Use sub-importers and add tax class resolver, tier-price and bundle support ([471634b](https://github.com/EcomDev/sync-magento-2-migration/commit/471634b8b670c847ab3ca9a070d4f952a663b900))
* **reviews:** add streaming rating metadata and product review import/export ([15feb70](https://github.com/EcomDev/sync-magento-2-migration/commit/15feb702860ec22331e9894a1959c3f5d7205095))
* **sql:** add MigrationMapTable DDL and key-mapping helper ([0f6dfab](https://github.com/EcomDev/sync-magento-2-migration/commit/0f6dfab1cad30d8495542536e309556b0409493a))
* **sql:** add MultiSourceResolver for multi-foreign-key table lookups ([4880bba](https://github.com/EcomDev/sync-magento-2-migration/commit/4880bba840203da0a99ba98e32e794f62d0802b3))
* **sql:** add Transaction helper, SmallInteger DDL, and enhance table resolvers ([61f10ba](https://github.com/EcomDev/sync-magento-2-migration/commit/61f10ba2b252a52b12a131d7175255d772423990))
* **store:** add multi-store support ([1299b03](https://github.com/EcomDev/sync-magento-2-migration/commit/1299b031c52b8b7ac973c726ae067b91fa359381))
* **tax:** add tax class, rate, rule, and calculation import/export ([d3ea93a](https://github.com/EcomDev/sync-magento-2-migration/commit/d3ea93a2d1eafb9cc4d6234622955e63ab2b8bc2))


### Bug Fixes

* **customer:** fix store/website lookups and strict-mode defaults in CustomerImport ([a61c3a6](https://github.com/EcomDev/sync-magento-2-migration/commit/a61c3a6c47c5ce6f90e24a8804f9d6d5133b0e6d))


### Miscellaneous Chores

* switch test harness to Testcontainers JSONL snapshots and DropTable DDL ([d42e8d7](https://github.com/EcomDev/sync-magento-2-migration/commit/d42e8d788e3181dec4e2e0cb44f1adb3a1582e8c))
* upgrade PHP 8.4, PHPUnit 13, ParaTest, and Testcontainers dependencies ([49de808](https://github.com/EcomDev/sync-magento-2-migration/commit/49de808943e19b6f9bedab2a9dc8290ab1c90079))
