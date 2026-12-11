<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

class MultiValueResolver implements AttributeValueResolver
{
    public function __construct(
        private readonly AttributeValueResolver $valueResolver,
        private readonly string $separator = ','
    ) {
    }

    public function resolveId(string $value, int $storeId = 0): string|int|null
    {
        $resolvedIds = [];
        foreach (explode($this->separator, $value) as $part) {
            $resolvedId = $this->valueResolver->resolveId($part, $storeId);
            if ($resolvedId !== null) {
                $resolvedIds[] = (string)$resolvedId;
            }
        }

        return $resolvedIds ? implode($this->separator, $resolvedIds) : null;
    }

    public function resolveLabel(string|int $id, int $storeId = 0): string
    {
        $labels = [];
        foreach (explode($this->separator, (string)$id) as $part) {
            $label = $this->valueResolver->resolveLabel($part, $storeId);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return implode($this->separator, $labels);
    }
}
