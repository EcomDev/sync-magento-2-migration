<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

interface ResolverRegistry
{
    public function forAttribute(string $code): ?AttributeValueResolver;
}
