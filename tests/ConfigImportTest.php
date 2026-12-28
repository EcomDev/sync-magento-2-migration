<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Log\MemoryLogger;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ConfigImportTest extends TestCase
{
    private TestDb $testDb;

    private Adapter $connection;

    private Sql $sql;

    private MagentoEavInfo $eavInfo;

    private ConfigImport $import;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();
        $this->sql = new Sql($this->connection);
        $this->testDb->createSnapshot(
            ['store_website', 'store_group', 'store', 'core_config_data', 'directory_currency_rate'],
            $this->connection
        );
        $this->testDb->ensureMultiStoreFixture($this->connection);
        $this->eavInfo = MagentoEavInfo::createFromAdapter($this->connection);

        $this->logger = new MemoryLogger();
        $this->import = ConfigImport::createFromAdapter(
            $this->connection,
            allowEncryptedConfig: false,
            logger: $this->logger
        );
    }

    protected function tearDown(): void
    {
        $this->testDb->restoreSnapshot();
    }

    #[Test]
    public function importsDefaultWebsiteAndStoreScopedConfiguration(): void
    {
        $this->import->importConfig([
            ['scope' => 'default', 'scope_code' => '', 'path' => 'catalog/price/scope', 'value' => '1'],
            ['scope' => 'websites', 'scope_code' => 'eu', 'path' => 'currency/options/base', 'value' => 'EUR'],
            ['scope' => 'stores', 'scope_code' => 'eu_en', 'path' => 'general/locale/code', 'value' => 'en_GB'],
        ]);

        $euWebsiteId = $this->eavInfo->fetchDirectWebsiteMap()['eu'];
        $euStoreId = $this->eavInfo->fetchStoreMap()['eu_en'];

        $this->assertEquals(
            ['default' => '1', 'websites' => 'EUR', 'stores' => 'en_GB'],
            [
                'default' => $this->fetchConfigValue('default', 0, 'catalog/price/scope'),
                'websites' => $this->fetchConfigValue('websites', $euWebsiteId, 'currency/options/base'),
                'stores' => $this->fetchConfigValue('stores', $euStoreId, 'general/locale/code'),
            ]
        );
    }

    #[Test]
    public function updatesConfigurationValuesWithoutChangingPrimaryKeys(): void
    {
        $this->import->importConfig([
            ['scope' => 'default', 'scope_code' => '', 'path' => 'currency/options/allow', 'value' => 'EUR,USD'],
        ]);
        $initialConfigId = $this->fetchConfigId('default', 0, 'currency/options/allow');

        $this->import->importConfig([
            ['scope' => 'default', 'scope_code' => '', 'path' => 'currency/options/allow', 'value' => 'EUR,USD,GBP'],
        ]);

        $this->assertEquals(
            ['config_id' => $initialConfigId, 'value' => 'EUR,USD,GBP'],
            [
                'config_id' => $this->fetchConfigId('default', 0, 'currency/options/allow'),
                'value' => $this->fetchConfigValue('default', 0, 'currency/options/allow'),
            ]
        );
    }

    #[Test]
    public function skipsDeniedConfigurationPathsWithWarning(): void
    {
        $this->import->importConfig([
            ['scope' => 'default', 'scope_code' => '', 'path' => 'payment/stripe/api_key', 'value' => 'sk_live_123'],
        ]);

        $this->assertEquals(
            ['value' => null, 'warnings' => 1],
            [
                'value' => $this->fetchConfigValue('default', 0, 'payment/stripe/api_key'),
                'warnings' => count($this->logger->warnings()),
            ]
        );
    }

    #[Test]
    public function skipsEncryptedValuesByDefaultWithWarning(): void
    {
        $this->import->importConfig([
            ['scope' => 'default', 'scope_code' => '', 'path' => 'catalog/custom/token', 'value' => '0:3:AbCdEf123456=='],
        ]);

        $this->assertEquals(
            ['value' => null, 'warnings' => 1],
            [
                'value' => $this->fetchConfigValue('default', 0, 'catalog/custom/token'),
                'warnings' => count($this->logger->warnings()),
            ]
        );
    }

    #[Test]
    public function importsEncryptedValuesWhenExplicitlyAllowed(): void
    {
        $encryptedImport = ConfigImport::createFromAdapter($this->connection, allowEncryptedConfig: true);

        $encryptedImport->importConfig([
            ['scope' => 'default', 'scope_code' => '', 'path' => 'catalog/custom/token', 'value' => '0:3:AbCdEf123456=='],
        ]);

        $this->assertEquals('0:3:AbCdEf123456==', $this->fetchConfigValue('default', 0, 'catalog/custom/token'));
    }

    #[Test]
    public function skipsUnknownWebsiteOrStoreScopeCodesWithWarning(): void
    {
        $this->import->importConfig([
            ['scope' => 'websites', 'scope_code' => 'unknown_ws', 'path' => 'currency/options/base', 'value' => 'CHF'],
        ]);

        $this->assertCount(1, $this->logger->warnings());
    }

    #[Test]
    public function importsCurrencyExchangeRatesWithFullDecimalPrecision(): void
    {
        $this->import->importCurrencyRates([
            ['currency_from' => 'EUR', 'currency_to' => 'USD', 'rate' => '1.084523000000'],
            ['currency_from' => 'EUR', 'currency_to' => 'GBP', 'rate' => '0.856712345678'],
        ]);

        $this->assertEquals(
            ['USD' => '1.084523000000', 'GBP' => '0.856712345678'],
            [
                'USD' => $this->fetchCurrencyRate('EUR', 'USD'),
                'GBP' => $this->fetchCurrencyRate('EUR', 'GBP'),
            ]
        );
    }

    #[Test]
    public function updatesExistingCurrencyExchangeRateInPlace(): void
    {
        $this->import->importCurrencyRates([
            ['currency_from' => 'EUR', 'currency_to' => 'USD', 'rate' => '1.084523000000'],
        ]);

        $this->import->importCurrencyRates([
            ['currency_from' => 'EUR', 'currency_to' => 'USD', 'rate' => '1.091234567890'],
        ]);

        $this->assertEquals('1.091234567890', $this->fetchCurrencyRate('EUR', 'USD'));
    }

    #[Test]
    public function skipsInvalidOrNonPositiveCurrencyExchangeRates(): void
    {
        $this->import->importCurrencyRates([
            ['currency_from' => 'EUR', 'currency_to' => 'CHF', 'rate' => '0'],
            ['currency_from' => 'EUR', 'currency_to' => 'SEK', 'rate' => '-1.5'],
            ['currency_from' => '', 'currency_to' => 'DKK', 'rate' => '7.45'],
        ]);

        $this->assertEquals(
            ['CHF' => null, 'SEK' => null, 'DKK' => null],
            [
                'CHF' => $this->fetchCurrencyRate('EUR', 'CHF'),
                'SEK' => $this->fetchCurrencyRate('EUR', 'SEK'),
                'DKK' => $this->fetchCurrencyRate('', 'DKK'),
            ]
        );
    }

    private function fetchCurrencyRate(string $currencyFrom, string $currencyTo): ?string
    {
        $select = $this->sql->select('directory_currency_rate')
            ->columns(['rate'])
            ->where(['currency_from' => $currencyFrom, 'currency_to' => $currencyTo]);
        $row = $this->sql->prepareStatementForSqlObject($select)->execute()->current();

        return is_array($row) ? (string)$row['rate'] : null;
    }

    private function fetchConfigValue(string $scope, int $scopeId, string $path): ?string
    {
        $select = $this->sql->select('core_config_data')
            ->columns(['value'])
            ->where(['scope' => $scope, 'scope_id' => $scopeId, 'path' => $path]);
        $rows = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute()));

        if (!$rows) {
            return null;
        }

        return $rows[0]['value'] !== null ? (string)$rows[0]['value'] : null;
    }

    private function fetchConfigId(string $scope, int $scopeId, string $path): ?int
    {
        $select = $this->sql->select('core_config_data')
            ->columns(['config_id'])
            ->where(['scope' => $scope, 'scope_id' => $scopeId, 'path' => $path]);
        $rows = array_values(iterator_to_array($this->sql->prepareStatementForSqlObject($select)->execute()));

        return $rows ? (int)$rows[0]['config_id'] : null;
    }
}
