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

    /**
     * Parse pipe- or comma-separated storefront store codes (or "all" for all active storefront stores).
     *
     * @param array<string, int> $storeMap
     * @param array<string, int> $activeStoreMap
     * @return list<int>
     */
    public static function parseStorefrontStoreIds(
        string $rawStores,
        array $storeMap,
        array $activeStoreMap
    ): array {
        if ($rawStores === '') {
            return [];
        }

        $tokens = preg_split('/[|,]/', $rawStores);
        if (!is_array($tokens)) {
            return [];
        }

        $storeIds = [];
        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }

            if ($token === 'all') {
                foreach ($activeStoreMap as $storeId) {
                    $storeIds[$storeId] = $storeId;
                }
            } elseif (isset($storeMap[$token])) {
                $storeId = $storeMap[$token];
                $storeIds[$storeId] = $storeId;
            }
        }

        ksort($storeIds);

        return array_values($storeIds);
    }
}
