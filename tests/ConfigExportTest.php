<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MySQL2JSONL\Import\ImportMode;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ConfigExportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private TestDirectory $exportDirectory;

    private CsvFactory $csvFactory;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->testDb->createSnapshot(
            ['store_website', 'store_group', 'store', 'core_config_data', 'directory_currency_rate'],
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);
        $this->testDb->importFixture(__DIR__ . '/fixture/config-export', ImportMode::Truncate, $this->connection);

        $this->exportDirectory = TestDirectory::create();
        $this->csvFactory = new CsvFactory($this->exportDirectory->resolvePath(''));
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function exportsAllowedScopedConfigExcludingSecretsAndEncryptedValues(): void
    {
        ConfigExport::createFromAdapter($this->connection, $this->csvFactory)->exportConfig();

        $this->assertEquals(
            [
                ['scope' => 'default', 'scope_code' => '', 'path' => 'catalog/price/scope', 'value' => '1'],
                ['scope' => 'stores', 'scope_code' => 'uk_en', 'path' => 'general/locale/code', 'value' => 'en_GB'],
                ['scope' => 'websites', 'scope_code' => 'uk', 'path' => 'currency/options/base', 'value' => 'GBP'],
            ],
            $this->readExportedConfig()
        );
    }

    #[Test]
    public function includesEncryptedConfigValuesWhenFilterAllowsEncrypted(): void
    {
        $filter = new ConfigPathFilter(allowEncrypted: true);

        ConfigExport::createFromAdapter($this->connection, $this->csvFactory, $filter)->exportConfig();

        $this->assertThat(
            $this->readExportedConfig(),
            $this->containsEqual([
                'scope' => 'default',
                'scope_code' => '',
                'path' => 'catalog/custom/token',
                'value' => '0:3:SecretPayload',
            ])
        );
    }

    #[Test]
    public function appliesAllowlistAndPathMappingOnExport(): void
    {
        $filter = ConfigPathFilter::fromOptions([
            'allow_paths' => ['catalog/'],
            'map_paths' => ['catalog/price/scope' => 'catalog/price/scope_mapped'],
        ]);

        ConfigExport::createFromAdapter($this->connection, $this->csvFactory, $filter)->exportConfig();

        $this->assertEquals(
            [
                ['scope' => 'default', 'scope_code' => '', 'path' => 'catalog/price/scope_mapped', 'value' => '1'],
            ],
            $this->readExportedConfig()
        );
    }

    #[Test]
    public function exportsCurrencyExchangeRatesToCsv(): void
    {
        ConfigImport::createFromAdapter($this->connection)->importCurrencyRates([
            ['currency_from' => 'EUR', 'currency_to' => 'CHF', 'rate' => '0.941234567890'],
            ['currency_from' => 'EUR', 'currency_to' => 'GBP', 'rate' => '0.856712345678'],
        ]);

        ConfigExport::createFromAdapter($this->connection, $this->csvFactory)->exportCurrencyRates();

        $this->assertThat(
            iterator_to_array($this->csvFactory->createReader('currency_rate.csv')),
            $this->logicalAnd(
                $this->containsEqual(['currency_from' => 'EUR', 'currency_to' => 'CHF', 'rate' => '0.941234567890']),
                $this->containsEqual(['currency_from' => 'EUR', 'currency_to' => 'GBP', 'rate' => '0.856712345678'])
            )
        );
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readExportedConfig(): array
    {
        return iterator_to_array($this->csvFactory->createReader('config.csv'));
    }
}
