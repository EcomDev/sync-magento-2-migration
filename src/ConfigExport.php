<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;

class ConfigExport
{
    private const string TABLE_NAME = 'core_config_data';
    private const array TABLE_COLUMNS = ['scope', 'scope_id', 'path', 'value'];
    private const array CSV_COLUMNS = ['scope', 'scope_code', 'path', 'value'];

    private const string CURRENCY_RATE_TABLE_NAME = 'directory_currency_rate';
    private const array CURRENCY_RATE_CSV_COLUMNS = ['currency_from', 'currency_to', 'rate'];

    private const string SCOPE_DEFAULT = 'default';
    private const string SCOPE_WEBSITES = 'websites';
    private const string SCOPE_STORES = 'stores';

    private readonly ConfigPathFilter $filter;

    public function __construct(
        private readonly MagentoEavInfo $info,
        private readonly Sql $sql,
        private readonly CsvFactory $csvFactory,
        ?ConfigPathFilter $filter = null
    ) {
        $this->filter = $filter ?? new ConfigPathFilter();
    }

    public static function createFromAdapter(
        Adapter $adapter,
        CsvFactory $csvFactory,
        ?ConfigPathFilter $filter = null
    ): self {
        return new self(
            MagentoEavInfo::createFromAdapter($adapter),
            new Sql($adapter),
            $csvFactory,
            $filter
        );
    }

    public function exportConfig(string $fileName = 'config.csv'): void
    {
        $writer = $this->csvFactory->createWriter($fileName, self::CSV_COLUMNS);

        $websiteIdToCode = array_flip($this->info->fetchDirectWebsiteMap());
        $storeIdToCode = array_flip($this->info->fetchStoreMap());

        $select = $this->buildConfigSelect();

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $exportRow = $this->formatExportRow($row, $websiteIdToCode, $storeIdToCode);
            if ($exportRow !== null) {
                $writer->write($exportRow);
            }
        }
    }

    public function exportCurrencyRates(string $fileName = 'currency_rate.csv'): void
    {
        $writer = $this->csvFactory->createWriter($fileName, self::CURRENCY_RATE_CSV_COLUMNS);
        $select = $this->sql->select(self::CURRENCY_RATE_TABLE_NAME)
            ->columns(self::CURRENCY_RATE_CSV_COLUMNS)
            ->order(['currency_from ASC', 'currency_to ASC']);

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $writer->write([
                'currency_from' => (string)$row['currency_from'],
                'currency_to' => (string)$row['currency_to'],
                'rate' => (string)$row['rate'],
            ]);
        }
    }

    private function buildConfigSelect(): Select
    {
        return $this->sql->select(self::TABLE_NAME)
            ->columns(self::TABLE_COLUMNS)
            ->order(['scope ASC', 'scope_id ASC', 'path ASC']);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, int|string> $websiteIdToCode
     * @param array<int, int|string> $storeIdToCode
     * @return null|array{scope: string, scope_code: string, path: string, value: string}
     */
    private function formatExportRow(
        array $row,
        array $websiteIdToCode,
        array $storeIdToCode
    ): ?array {
        $scope = (string)$row['scope'];
        $scopeId = (int)$row['scope_id'];
        $rawPath = (string)$row['path'];
        $value = $row['value'] !== null ? (string)$row['value'] : '';

        if (!$this->filter->isPathAllowed($rawPath) || !$this->filter->isValueAllowed($value)) {
            return null;
        }

        $scopeCode = $this->resolveScopeCode($scope, $scopeId, $websiteIdToCode, $storeIdToCode);
        if ($scopeCode === null) {
            return null;
        }

        $mappedPath = $this->filter->mapPath($rawPath);
        if (!$this->filter->isPathAllowed($mappedPath)) {
            return null;
        }

        return [
            'scope' => $scope,
            'scope_code' => $scopeCode,
            'path' => $mappedPath,
            'value' => $value,
        ];
    }

    /**
     * @param array<int, int|string> $websiteIdToCode
     * @param array<int, int|string> $storeIdToCode
     */
    private function resolveScopeCode(
        string $scope,
        int $scopeId,
        array $websiteIdToCode,
        array $storeIdToCode
    ): ?string {
        return match ($scope) {
            self::SCOPE_DEFAULT => $scopeId === 0 ? '' : null,
            self::SCOPE_WEBSITES => isset($websiteIdToCode[$scopeId]) ? (string)$websiteIdToCode[$scopeId] : null,
            self::SCOPE_STORES => isset($storeIdToCode[$scopeId]) ? (string)$storeIdToCode[$scopeId] : null,
            default => null,
        };
    }
}
