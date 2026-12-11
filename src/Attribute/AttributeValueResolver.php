<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

interface AttributeValueResolver
{
    public function resolveId(string $value, int $storeId = 0): string|int|null;

    public function resolveLabel(string|int $id, int $storeId = 0): string;
}
