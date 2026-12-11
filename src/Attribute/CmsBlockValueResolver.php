<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

class CmsBlockValueResolver implements AttributeValueResolver
{
    /**
     * @param array<string, array<int, int>> $blocksByIdentifierStore
     * @param array<int, string> $identifierByBlockId
     */
    public function __construct(
        private readonly array $blocksByIdentifierStore,
        private readonly array $identifierByBlockId
    ) {
    }

    public function resolveId(string $value, int $storeId = 0): string|int|null
    {
        if (is_numeric($value)) {
            return (int)$value;
        }

        $storeBlocks = $this->blocksByIdentifierStore[$value] ?? null;
        if ($storeBlocks === null) {
            return null;
        }

        return $storeBlocks[$storeId] ?? $storeBlocks[0] ?? current($storeBlocks);
    }

    public function resolveLabel(string|int $id, int $storeId = 0): string
    {
        return $this->identifierByBlockId[(int)$id] ?? '';
    }
}
