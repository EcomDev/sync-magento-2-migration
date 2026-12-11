<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

class OptionValueResolver implements AttributeValueResolver
{
    /** @var array<string, int|string> */
    private readonly array $idByLabel;

    /**
     * @param array<int|string, string> $labelById
     */
    public function __construct(
        private readonly array $labelById
    ) {
        $this->idByLabel = array_flip($labelById);
    }

    public function resolveId(string $value, int $storeId = 0): string|int|null
    {
        return $this->idByLabel[$value] ?? null;
    }

    public function resolveLabel(string|int $id, int $storeId = 0): string
    {
        return $this->labelById[$id] ?? '';
    }
}
