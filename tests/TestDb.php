<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\DropTableIfExists;
use EcomDev\MySQL2JSONL\Configuration;
use EcomDev\MySQL2JSONL\Export\BlockingExportTableFactory;
use EcomDev\MySQL2JSONL\Export\JsonExportOutputFactory;
use EcomDev\MySQL2JSONL\Import\BlockingImportServiceFactory;
use EcomDev\MySQL2JSONL\Import\ImportMode;
use EcomDev\MySQL2JSONL\Import\JsonImportSourceFactory;
use EcomDev\MySQL2JSONL\MySQLConfiguration;
use EcomDev\MySQL2JSONL\TableEntry;
use EcomDev\TestContainers\MagentoData\DbConnectionSettings;
use EcomDev\TestContainers\MagentoData\DbContainer;
use EcomDev\TestContainers\MagentoData\DbContainerBuilder;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\TableIdentifier;
use Laminas\Db\Sql\Where;

class TestDb
{
    private const int DEFAULT_BATCH_SIZE = 500;
    private const int DEFAULT_CONCURRENCY = 4;

    private DbFactory $dbFactory;

    private ?Adapter $snapshotAdapter = null;

    private ?TestDirectory $snapshotDirectory = null;

    /** @var array<string, true> */
    private array $baselineTables = [];

    public function __construct(?DbFactory $dbFactory = null)
    {
        $this->dbFactory = $dbFactory ?? new DbFactory();
    }

    public function getCleanSettings(): DbConnectionSettings
    {
        return $this->getCleanContainer()->getConnectionSettings();
    }

    public function getSampleDataSettings(): DbConnectionSettings
    {
        return $this->getSampleDataContainer()->getConnectionSettings();
    }

    public function createMagentoTwoConnection(): Adapter
    {
        return $this->createCleanConnectionPool()->createConnection();
    }

    public function createSampleDataConnection(): Adapter
    {
        return $this->createSampleDataConnectionPool()->createConnection();
    }

    public function createCleanConnectionPool(): ConnectionPool
    {
        $settings = $this->getCleanSettings();
        return $this->dbFactory->crateConnectionPool(
            $settings->host,
            $settings->user,
            $settings->password,
            $settings->database
        );
    }

    public function createSampleDataConnectionPool(): ConnectionPool
    {
        $settings = $this->getSampleDataSettings();
        return $this->dbFactory->crateConnectionPool(
            $settings->host,
            $settings->user,
            $settings->password,
            $settings->database
        );
    }

    public function ensureMultiStoreFixture(?Adapter $adapter = null): void
    {
        $conn = $adapter ?? $this->createMagentoTwoConnection();
        $info = MagentoEavInfo::createFromAdapter($conn);
        $stores = $info->fetchStoreMap();
        if (isset($stores['us_en'], $stores['eu_en'], $stores['uk_en'])) {
            return;
        }

        $this->importFixture(__DIR__ . '/fixture/multi-store', ImportMode::Update, $conn);
    }

    public function importFixture(
        string $directory,
        ImportMode $mode = ImportMode::Update,
        ?Adapter $adapter = null
    ): void {
        $config = $this->createJsonlConfiguration($adapter)->withImportMode($mode);
        $sourceFactory = new JsonImportSourceFactory($directory, $config);
        $importer = BlockingImportServiceFactory::createFromConfiguration($config, $sourceFactory)->create();
        $notifier = new NullProgressNotifier();

        $tables = iterator_to_array($sourceFactory->listTables());
        foreach ($tables as $table) {
            $importer->cleanTable($table);
        }

        foreach ($tables as $table) {
            $importer->importTable($table, $notifier);
        }
    }

    /**
     * @return string[]
     */
    public function listTablesLike(string $pattern, ?Adapter $adapter = null): array
    {
        $conn = $adapter ?? $this->createMagentoTwoConnection();
        $tables = $this->listBaseTables($conn);

        return array_values(array_filter($tables, static function (string $table) use ($pattern): bool {
            return preg_match($pattern, $table) === 1;
        }));
    }

    /**
     * @param list<string> $prefixes
     * @return string[]
     */
    public function listTablesByPrefixes(array $prefixes, ?Adapter $adapter = null): array
    {
        $conn = $adapter ?? $this->createMagentoTwoConnection();

        return array_values(array_filter(
            $this->listBaseTables($conn),
            static function (string $table) use ($prefixes): bool {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($table, $prefix)) {
                        return true;
                    }
                }

                return false;
            }
        ));
    }

    /**
     * @param string[] $tables
     */
    public function createSnapshot(array $tables, ?Adapter $adapter = null): void
    {
        $conn = $adapter ?? $this->createMagentoTwoConnection();
        $this->snapshotAdapter = $conn;
        $this->snapshotDirectory = TestDirectory::create();

        $existing = $this->listBaseTables($conn);
        $this->baselineTables = array_fill_keys($existing, true);

        $tablesToExport = [];
        foreach ($tables as $table) {
            if (isset($this->baselineTables[$table])) {
                $tablesToExport[$table] = $table;
            }
        }

        if (!$tablesToExport) {
            return;
        }

        $config = $this->createJsonlConfiguration($conn);
        $exporter = (new BlockingExportTableFactory(
            $config,
            new JsonExportOutputFactory($this->snapshotDirectory->resolvePath(''))
        ))->create();
        $notifier = new NullProgressNotifier();

        foreach ($tablesToExport as $table) {
            $exporter->exportTable(TableEntry::fromName($table), $notifier);
        }
    }

    public function restoreSnapshot(): void
    {
        if (!$this->snapshotAdapter || (!$this->snapshotDirectory && !$this->baselineTables)) {
            return;
        }

        $conn = $this->snapshotAdapter;
        $this->execSql($conn, 'SET FOREIGN_KEY_CHECKS=0');

        try {
            $sql = new Sql($conn);
            $currentTables = $this->listBaseTables($conn);
            foreach ($currentTables as $table) {
                if (!isset($this->baselineTables[$table])) {
                    $this->execSql($conn, $sql->buildSqlString(new DropTableIfExists($table)));
                }
            }

            if ($this->snapshotDirectory !== null) {
                $this->importFixture(
                    $this->snapshotDirectory->resolvePath(''),
                    ImportMode::Truncate,
                    $conn
                );
            }
        } finally {
            $this->execSql($conn, 'SET FOREIGN_KEY_CHECKS=1');
            $this->snapshotDirectory = null;
            $this->baselineTables = [];
            $this->snapshotAdapter = null;
        }
    }

    public function createJsonlConfiguration(?Adapter $adapter = null): Configuration
    {
        if ($adapter !== null) {
            $params = $adapter->getDriver()->getConnection()->getConnectionParameters();
            $host = (string)($params['hostname'] ?? '127.0.0.1');
            $port = (int)($params['port'] ?? 3306);
            $user = (string)($params['username'] ?? '');
            $password = (string)($params['password'] ?? '');
            $database = (string)($params['database'] ?? '');
            $charset = (string)($params['charset'] ?? 'utf8mb4');
        } else {
            $fallback = $this->getCleanSettings();
            $host = $fallback->host;
            $port = $fallback->port;
            $user = $fallback->user;
            $password = $fallback->password;
            $database = $fallback->database;
            $charset = $fallback->charset;
        }

        if (str_contains($host, ':')) {
            [$host, $portPart] = explode(':', $host, 2);
            if (ctype_digit($portPart)) {
                $port = (int)$portPart;
            }
        }

        $mysqlConfig = MySQLConfiguration::fromHost($host, $database)
            ->withPort($port)
            ->withCharset($charset)
            ->withCredentials($user, $password);

        return Configuration::fromMySQLConfiguration($mysqlConfig, self::DEFAULT_CONCURRENCY)
            ->withBatchSize(self::DEFAULT_BATCH_SIZE);
    }

    private function getCleanContainer(): DbContainer
    {
        $distribution = $_ENV['MAGENTO_DATA_DISTRIBUTION'] ?? 'magento';
        $builder = DbContainerBuilder::mariadb()->withDistribution($distribution);
        if (!empty($_ENV['MAGENTO_DATA_VERSION'])) {
            $builder = $builder->withMagentoVersion((string)$_ENV['MAGENTO_DATA_VERSION']);
        }

        /** @var DbContainer $container */
        $container = $builder->shared('magento2-clean');
        return $container;
    }

    private function getSampleDataContainer(): DbContainer
    {
        $distribution = $_ENV['MAGENTO_DATA_DISTRIBUTION'] ?? 'magento';
        $builder = DbContainerBuilder::mariadb()
            ->withDistribution($distribution)
            ->withSampleData();
        if (!empty($_ENV['MAGENTO_DATA_VERSION'])) {
            $builder = $builder->withMagentoVersion((string)$_ENV['MAGENTO_DATA_VERSION']);
        }

        /** @var DbContainer $container */
        $container = $builder->shared('magento2-sampledata');
        return $container;
    }

    /**
     * @return string[]
     */
    private function listBaseTables(Adapter $adapter): array
    {
        $sql = new Sql($adapter);
        $select = $sql->select(new TableIdentifier('TABLES', 'information_schema'))
            ->columns(['table_name' => 'TABLE_NAME'])
            ->where(static function (Where $where): void {
                $where->literal('TABLE_SCHEMA = DATABASE()');
                $where->equalTo('TABLE_TYPE', 'BASE TABLE');
            })
            ->order('TABLE_NAME ASC');

        $tables = [];
        foreach ($sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $tables[] = (string)$row['table_name'];
        }

        return $tables;
    }

    private function execSql(Adapter $adapter, string $sql): void
    {
        $adapter->getDriver()->createStatement($sql)->execute();
    }
}
