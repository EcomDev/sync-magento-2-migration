<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

use EcomDev\MagentoMigration\MagentoEavInfo;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;

class CategoryResolverRegistryFactory
{
    private readonly OptionResolverFactory $optionResolverFactory;

    public function __construct(
        MagentoEavInfo $info,
        private readonly Sql $sql
    ) {
        $this->optionResolverFactory = new OptionResolverFactory($info);
    }

    public static function createFromAdapter(Adapter $adapter): self
    {
        $sql = new Sql($adapter);

        return new self(new MagentoEavInfo($sql), $sql);
    }

    /**
     * @param array<string, array{type?: string, input?: string}> $attributes
     */
    public function create(array $attributes): ResolverRegistry
    {
        $resolvers = $this->optionResolverFactory->create('catalog_category', $attributes);

        if (isset($attributes['landing_page'])) {
            $resolvers['landing_page'] = $this->createCmsBlockResolver();
        }

        return new AttributeResolverRegistry($resolvers);
    }

    private function createCmsBlockResolver(): CmsBlockValueResolver
    {
        $select = $this->sql->select(['block' => 'cms_block'])
            ->columns(['block_id', 'identifier'])
            ->join(
                ['block_store' => 'cms_block_store'],
                'block_store.block_id = block.block_id',
                ['store_id'],
                Select::JOIN_LEFT
            )
            ->order(['block.block_id ASC', 'block_store.store_id ASC']);

        $blocksByIdentifierStore = [];
        $identifierByBlockId = [];

        foreach ($this->sql->prepareStatementForSqlObject($select)->execute() as $row) {
            $blockId = (int)$row['block_id'];
            $identifier = (string)$row['identifier'];
            $identifierByBlockId[$blockId] = $identifier;

            if ($row['store_id'] !== null) {
                $blocksByIdentifierStore[$identifier][(int)$row['store_id']] ??= $blockId;
            }
        }

        return new CmsBlockValueResolver($blocksByIdentifierStore, $identifierByBlockId);
    }
}
