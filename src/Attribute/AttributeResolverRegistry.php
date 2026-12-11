<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

class AttributeResolverRegistry implements ResolverRegistry
{
    /**
     * @param array<string, AttributeValueResolver> $resolvers
     */
    public function __construct(
        private readonly array $resolvers
    ) {
    }

    public function forAttribute(string $code): ?AttributeValueResolver
    {
        return $this->resolvers[$code] ?? null;
    }
}
