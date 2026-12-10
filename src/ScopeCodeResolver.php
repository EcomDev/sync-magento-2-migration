<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

class ScopeCodeResolver
{
    /**
     * @param array<string, int> $storeMap
     */
    public static function resolveStoreId(string $storeCode, array $storeMap): ?int
    {
        if ($storeCode === '' || $storeCode === 'admin') {
            return 0;
        }

        return $storeMap[$storeCode] ?? null;
    }

    /**
     * @param array<string, int> $websiteMap
     */
    public static function resolveWebsiteId(string $websiteCode, array $websiteMap): ?int
    {
        if ($websiteCode === '' || $websiteCode === 'admin' || $websiteCode === '0') {
            return 0;
        }

        return $websiteMap[$websiteCode] ?? null;
    }

    /**
     * @param array<int, int|string> $storeIdToCode
     * @param array<string, string> $configuredStoreMap
     */
    public static function resolveExportedStoreCode(
        int $storeId,
        array $storeIdToCode,
        array $configuredStoreMap
    ): string {
        if ($storeId === 0 || !isset($storeIdToCode[$storeId])) {
            return '';
        }

        return $configuredStoreMap[(string)$storeIdToCode[$storeId]] ?? '';
    }
}
