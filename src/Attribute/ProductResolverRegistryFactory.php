<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

use EcomDev\MagentoMigration\CatalogLookup;
use EcomDev\MagentoMigration\MagentoEavInfo;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class ProductResolverRegistryFactory
{
    private readonly OptionResolverFactory $optionResolverFactory;

    public function __construct(
        MagentoEavInfo $info,
        private readonly CatalogLookup $lookup
    ) {
        $this->optionResolverFactory = new OptionResolverFactory($info);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $sql = new Sql($adapter);
        $info = new MagentoEavInfo($sql);

        return new self($info, new CatalogLookup($info, $sql));
    }

    /**
     * @param array<string, array{type?: string, input?: string}> $attributes
     */
    public function create(array $attributes): ResolverRegistry
    {
        $resolvers = $this->optionResolverFactory->create('catalog_product', $attributes);

        if (isset($attributes['tax_class_id'])) {
            $resolvers['tax_class_id'] = new TaxClassValueResolver(
                $this->lookup->fetchTaxClassNameById('PRODUCT')
            );
        }

        return new AttributeResolverRegistry($resolvers);
    }
}
