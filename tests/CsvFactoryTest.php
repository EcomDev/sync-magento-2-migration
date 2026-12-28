<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CsvFactoryTest extends TestCase
{
    private TestDirectory $testDirectory;

    private CsvFactory $factory;

    protected function setUp(): void
    {
        $this->testDirectory = TestDirectory::create();
        $this->factory = new CsvFactory($this->testDirectory->resolvePath(''));
    }

    #[Test]
    public function createsWriterWithNewLineAndCommaSeparatedContent(): void
    {
        $writer = $this->factory->createWriter('file1.csv', ['one', 'two', 'three']);
        $writer->write(['one' => 'value1', 'two' => 'value2', 'three' => 'value3']);

        $this->assertStringEqualsFile(
            $this->testDirectory->resolvePath('file1.csv'),
            'one,two,three' . PHP_EOL . 'value1,value2,value3' . PHP_EOL
        );
    }

    #[Test]
    public function outputsCsvFileWithMultiLineValues(): void
    {
        $writer = $this->factory->createWriter('file1.csv', ['one', 'two', 'three']);
        $writer->write(['one' => 'value1', 'two' => "value2\nnewline\nanother one", 'three' => 'value3']);


        $this->assertStringEqualsFile(
            $this->testDirectory->resolvePath('file1.csv'),
            'one,two,three' . PHP_EOL . 'value1,"value2
newline
another one",value3' . PHP_EOL
        );
    }

    #[Test]
    public function enclosesEscapedCharsInOutput(): void
    {
        $writer = $this->factory->createWriter('file1.csv', ['one', 'two', 'three']);
        $writer->write(['one' => 'value1', 'two' => "value2\\\"\nnewline\nanother one", 'three' => 'value3']);


        $this->assertStringEqualsFile(
            $this->testDirectory->resolvePath('file1.csv'),
            'one,two,three' . PHP_EOL . 'value1,"value2\\""
newline
another one",value3' . PHP_EOL
        );
    }

    #[Test]
    public function readsEscpaedCharOutput(): void
    {
        file_put_contents(
            $this->testDirectory->resolvePath('file2.csv'),
            'one,two,three' . PHP_EOL . 'value1,"value2\\""
newline
another one",value3' . PHP_EOL
        );


        $this->assertEquals(
            [
                ['one' => 'value1', 'two' => "value2\\\"\nnewline\nanother one", 'three' => 'value3']
            ],
            iterator_to_array($this->factory->createReader('file2.csv'))
        );
    }


    #[Test]
    public function createsReadCsvInstance(): void
    {
        file_put_contents(
            $this->testDirectory->resolvePath('file2.csv'),
            'item1,item2,item3' . PHP_EOL . 'value1,value2,value3' . PHP_EOL
        );

        $this->assertEquals(
            [
                [
                    'item1' => 'value1',
                    'item2' => 'value2',
                    'item3' => 'value3'
                ],
            ],

            iterator_to_array($this->factory->createReader('file2.csv'))
        );
    }

    #[Test]
    public function readsEmptyFileWhenFileDoesNotExists(): void
    {
        $this->assertEquals(
            [],
            iterator_to_array(
                $this->factory->createReader($this->testDirectory->resolvePath('file_not-exists.csv'))
            )
        );
    }
}
