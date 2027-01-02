<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class MagentoExportFactory
{
    private array $configuration = [];

    public function create(
        string $targetDirectory,
        Adapter $adapter,
        bool $encodeData = false,
        bool $allowEncryptedConfig = false
    ): MagentoExport {
        if (!is_dir($targetDirectory)) {
            mkdir($targetDirectory, 0755, true);
        }

        $csvFactory = new CsvFactory($targetDirectory, $encodeData);

        $sql = new Sql($adapter);
        $eavInfo = new MagentoEavInfo($sql);

        foreach ($this->configuration as $fileName => $options) {
            if (!is_array($options) || (!isset($options['skip']) && !isset($options['map']))) {
                continue;
            }

            $skip = $options['skip'] ?? [];
            foreach ($skip as $condition) {
                $csvFactory = $csvFactory->withSkip($fileName, $condition);
            }

            $map = $options['map'] ?? [];

            foreach ($map as $column => $values) {
                $csvFactory = $csvFactory->withMap($fileName, $column, $values);
            }
        }

        $allStoreCodes = array_keys($eavInfo->fetchStoreMap());
        $defaultStoresMap = $allStoreCodes ? array_combine($allStoreCodes, $allStoreCodes) : [];

        $configuredStores = $this->configuration['category']['stores'] ?? $defaultStoresMap;
        $configuredActiveFilter = $this->configuration['category']['active_filter'] ?? array_keys($configuredStores);

        $categoryFactory = CategoryInfoFactory::createFromAdapter($adapter)
            ->withStoreFilter($configuredActiveFilter)
            ->withStoreMap($configuredStores);

        $productFactory = ProductInfoFactory::createFromAdapter($adapter)
            ->withStoreMap($configuredStores)
            ->withIgnoredAttributes($this->configuration['product']['ignored_attributes'] ?? []);

        $customerFactory = CustomerFeedFactory::createFromAdapter($adapter);

        /** @var FeedFactory[] $mapperTypes */
        $mapperTypes = [
            'product' => $productFactory,
            'customer' => $customerFactory
        ];

        foreach ($mapperTypes as $type => $feedFactory) {
            $mappers = $this->configuration[$type]['mappers'] ?? [];
            $mapperTypes[$type] = $this->applyMapperConfiguration($mappers, $feedFactory);
        }

        $productFactory = $mapperTypes['product'];
        $customerFactory = $mapperTypes['customer'];

        $configFilter = ConfigPathFilter::fromOptions(
            is_array($this->configuration['config'] ?? null) ? $this->configuration['config'] : [],
            $allowEncryptedConfig
        );

        $rangeFactory = TableRangeConditionGeneratorFactory::createFromAdapter($adapter);

        return new MagentoExport(
            new StoreExport($sql, $csvFactory),
            new ConfigExport($eavInfo, $sql, $csvFactory, $configFilter),
            new TaxExport($sql, $csvFactory),
            new EavMetadataExport($eavInfo, $csvFactory),
            new CategoryExport($categoryFactory->create(), $csvFactory),
            new CmsExport($eavInfo, $sql, $csvFactory),
            new ProductExport(
                $productFactory->create(),
                $rangeFactory->createForTable('catalog_product_entity', 'entity_id'),
                $csvFactory
            ),
            new InventoryExport($eavInfo, $sql, $csvFactory),
            new CustomerExport(
                $customerFactory->create(),
                $rangeFactory->createForTable('customer_entity', 'entity_id'),
                $csvFactory
            ),
            new RatingExport($eavInfo, $sql, $csvFactory),
            new ReviewExport($eavInfo, $sql, $csvFactory)
        );
    }

    public function withConfiguration(array $configuration): self
    {
        $factory = clone $this;
        $factory->configuration = $configuration;
        return $factory;
    }

    private function createMapper(array $mapperConfiguration): RowMapper
    {
        $mapperClass = $mapperConfiguration['class'];
        $mapper = new $mapperClass();
        $setup = $mapperConfiguration['setup'] ?? [];
        foreach ($setup as $call) {
            $method = array_shift($call);
            $mapper = $mapper->{$method}(...$call);
        }

        return $mapper;
    }

    /**
     * @return ProductInfoFactory|CustomerFeedFactory
     */
    protected function applyMapperConfiguration(array $mappers, FeedFactory $feedFactory): FeedFactory
    {
        foreach ($mappers as $mapperCode => $mapperList) {
            foreach ($mapperList as $mapperConfiguration) {
                $feedFactory = $feedFactory->withRowMapper(
                    $mapperCode,
                    $this->createMapper($mapperConfiguration)
                );
            }
        }

        return $feedFactory;
    }
}
