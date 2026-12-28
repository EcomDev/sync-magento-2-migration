<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Log;

use League\CLImate\CLImate;
use League\CLImate\Util\Output;
use League\CLImate\Util\Writer\Buffer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LoggerTest extends TestCase
{
    #[Test]
    public function recordsMessagesByLevelInMemoryLogger(): void
    {
        $logger = new MemoryLogger();

        $logger->info('Started import');
        $logger->warning('Skipped "payment/secret"');
        $logger->error('Failed "order-1"');

        $this->assertEquals(
            [
                'Started import',
                'Skipped "payment/secret"',
                'Failed "order-1"',
            ],
            $logger->messages()
        );
    }

    #[Test]
    public function filtersWarningsInMemoryLogger(): void
    {
        $logger = new MemoryLogger();

        $logger->info('Info message');
        $logger->warning('First warning');
        $logger->error('Error message');
        $logger->warning('Second warning');

        $this->assertEquals(['First warning', 'Second warning'], $logger->warnings());
    }

    #[Test]
    public function writesMessagesThroughClimateLogger(): void
    {
        $buffer = new Buffer();
        $output = new Output();
        $output->add('buffer', $buffer);
        $output->defaultTo('buffer');

        $cli = new CLImate();
        $cli->setOutput($output);

        $logger = new ClimateLogger($cli);
        $logger->info('Importing products');
        $logger->warning('Skipping SKU-1');
        $logger->error('Failed SKU-2');

        $this->assertThat(
            $buffer->get(),
            $this->logicalAnd(
                $this->stringContains('Importing products'),
                $this->stringContains('Skipping SKU-1'),
                $this->stringContains('Failed SKU-2')
            )
        );
    }

    #[Test]
    public function discardsAllMessagesInNullLogger(): void
    {
        $logger = new NullLogger();

        $logger->info('info');
        $logger->warning('warning');
        $logger->error('error');

        $this->addToAssertionCount(1);
    }
}
