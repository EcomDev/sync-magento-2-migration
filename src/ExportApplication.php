<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use League\CLImate\CLImate;
use League\CLImate\Exceptions\InvalidArgumentException;

class ExportApplication
{
    public function __construct(
        private MagentoExportFactory $exportFactory,
        private readonly DbFactory $dbFactory
    ) {
    }

    public static function create(): self
    {
        return new self(new MagentoExportFactory(), new DbFactory());
    }

    public function run(CLImate $cli, ?array $argv = null): void
    {
        $this->initializeArguments($cli);
        try {
            $cli->arguments->parse($argv);

            $adapter = $this->dbFactory->createConnection(
                $cli->arguments->get('mysql_host'),
                $cli->arguments->get('mysql_user'),
                $cli->arguments->get('mysql_password'),
                $cli->arguments->get('mysql_db')
            );

            $path = $cli->arguments->get('target_path');

            $configurationFile = $cli->arguments->get('config');
            if ($configurationFile && file_exists($configurationFile)) {
                $configuration = json_decode((string)file_get_contents($configurationFile), true);
                $this->exportFactory = $this->exportFactory->withConfiguration((array)$configuration);
            }

            $export = $this->exportFactory->create(
                $path,
                $adapter,
                (bool)$cli->arguments->get('encode_data'),
                (bool)$cli->arguments->get('allow_encrypted_config')
            );

            $this->executeStages($cli, $export);
        } catch (InvalidArgumentException $e) {
            $cli->error($e->getMessage());
            $cli->usage();
        }
    }

    private function executeStages(CLImate $cli, MagentoExport $export): void
    {
        $stages = [
            'stores_only' => $export->exportStores(...),
            'config_only' => $export->exportConfig(...),
            'tax_only' => $export->exportTax(...),
            'customer_groups_only' => $export->exportCustomerGroups(...),
            'attributes_only' => $export->exportAttributes(...),
            'category_only' => $export->exportCategories(...),
            'cms_only' => $export->exportCms(...),
            'products_data_only' => $export->exportProductsDataOnly(...),
            'inventory_only' => $export->exportInventory(...),
            'ratings_only' => $export->exportRatings(...),
            'reviews_only' => $export->exportReviews(...),
        ];

        foreach ($stages as $option => $stage) {
            if ($cli->arguments->get($option)) {
                $stage();
                return;
            }
        }

        $export->exportAll();
    }

    private function initializeArguments(CLImate $cli): void
    {
        $cli->arguments->add('mysql_user', [
            'prefix' => 'u',
            'longPrefix' => 'db-user',
            'description' => 'Database User',
            'defaultValue' => get_current_user()
        ]);

        $cli->arguments->add('mysql_host', [
            'prefix' => 'h',
            'longPrefix' => 'db-host',
            'description' => 'Database Host',
            'defaultValue' => 'localhost'
        ]);

        $cli->arguments->add('mysql_password', [
            'prefix' => 'p',
            'longPrefix' => 'db-password',
            'description' => 'Database Password',
            'defaultValue' => ''
        ]);

        $cli->arguments->add('config', [
            'prefix' => 'c',
            'longPrefix' => 'configuration',
            'description' => 'JSON Configuration file',
            'defaultValue' => ''
        ]);

        $cli->arguments->add('mysql_db', [
            'description' => 'Database Name',
            'required' => true
        ]);

        $cli->arguments->add('target_path', [
            'description' => 'MagentoExport Directory',
            'required' => true
        ]);

        $cli->arguments->add('stores_only', [
            'prefix' => 'so',
            'longPrefix' => 'stores-only',
            'description' => 'Only export multi-store topology',
            'noValue' => true,
        ]);

        $cli->arguments->add('config_only', [
            'prefix' => 'cfo',
            'longPrefix' => 'config-only',
            'description' => 'Only export scoped configuration data and currency rates',
            'noValue' => true,
        ]);

        $cli->arguments->add('tax_only', [
            'prefix' => 'txo',
            'longPrefix' => 'tax-only',
            'description' => 'Only export tax classes, rates, rules, calculations, and customer groups',
            'noValue' => true,
        ]);

        $cli->arguments->add('customer_groups_only', [
            'prefix' => 'cgo',
            'longPrefix' => 'customer-groups-only',
            'description' => 'Only export customer groups',
            'noValue' => true,
        ]);

        $cli->arguments->add('cms_only', [
            'prefix' => 'cmso',
            'longPrefix' => 'cms-only',
            'description' => 'Only export CMS blocks and pages',
            'noValue' => true,
        ]);

        $cli->arguments->add('category_only', [
            'prefix' => 'co',
            'longPrefix' => 'category-only',
            'description' => 'Only export categories',
            'noValue' => true,
        ]);

        $cli->arguments->add('attributes_only', [
            'prefix' => 'a',
            'longPrefix' => 'attributes-only',
            'description' => 'Only export Attribute data',
            'noValue' => true,
        ]);

        $cli->arguments->add('products_data_only', [
            'prefix' => 'po',
            'longPrefix' => 'products-data-only',
            'description' => 'Only export product data',
            'noValue' => true,
        ]);

        $cli->arguments->add('inventory_only', [
            'prefix' => 'io',
            'longPrefix' => 'inventory-only',
            'description' => 'Only export MSI inventory sources, stocks, channels, and source items',
            'noValue' => true,
        ]);

        $cli->arguments->add('ratings_only', [
            'prefix' => 'ro',
            'longPrefix' => 'ratings-only',
            'description' => 'Only export rating definitions and localized labels',
            'noValue' => true,
        ]);

        $cli->arguments->add('reviews_only', [
            'prefix' => 'rvo',
            'longPrefix' => 'reviews-only',
            'description' => 'Only export rating metadata and product reviews',
            'noValue' => true,
        ]);

        $cli->arguments->add('allow_encrypted_config', [
            'longPrefix' => 'allow-encrypted-config',
            'description' => 'Allow exporting encrypted core_config_data payloads',
            'noValue' => true,
        ]);

        $cli->arguments->add('encode_data', [
            'prefix' => 'ed',
            'longPrefix' => 'encode_data',
            'description' => 'Base64 encode data to csv file',
            'noValue' => true,
        ]);
    }
}
