<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ConfigPathFilterTest extends TestCase
{
    private ConfigPathFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new ConfigPathFilter();
    }

    #[Test]
    #[TestWith(['catalog/price/scope'])]
    #[TestWith(['currency/options/base'])]
    #[TestWith(['general/locale/code'])]
    #[TestWith(['web/url/catalog_media_url_format'])]
    #[TestWith(['customer/password/minimum_password_length'])]
    #[TestWith(['customer/password/forgot_email_template'])]
    #[TestWith(['admin/security/password_lifetime'])]
    #[TestWith(['dev/debug/template_hints_storefront'])]
    public function allowsStandardStorefrontConfigurationPaths(string $path): void
    {
        $this->assertTrue($this->filter->isPathAllowed($path));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['web/unsecure/base_url'])]
    #[TestWith(['web/secure/base_url'])]
    #[TestWith(['web/unsecure/base_media_url'])]
    #[TestWith(['web/secure/base_static_url'])]
    #[TestWith(['web/secure/base_link_url'])]
    #[TestWith(['web/cookie/cookie_domain'])]
    #[TestWith(['admin/url/custom'])]
    #[TestWith(['catalog/custom/client_secret'])]
    #[TestWith(['catalog/custom/private_key'])]
    #[TestWith(['catalog/custom/api_key'])]
    #[TestWith(['catalog/custom/api_password'])]
    #[TestWith(['payment/stripe/active'])]
    public function blocksEnvironmentAndSecretConfigurationPathsByDefault(string $path): void
    {
        $this->assertFalse($this->filter->isPathAllowed($path));
    }

    #[Test]
    public function enforcesAllowlistAndExtraDenylistFromOptions(): void
    {
        $filter = ConfigPathFilter::fromOptions([
            'allow_paths' => ['catalog/', 'general/'],
            'extra_deny_paths' => ['catalog/internal/'],
        ]);

        $this->assertEquals(
            ['allowed' => true, 'denied' => false, 'unlisted' => false],
            [
                'allowed' => $filter->isPathAllowed('catalog/price/scope'),
                'denied' => $filter->isPathAllowed('catalog/internal/flag'),
                'unlisted' => $filter->isPathAllowed('currency/options/base'),
            ]
        );
    }

    #[Test]
    public function mapsConfiguredSourcePathsToTargetPaths(): void
    {
        $filter = ConfigPathFilter::fromOptions([
            'map_paths' => ['catalog/legacy/path' => 'catalog/modern/path'],
        ]);

        $this->assertEquals(
            ['mapped' => 'catalog/modern/path', 'unmapped' => 'general/locale/code'],
            [
                'mapped' => $filter->mapPath('catalog/legacy/path'),
                'unmapped' => $filter->mapPath('general/locale/code'),
            ]
        );
    }

    #[Test]
    #[TestWith(['plain_value'])]
    #[TestWith(['12:00:00'])]
    #[TestWith(['00:03:00'])]
    #[TestWith(['2001:4860:4860::8888'])]
    #[TestWith(['1:2:3'])]
    #[TestWith(['0:0:'])]
    public function allowsPlainConfigurationValues(string $value): void
    {
        $this->assertTrue($this->filter->isValueAllowed($value));
    }

    #[Test]
    #[TestWith(['0:3:AbCdEf123456=='])]
    #[TestWith(['1:2:ivBase64Data:cipherPayload=='])]
    public function blocksEncryptedMagentoPayloadsByDefault(string $value): void
    {
        $this->assertFalse($this->filter->isValueAllowed($value));
    }

    #[Test]
    public function allowsEncryptedMagentoPayloadsWhenExplicitlyEnabled(): void
    {
        $this->assertTrue($this->filter->withAllowEncrypted(true)->isValueAllowed('0:3:AbCdEf123456=='));
    }
}
