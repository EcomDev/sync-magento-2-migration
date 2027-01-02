<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Log\Logger;
use EcomDev\MagentoMigration\Log\NullLogger;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use Laminas\Db\Metadata\Source\Factory as MetadataFactory;
use Laminas\Db\Sql\Sql;

class ImportFactory
{
    public function create(
        string $directory,
        ConnectionPool $connectionPool,
        bool $decodeData = false,
        bool $allowEncryptedConfig = false,
        Logger $logger = new NullLogger()
    ): Import {
        $adapter = $connectionPool->createConnection();
        $readAdapter = $connectionPool->createConnection();

        $sql = new Sql($adapter);
        $readSql = new Sql($readAdapter);
        $eavInfo = new MagentoEavInfo($sql);
        $resolverFactory = new TableResolverFactory($sql);
        $lookup = new CatalogLookup($eavInfo, $sql);

        return new Import(
            new CsvFactory($directory, $decodeData),
            new StoreImport($eavInfo, $sql, $lookup),
            new ConfigImport(
                $eavInfo,
                $sql,
                new ConfigPathFilter(allowEncrypted: $allowEncryptedConfig),
                $logger
            ),
            new TaxImport($eavInfo, $sql, $resolverFactory, $lookup),
            new EavMetadataImport($sql, $eavInfo),
            new CategoryImport(
                $eavInfo,
                $sql,
                $readSql,
                MetadataFactory::createSourceFromAdapter($adapter),
                logger: $logger
            ),
            new CmsImport($eavInfo, $sql, $resolverFactory, $lookup),
            new ProductImport(
                $eavInfo,
                $sql,
                $resolverFactory,
                $lookup,
                logger: $logger
            ),
            new InventoryImport($eavInfo, $sql),
            new CustomerImport($sql, $eavInfo, $resolverFactory),
            new RatingImport($eavInfo, $sql),
            new ReviewImport($eavInfo, $sql, $readSql, $resolverFactory, $logger)
        );
    }
}
