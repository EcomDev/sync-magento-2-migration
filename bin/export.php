<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

require $_composer_autoload_path ?? __DIR__ . '/../vendor/autoload.php';

use EcomDev\MagentoMigration\ExportApplication;
use League\CLImate\CLImate;

ExportApplication::create()->run(new CLImate());
