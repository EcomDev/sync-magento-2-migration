<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Log;

interface Logger
{
    public function info(string $message): void;

    public function warning(string $message): void;

    public function error(string $message): void;
}
