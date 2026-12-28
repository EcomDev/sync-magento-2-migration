<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Log;

use League\CLImate\CLImate;

final class ClimateLogger implements Logger
{
    public function __construct(
        private readonly CLImate $cli
    ) {
    }

    public function info(string $message): void
    {
        $this->cli->out($message);
    }

    public function warning(string $message): void
    {
        $this->cli->comment($message);
    }

    public function error(string $message): void
    {
        $this->cli->error($message);
    }
}
