<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Attribute;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AttributeValueResolverTest extends TestCase
{
    #[Test]
    public function resolvesStoreSpecificCmsBlockIdentifier(): void
    {
        $resolver = new CmsBlockValueResolver(
            ['promo_banner' => [0 => 10, 2 => 20]],
            [10 => 'promo_banner', 20 => 'promo_banner']
        );

        $this->assertSame(20, $resolver->resolveId('promo_banner', storeId: 2));
    }

    #[Test]
    public function fallsBackToAdminCmsBlockWhenStoreSpecificBlockMissing(): void
    {
        $resolver = new CmsBlockValueResolver(
            ['promo_banner' => [0 => 10, 2 => 20]],
            [10 => 'promo_banner', 20 => 'promo_banner']
        );

        $this->assertSame(10, $resolver->resolveId('promo_banner', storeId: 5));
    }

    #[Test]
    public function fallsBackToFirstCmsBlockWhenAdminScopeMissing(): void
    {
        $resolver = new CmsBlockValueResolver(
            ['promo_banner' => [3 => 30, 4 => 40]],
            [30 => 'promo_banner', 40 => 'promo_banner']
        );

        $this->assertSame(30, $resolver->resolveId('promo_banner', storeId: 0));
    }

    #[Test]
    public function passesNumericCmsBlockIdThroughOnImport(): void
    {
        $resolver = new CmsBlockValueResolver([], []);

        $this->assertSame(42, $resolver->resolveId('42'));
    }

    #[Test]
    public function returnsNullWhenCmsBlockIdentifierIsUnknown(): void
    {
        $resolver = new CmsBlockValueResolver([], []);

        $this->assertNull($resolver->resolveId('missing_block'));
    }

    #[Test]
    public function resolvesCmsBlockLabelAndReturnsEmptyStringForUnknownId(): void
    {
        $resolver = new CmsBlockValueResolver([], [10 => 'promo_banner']);

        $this->assertSame('promo_banner', $resolver->resolveLabel(10));
        $this->assertSame('', $resolver->resolveLabel(999));
    }

    #[Test]
    public function resolvesTaxClassNameToId(): void
    {
        $resolver = new TaxClassValueResolver([2 => 'Taxable Goods', 5 => 'Reduced VAT Goods']);

        $this->assertSame(5, $resolver->resolveId('Reduced VAT Goods'));
    }

    #[Test]
    public function passesNumericTaxClassIdThroughOnImport(): void
    {
        $resolver = new TaxClassValueResolver([]);

        $this->assertSame(2, $resolver->resolveId('2'));
    }

    #[Test]
    public function returnsNullWhenTaxClassNameDoesNotMatchExactly(): void
    {
        $resolver = new TaxClassValueResolver([5 => 'Reduced VAT Goods']);

        $this->assertNull($resolver->resolveId('reduced vat goods'));
    }

    #[Test]
    public function resolvesTaxClassLabelPreservesZeroAndReturnsEmptyForUnknownId(): void
    {
        $resolver = new TaxClassValueResolver([2 => 'Taxable Goods']);

        $this->assertSame('Taxable Goods', $resolver->resolveLabel(2));
        $this->assertSame('0', $resolver->resolveLabel(0));
        $this->assertSame('', $resolver->resolveLabel(999));
    }

    #[Test]
    public function resolvesSingleAttributeOptionBothDirections(): void
    {
        $resolver = new OptionValueResolver([11 => 'Red', 12 => 'Blue']);

        $this->assertSame(11, $resolver->resolveId('Red'));
        $this->assertSame('Blue', $resolver->resolveLabel(12));
    }

    #[Test]
    public function resolvesMultiselectAttributeOptionsBothDirections(): void
    {
        $resolver = new MultiValueResolver(
            new OptionValueResolver([11 => 'Red', 12 => 'Blue', 13 => 'Green'])
        );

        $this->assertSame('11,13', $resolver->resolveId('Red,Green'));
        $this->assertSame('Red,Blue', $resolver->resolveLabel('11,12'));
    }

    #[Test]
    public function returnsNullWhenNoMultiselectOptionResolves(): void
    {
        $resolver = new MultiValueResolver(
            new OptionValueResolver([11 => 'Red'])
        );

        $this->assertNull($resolver->resolveId('Purple,Orange'));
    }

    #[Test]
    public function returnsNullWhenAttributeOptionLabelIsUnknown(): void
    {
        $resolver = new OptionValueResolver([11 => 'Red']);

        $this->assertNull($resolver->resolveId('Purple'));
    }

    #[Test]
    public function returnsEmptyStringForUnknownAttributeOptionId(): void
    {
        $resolver = new OptionValueResolver([11 => 'Red']);

        $this->assertSame('', $resolver->resolveLabel(999));
    }

    #[Test]
    public function registryReturnsResolverForConfiguredAttributeOrNull(): void
    {
        $optionResolver = new OptionValueResolver([11 => 'Red']);
        $registry = new AttributeResolverRegistry(['color' => $optionResolver]);

        $this->assertSame($optionResolver, $registry->forAttribute('color'));
        $this->assertNull($registry->forAttribute('sku'));
    }
}
