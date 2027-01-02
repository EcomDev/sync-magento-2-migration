<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Log\ClimateLogger;
use League\CLImate\CLImate;
use League\CLImate\Exceptions\InvalidArgumentException;

class ImportApplication
{
    public function __construct(
        private readonly ImportFactory $importFactory,
        private readonly DbFactory $dbFactory
    ) {
    }

    public static function create(): self
    {
        return new self(new ImportFactory(), new DbFactory());
    }

    public function run(CLImate $cli, ?array $argv = null): void
    {
        $this->initializeArguments($cli);
        try {
            $cli->arguments->parse($argv);

            $adapter = $this->dbFactory->crateConnectionPool(
                $cli->arguments->get('mysql_host'),
                $cli->arguments->get('mysql_user'),
                $cli->arguments->get('mysql_password'),
                $cli->arguments->get('mysql_db')
            );

            $path = $cli->arguments->get('target_path');

            if (!is_dir($path)) {
                throw new InvalidArgumentException(
                    sprintf('Import Data directory does not exists "%s" [target_path]', $path)
                );
            }

            $import = $this->importFactory->create(
                $path,
                $adapter,
                (bool)$cli->arguments->get('decode_data'),
                (bool)$cli->arguments->get('allow_encrypted_config'),
                new ClimateLogger($cli)
            );

            $this->executeStages($cli, $import);
        } catch (InvalidArgumentException $e) {
            $cli->error($e->getMessage());
            $cli->usage();
        }
    }

    private function executeStages(CLImate $cli, Import $import): void
    {
        $stages = [
            'stores_only' => $import->importStores(...),
            'config_only' => $import->importConfig(...),
            'tax_only' => $import->importTax(...),
            'customer_groups_only' => $import->importCustomerGroups(...),
            'attributes_only' => $import->importAttributesOnly(...),
            'category_only' => $import->importCategories(...),
            'cms_only' => $import->importCms(...),
            'products_data_only' => $import->importProductsDataOnly(...),
            'inventory_only' => $import->importInventory(...),
            'ratings_only' => $import->importRatings(...),
            'reviews_only' => $import->importReviews(...),
        ];

        foreach ($stages as $option => $stage) {
            if ($cli->arguments->get($option)) {
                $stage();
                return;
            }
        }

        $import->importAll();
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

        $cli->arguments->add('mysql_db', [
            'description' => 'Database Name',
            'required' => true
        ]);

        $cli->arguments->add('target_path', [
            'description' => 'Import Data Directory',
            'required' => true
        ]);

        $cli->arguments->add('stores_only', [
            'prefix' => 'so',
            'longPrefix' => 'stores-only',
            'description' => 'Only import multi-store topology',
            'noValue' => true,
        ]);

        $cli->arguments->add('config_only', [
            'prefix' => 'cfo',
            'longPrefix' => 'config-only',
            'description' => 'Only import scoped configuration data and currency rates',
            'noValue' => true,
        ]);

        $cli->arguments->add('tax_only', [
            'prefix' => 'txo',
            'longPrefix' => 'tax-only',
            'description' => 'Only import tax classes, rates, rules, calculations, and customer groups',
            'noValue' => true,
        ]);

        $cli->arguments->add('customer_groups_only', [
            'prefix' => 'cgo',
            'longPrefix' => 'customer-groups-only',
            'description' => 'Only import customer groups',
            'noValue' => true,
        ]);

        $cli->arguments->add('cms_only', [
            'prefix' => 'cmso',
            'longPrefix' => 'cms-only',
            'description' => 'Only import CMS blocks and pages',
            'noValue' => true,
        ]);

        $cli->arguments->add('attributes_only', [
            'prefix' => 'a',
            'longPrefix' => 'attributes-only',
            'description' => 'Only import Attribute data',
            'noValue' => true,
        ]);

        $cli->arguments->add('products_data_only', [
            'prefix' => 'po',
            'longPrefix' => 'products-data-only',
            'description' => 'Only import product base & EAV data',
            'noValue' => true,
        ]);

        $cli->arguments->add('category_only', [
            'prefix' => 'co',
            'longPrefix' => 'category-only',
            'description' => 'Only import categories',
            'noValue' => true,
        ]);

        $cli->arguments->add('inventory_only', [
            'prefix' => 'io',
            'longPrefix' => 'inventory-only',
            'description' => 'Only import MSI inventory sources, stocks, channels, and source items',
            'noValue' => true,
        ]);

        $cli->arguments->add('ratings_only', [
            'prefix' => 'ro',
            'longPrefix' => 'ratings-only',
            'description' => 'Only import rating definitions and localized labels',
            'noValue' => true,
        ]);

        $cli->arguments->add('reviews_only', [
            'prefix' => 'rvo',
            'longPrefix' => 'reviews-only',
            'description' => 'Only import rating metadata and product reviews',
            'noValue' => true,
        ]);

        $cli->arguments->add('allow_encrypted_config', [
            'longPrefix' => 'allow-encrypted-config',
            'description' => 'Allow importing encrypted core_config_data payloads',
            'noValue' => true,
        ]);

        $cli->arguments->add('decode_data', [
            'prefix' => 'dd',
            'longPrefix' => 'decode-data',
            'description' => 'Base64 decode CSV data',
            'noValue' => true,
        ]);
    }
}
