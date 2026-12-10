<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Product;

use EcomDev\MagentoMigration\Sql\Identifier;
use EcomDev\MagentoMigration\Sql\IdentifierNotResolved;
use EcomDev\MagentoMigration\Sql\IdResolver;
use EcomDev\MagentoMigration\Sql\InsertOnDuplicate;
use EcomDev\MagentoMigration\Sql\TableResolverFactory;
use EcomDev\MagentoMigration\Sql\Transaction;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;

class ProductLinkImport
{
    private const int BATCH_SIZE = 2000;

    private const array LINK_TYPE_ALIASES = [
        'related' => 'relation',
        'relation' => 'relation',
        'upsell' => 'up_sell',
        'up_sell' => 'up_sell',
        'crosssell' => 'cross_sell',
        'cross_sell' => 'cross_sell',
    ];

    public function __construct(
        private readonly Sql $sql,
        private readonly TableResolverFactory $resolverFactory
    ) {
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $sql = new Sql($adapter);
        return new self(
            $sql,
            new TableResolverFactory($sql)
        );
    }

    /**
     * @param iterable<array<string, mixed>> $groupedRelations
     */
    public function importGroupedRelations(iterable $groupedRelations): void
    {
        $linkTypeMap = $this->fetchLinkTypeMap();
        if (!isset($linkTypeMap['super'])) {
            return;
        }

        $superLinkTypeId = $linkTypeMap['super'];
        $linkAttributes = $this->fetchLinkAttributeMap();

        $normalizedRows = (static function (iterable $rows) use ($superLinkTypeId): \Generator {
            foreach ($rows as $row) {
                yield [
                    'product_sku' => (string)($row['product_sku'] ?? ''),
                    'linked_product_sku' => (string)($row['linked_product_sku'] ?? ''),
                    'link_type_id' => $superLinkTypeId,
                    'position' => $row['position'] ?? '',
                    'qty' => $row['qty'] ?? '',
                ];
            }
        })($groupedRelations);

        $this->importResolvedLinks($normalizedRows, $linkAttributes);
    }

    /**
     * @param iterable<array<string, mixed>> $links
     */
    public function importProductLinks(iterable $links): void
    {
        $linkTypeMap = $this->fetchLinkTypeMap();
        $linkAttributes = $this->fetchLinkAttributeMap();

        $normalizedRows = (static function (iterable $rows) use ($linkTypeMap): \Generator {
            foreach ($rows as $row) {
                $rawLinkType = strtolower((string)($row['link_type'] ?? ''));
                $canonicalLinkType = self::LINK_TYPE_ALIASES[$rawLinkType] ?? null;
                if ($canonicalLinkType === null || !isset($linkTypeMap[$canonicalLinkType])) {
                    continue;
                }

                yield [
                    'product_sku' => (string)($row['product_sku'] ?? ''),
                    'linked_product_sku' => (string)($row['linked_product_sku'] ?? ''),
                    'link_type_id' => $linkTypeMap[$canonicalLinkType],
                    'position' => $row['position'] ?? '',
                    'qty' => $row['qty'] ?? '',
                ];
            }
        })($links);

        $this->importResolvedLinks($normalizedRows, $linkAttributes);
    }

    /**
     * @param iterable<array{product_sku: string, linked_product_sku: string, link_type_id: int, position: mixed, qty: mixed}> $rows
     * @param array<int, array<string, int>> $linkAttributes
     */
    private function importResolvedLinks(iterable $rows, array $linkAttributes): void
    {
        $productResolver = $this->resolverFactory->createSingleValueResolver(
            'catalog_product_entity',
            'sku',
            'entity_id'
        );

        $skuIdentifiers = [];
        $buffered = [];

        foreach ($rows as $row) {
            $productSku = $row['product_sku'];
            $linkedProductSku = $row['linked_product_sku'];
            if ($productSku === '' || $linkedProductSku === '') {
                continue;
            }

            $skuIdentifiers[$productSku] ??= $productResolver->unresolved($productSku);
            $skuIdentifiers[$linkedProductSku] ??= $productResolver->unresolved($linkedProductSku);
            $buffered[] = $row;

            if (count($buffered) >= self::BATCH_SIZE) {
                $this->flushLinksBatch($productResolver, $skuIdentifiers, $buffered, $linkAttributes);
                $skuIdentifiers = [];
                $buffered = [];
            }
        }

        if ($buffered) {
            $this->flushLinksBatch($productResolver, $skuIdentifiers, $buffered, $linkAttributes);
        }
    }

    /**
     * @param array<string, Identifier> $skuIdentifiers
     * @param list<array{product_sku: string, linked_product_sku: string, link_type_id: int, position: mixed, qty: mixed}> $buffered
     * @param array<int, array<string, int>> $linkAttributes
     */
    private function flushLinksBatch(
        IdResolver $productResolver,
        array $skuIdentifiers,
        array $buffered,
        array $linkAttributes
    ): void {
        $skuToId = $this->resolveSkuBatch($productResolver, $skuIdentifiers);
        if (!$skuToId) {
            return;
        }

        $dedupedLinks = [];
        $productIdsByLinkType = [];
        $hasLinkAttributes = false;

        foreach ($buffered as $row) {
            if (!isset($skuToId[$row['product_sku']], $skuToId[$row['linked_product_sku']])) {
                continue;
            }

            $productId = $skuToId[$row['product_sku']];
            $linkedProductId = $skuToId[$row['linked_product_sku']];
            $linkTypeId = $row['link_type_id'];
            $positionValue = $row['position'] !== '' && $row['position'] !== null ? (int)$row['position'] : null;
            $qtyValue = $row['qty'] !== '' && $row['qty'] !== null ? (float)$row['qty'] : null;

            if ($positionValue !== null || $qtyValue !== null) {
                $hasLinkAttributes = true;
            }

            $linkKey = sprintf('%d|%d|%d', $linkTypeId, $productId, $linkedProductId);
            $dedupedLinks[$linkKey] = [
                'product_id' => $productId,
                'linked_product_id' => $linkedProductId,
                'link_type_id' => $linkTypeId,
                'position' => $positionValue,
                'qty' => $qtyValue,
            ];
            $productIdsByLinkType[$linkTypeId][$productId] = $productId;
        }

        if (!$dedupedLinks) {
            return;
        }

        Transaction::run($this->sql, function () use (
            $dedupedLinks,
            $productIdsByLinkType,
            $hasLinkAttributes,
            $linkAttributes
        ): void {
            $linkInsert = InsertOnDuplicate::create(
                'catalog_product_link',
                ['product_id', 'linked_product_id', 'link_type_id']
            )->onDuplicate(['product_id']);

            foreach ($dedupedLinks as $linkRow) {
                $linkInsert = $linkInsert
                    ->withRow($linkRow['product_id'], $linkRow['linked_product_id'], $linkRow['link_type_id'])
                    ->flushIfLimitReached($this->sql);
            }

            $linkInsert->executeIfNotEmpty($this->sql);

            if (!$hasLinkAttributes) {
                return;
            }

            $linkIdMap = $this->fetchLinkIdMap($productIdsByLinkType);
            $this->upsertLinkAttributes($dedupedLinks, $linkIdMap, $linkAttributes);
        });
    }

    /**
     * @param array<string, array{product_id: int, linked_product_id: int, link_type_id: int, position: ?int, qty: ?float}> $dedupedLinks
     * @param array<string, int> $linkIdMap
     * @param array<int, array<string, int>> $linkAttributes
     */
    private function upsertLinkAttributes(array $dedupedLinks, array $linkIdMap, array $linkAttributes): void
    {
        $intAttributeInsert = InsertOnDuplicate::create(
            'catalog_product_link_attribute_int',
            ['product_link_attribute_id', 'link_id', 'value']
        )->onDuplicate(['value']);

        $decimalAttributeInsert = InsertOnDuplicate::create(
            'catalog_product_link_attribute_decimal',
            ['product_link_attribute_id', 'link_id', 'value']
        )->onDuplicate(['value']);

        foreach ($dedupedLinks as $linkKey => $linkRow) {
            $linkId = $linkIdMap[$linkKey] ?? null;
            if ($linkId === null) {
                continue;
            }

            $linkTypeId = $linkRow['link_type_id'];
            if ($linkRow['position'] !== null && isset($linkAttributes[$linkTypeId]['position'])) {
                $intAttributeInsert = $intAttributeInsert
                    ->withRow($linkAttributes[$linkTypeId]['position'], $linkId, $linkRow['position'])
                    ->flushIfLimitReached($this->sql);
            }

            if ($linkRow['qty'] !== null && isset($linkAttributes[$linkTypeId]['qty'])) {
                $decimalAttributeInsert = $decimalAttributeInsert
                    ->withRow($linkAttributes[$linkTypeId]['qty'], $linkId, $linkRow['qty'])
                    ->flushIfLimitReached($this->sql);
            }
        }

        $intAttributeInsert->executeIfNotEmpty($this->sql);
        $decimalAttributeInsert->executeIfNotEmpty($this->sql);
    }

    /**
     * @param array<string, Identifier> $skuIdentifiers
     * @return array<string, int>
     */
    private function resolveSkuBatch(IdResolver $productResolver, array $skuIdentifiers): array
    {
        $resolved = [];
        foreach ($skuIdentifiers as $sku => $identifier) {
            try {
                $resolved[$sku] = $productResolver->resolve($identifier);
            } catch (IdentifierNotResolved) {
                continue;
            }
        }

        return $resolved;
    }

    /**
     * @return array<string, int>
     */
    private function fetchLinkTypeMap(): array
    {
        $select = $this->sql->select('catalog_product_link_type')
            ->columns(['code', 'link_type_id']);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(string)$row['code']] = (int)$row['link_type_id'];
        }

        return $map;
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function fetchLinkAttributeMap(): array
    {
        $select = $this->sql->select('catalog_product_link_attribute')
            ->columns(['link_type_id', 'product_link_attribute_code', 'product_link_attribute_id']);

        $map = [];
        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $map[(int)$row['link_type_id']][(string)$row['product_link_attribute_code']] = (int)$row['product_link_attribute_id'];
        }

        return $map;
    }

    /**
     * @param array<int, array<int, int>> $productIdsByLinkType
     * @return array<string, int>
     */
    private function fetchLinkIdMap(array $productIdsByLinkType): array
    {
        $map = [];
        foreach ($productIdsByLinkType as $linkTypeId => $productIds) {
            foreach (array_chunk(array_values($productIds), self::BATCH_SIZE) as $productIdChunk) {
                $select = $this->sql->select('catalog_product_link')
                    ->columns(['link_id', 'product_id', 'linked_product_id'])
                    ->where([
                        'link_type_id' => $linkTypeId,
                        'product_id' => $productIdChunk,
                    ]);

                foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
                    $linkKey = sprintf(
                        '%d|%d|%d',
                        $linkTypeId,
                        (int)$row['product_id'],
                        (int)$row['linked_product_id']
                    );
                    $map[$linkKey] = (int)$row['link_id'];
                }
            }
        }

        return $map;
    }
}
