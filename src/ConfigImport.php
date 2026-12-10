<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class ConfigImport
{
    private const string TABLE_NAME = 'core_config_data';
    private const array TABLE_COLUMNS = ['scope', 'scope_id', 'path', 'value'];

    private const string CURRENCY_RATE_TABLE_NAME = 'directory_currency_rate';
    private const array CURRENCY_RATE_COLUMNS = ['currency_from', 'currency_to', 'rate'];

    private const string SCOPE_DEFAULT = 'default';
    private const string SCOPE_WEBSITES = 'websites';
    private const string SCOPE_STORES = 'stores';

    private readonly ConfigPathFilter $filter;

    /** @var null|\Closure(string):void */
    private readonly ?\Closure $warningLogger;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        ?ConfigPathFilter $filter = null,
        ?callable $warningLogger = null
    ) {
        $this->filter = $filter ?? new ConfigPathFilter();
        $this->warningLogger = $warningLogger !== null ? $warningLogger(...) : null;
    }

    public static function createFromAdapter(
        Adapter $adapter,
        bool $allowEncryptedConfig = false,
        ?callable $warningLogger = null
    ): self {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter),
            new ConfigPathFilter(allowEncrypted: $allowEncryptedConfig),
            $warningLogger
        );
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importConfig(iterable $rows): void
    {
        $websiteMap = $this->info->fetchDirectWebsiteMap();
        $storeMap = $this->info->fetchStoreMap();

        $pending = $this->collectPendingRows($rows, $websiteMap, $storeMap);
        if (!$pending) {
            return;
        }

        Transaction::run($this->sql, function () use ($pending): void {
            $this->upsertRows($pending);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    public function importCurrencyRates(iterable $rows): void
    {
        $pendingRates = [];
        foreach ($rows as $row) {
            $currencyFrom = (string)($row['currency_from'] ?? '');
            $currencyTo = (string)($row['currency_to'] ?? '');
            $rate = (string)($row['rate'] ?? '');

            if ($currencyFrom === '' || $currencyTo === '' || !is_numeric($rate) || (float)$rate <= 0.0) {
                continue;
            }

            $pendingRates[$currencyFrom . '|' . $currencyTo] = [$currencyFrom, $currencyTo, $rate];
        }

        if (!$pendingRates) {
            return;
        }

        Transaction::run($this->sql, function () use ($pendingRates): void {
            $insert = InsertOnDuplicate::create(self::CURRENCY_RATE_TABLE_NAME, self::CURRENCY_RATE_COLUMNS)
                ->onDuplicate(['rate']);

            foreach ($pendingRates as [$currencyFrom, $currencyTo, $rate]) {
                $insert = $insert
                    ->withRow($currencyFrom, $currencyTo, $rate)
                    ->flushIfLimitReached($this->sql);
            }

            $insert->executeIfNotEmpty($this->sql);
        });
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @param array<string, int> $websiteMap
     * @param array<string, int> $storeMap
     * @return array<string, array{0: string, 1: int, 2: string, 3: ?string}>
     */
    private function collectPendingRows(iterable $rows, array $websiteMap, array $storeMap): array
    {
        $pending = [];
        foreach ($rows as $row) {
            $prepared = $this->prepareRow($row, $websiteMap, $storeMap);
            if ($prepared === null) {
                continue;
            }

            [$scope, $scopeId, $path] = $prepared;
            $pending[sprintf('%s|%d|%s', $scope, $scopeId, $path)] = $prepared;
        }

        return $pending;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int> $websiteMap
     * @param array<string, int> $storeMap
     * @return null|array{0: string, 1: int, 2: string, 3: ?string}
     */
    private function prepareRow(array $row, array $websiteMap, array $storeMap): ?array
    {
        $scope = (string)($row['scope'] ?? self::SCOPE_DEFAULT);
        $scopeCode = (string)($row['scope_code'] ?? '');
        $rawPath = (string)($row['path'] ?? '');
        $path = $this->filter->mapPath($rawPath);
        $value = isset($row['value']) ? (string)$row['value'] : null;

        if (!$this->filter->isPathAllowed($path)) {
            $this->warn(sprintf('Skipping denied config path "%s"', $path));
            return null;
        }

        if (!$this->filter->isValueAllowed($value)) {
            $this->warn(sprintf('Skipping encrypted config value at path "%s"', $path));
            return null;
        }

        $scopeId = $this->resolveScopeId($scope, $scopeCode, $websiteMap, $storeMap);
        if ($scopeId === null) {
            return null;
        }

        return [$scope, $scopeId, $path, $value];
    }

    /**
     * @param array<string, array{0: string, 1: int, 2: string, 3: ?string}> $rows
     */
    private function upsertRows(array $rows): void
    {
        $insert = InsertOnDuplicate::create(self::TABLE_NAME, self::TABLE_COLUMNS)
            ->onDuplicate(['value']);

        foreach ($rows as [$scope, $scopeId, $path, $value]) {
            $insert = $insert
                ->withRow($scope, $scopeId, $path, $value)
                ->flushIfLimitReached($this->sql);
        }

        $insert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param array<string, int> $websiteMap
     * @param array<string, int> $storeMap
     */
    private function resolveScopeId(
        string $scope,
        string $scopeCode,
        array $websiteMap,
        array $storeMap
    ): ?int {
        if ($scope === self::SCOPE_DEFAULT) {
            return 0;
        }

        if ($scope === self::SCOPE_WEBSITES) {
            return $this->resolveMappedScopeId('website', $scopeCode, $websiteMap);
        }

        if ($scope === self::SCOPE_STORES) {
            return $this->resolveMappedScopeId('store', $scopeCode, $storeMap);
        }

        $this->warn(sprintf('Skipping config for unsupported scope "%s"', $scope));
        return null;
    }

    /**
     * @param array<string, int> $scopeMap
     */
    private function resolveMappedScopeId(string $scopeLabel, string $scopeCode, array $scopeMap): ?int
    {
        if ($scopeCode === '' || !isset($scopeMap[$scopeCode])) {
            $this->warn(sprintf('Skipping config for unknown %s code "%s"', $scopeLabel, $scopeCode));
            return null;
        }

        return $scopeMap[$scopeCode];
    }

    private function warn(string $message): void
    {
        if ($this->warningLogger !== null) {
            ($this->warningLogger)($message);
        }
    }
}
