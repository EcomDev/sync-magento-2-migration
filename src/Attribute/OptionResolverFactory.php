<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

use EcomDev\MagentoMigration\MagentoEavInfo;

class OptionResolverFactory
{
    public function __construct(
        private readonly MagentoEavInfo $info
    ) {
    }

    /**
     * @param array<string, array{type?: string, input?: string}> $attributes
     * @return array<string, AttributeValueResolver>
     */
    public function create(string $entityType, array $attributes): array
    {
        $optionAttributes = array_filter(
            $attributes,
            static fn (array $attribute): bool => MagentoEavInfo::isOptionInput($attribute['input'] ?? '')
        );

        $resolvers = [];
        foreach ($this->info->fetchAttributeOptions($entityType, array_keys($optionAttributes)) as $attributeCode => $options) {
            $resolver = new OptionValueResolver($options);
            if (($optionAttributes[$attributeCode]['input'] ?? '') === 'multiselect') {
                $resolver = new MultiValueResolver($resolver);
            }
            $resolvers[$attributeCode] = $resolver;
        }

        return $resolvers;
    }
}
