<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

class TaxClassValueResolver implements AttributeValueResolver
{
    /** @var array<string, int> */
    private readonly array $idByName;

    /**
     * @param array<int, string> $nameById
     */
    public function __construct(
        private readonly array $nameById
    ) {
        $this->idByName = array_flip($nameById);
    }

    public function resolveId(string $value, int $storeId = 0): string|int|null
    {
        if (is_numeric($value)) {
            return (int)$value;
        }

        return $this->idByName[$value] ?? null;
    }

    public function resolveLabel(string|int $id, int $storeId = 0): string
    {
        if ((string)$id === '0') {
            return '0';
        }

        return $this->nameById[(int)$id] ?? '';
    }
}
