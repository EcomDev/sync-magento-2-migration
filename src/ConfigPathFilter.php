<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

class ConfigPathFilter
{
    /** @var list<string> */
    public const array DEFAULT_DENY_PATTERNS = [
        'web/unsecure/base_',
        'web/secure/base_',
        'web/cookie/cookie_domain',
        'admin/url/',
        'payment/',
        'secret',
        'private_key',
        'api_key',
        'api_password',
    ];

    private const string ENCRYPTED_VALUE_PATTERN = '/^\d+:[0-3]:[A-Za-z0-9+\/]{8,}=*(?::[A-Za-z0-9+\/]+=*)?$/';

    /** @var string[] */
    private array $denyPatterns;

    /** @var string[] */
    private array $allowPatterns;

    /** @var array<string, string> */
    private array $pathMap;

    /**
     * @param string[] $denyPatterns
     * @param string[] $allowPatterns
     * @param array<string, string> $pathMap
     */
    public function __construct(
        array $denyPatterns = self::DEFAULT_DENY_PATTERNS,
        array $allowPatterns = [],
        array $pathMap = [],
        private bool $allowEncrypted = false
    ) {
        $this->denyPatterns = array_values(array_filter($denyPatterns, static fn (string $pattern): bool => $pattern !== ''));
        $this->allowPatterns = array_values(array_filter($allowPatterns, static fn (string $pattern): bool => $pattern !== ''));
        $this->pathMap = $pathMap;
    }

    /**
     * @param array<string, mixed> $configOptions
     */
    public static function fromOptions(array $configOptions = [], bool $allowEncrypted = false): self
    {
        $denyPatterns = isset($configOptions['deny_paths']) && is_array($configOptions['deny_paths'])
            ? $configOptions['deny_paths']
            : self::DEFAULT_DENY_PATTERNS;

        if (isset($configOptions['extra_deny_paths']) && is_array($configOptions['extra_deny_paths'])) {
            $denyPatterns = array_values(array_unique(array_merge($denyPatterns, $configOptions['extra_deny_paths'])));
        }

        $allowPatterns = isset($configOptions['allow_paths']) && is_array($configOptions['allow_paths'])
            ? $configOptions['allow_paths']
            : [];

        $pathMap = isset($configOptions['map_paths']) && is_array($configOptions['map_paths'])
            ? $configOptions['map_paths']
            : [];

        return new self($denyPatterns, $allowPatterns, $pathMap, $allowEncrypted);
    }

    public function withAllowEncrypted(bool $allowEncrypted): self
    {
        $clone = clone $this;
        $clone->allowEncrypted = $allowEncrypted;
        return $clone;
    }

    public function mapPath(string $path): string
    {
        return $this->pathMap[$path] ?? $path;
    }

    public function isPathAllowed(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if ($this->matchesAny($path, $this->denyPatterns)) {
            return false;
        }

        if (!$this->allowPatterns) {
            return true;
        }

        return $this->matchesAny($path, $this->allowPatterns);
    }

    public function isEncryptedValue(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return preg_match(self::ENCRYPTED_VALUE_PATTERN, $value) === 1;
    }

    public function isValueAllowed(?string $value): bool
    {
        if ($this->allowEncrypted) {
            return true;
        }

        return !$this->isEncryptedValue($value);
    }

    /**
     * @param string[] $patterns
     */
    private function matchesAny(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_contains($path, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
