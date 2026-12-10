<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MySQL2JSONL\ProgressNotifier;

final class NullProgressNotifier implements ProgressNotifier
{
    public function start(string $name, int $total): void
    {
    }

    public function update(string $name, int $current): void
    {
    }

    public function finish(string $name): void
    {
    }
}
