<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;

use EcomDev\MagentoMigration\Sql\DropTableIfExists;
use EcomDev\MySQL2JSONL\Export\JsonExportOutputFactory;
use EcomDev\MySQL2JSONL\Import\ImportMode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Constraint\PrimaryKey;
use Laminas\Db\Sql\Ddl\CreateTable;
use Laminas\Db\Sql\Sql;

class TableRangeConditionGeneratorTest extends TestCase
{
    private const RANGED_TABLES = [
        'sample_ranged_table_10k' => 10001,
        'sample_ranged_table_5k' => 5123,
        'sample_ranged_table_2k' => 2000,
    ];

    /** @var Adapter */
    private static $testDb;

    /** @var TableRangeConditionGeneratorFactory */
    private $factory;
    /**
     * @var SelectConditionFactory
     */
    private $conditionFactory;

    public static function setUpBeforeClass(): void
    {
        $helper = new TestDb();
        $connection = $helper->createMagentoTwoConnection();
        self::$testDb = $connection;
        $sql = new Sql($connection);
        $fixtureDir = TestDirectory::create();
        $outputFactory = new JsonExportOutputFactory($fixtureDir->resolvePath(''));

        foreach (self::RANGED_TABLES as $tableName => $maxValue) {
            $connection->query($sql->buildSqlString(new DropTableIfExists($tableName)))->execute();

            $table = new CreateTable($tableName);
            $table->addColumn(new Integer('entity_id'))
                ->addConstraint(new PrimaryKey(['entity_id']));

            $connection->query($sql->buildSqlString($table))->execute();

            $output = $outputFactory->create($tableName);
            $output->open(['entity_id']);
            for ($id = 1; $id <= $maxValue; $id++) {
                $output->write([$id]);
            }
            $output->close();
        }

        $helper->importFixture($fixtureDir->resolvePath(''), ImportMode::Truncate, $connection);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$testDb !== null) {
            $sql = new Sql(self::$testDb);
            foreach (array_keys(self::RANGED_TABLES) as $tableName) {
                self::$testDb->query($sql->buildSqlString(new DropTableIfExists($tableName)))->execute();
            }
        }
        self::$testDb = null;
    }

    protected function setUp(): void
    {
        $this->factory = TableRangeConditionGeneratorFactory::createFromAdapter(self::$testDb);
        $this->conditionFactory = new SelectConditionFactory();
    }

    #[Test]
    public function generatesConditions2KTable()
    {
        $generator = $this->factory->createForTable('sample_ranged_table_2k', 'entity_id');

        $this->assertEquals(
            [$this->conditionFactory->range(1, 2000)],
            iterator_to_array($generator->conditions())
        );
    }

    #[Test]
    public function generatesConditionsFor5KTable()
    {
        $generator = $this->factory->createForTable('sample_ranged_table_5k', 'entity_id');

        $this->assertEquals(
            [
                $this->conditionFactory->range(1, 2000),
                $this->conditionFactory->range(2001, 4000),
                $this->conditionFactory->range(4001, 5123),
            ],
            iterator_to_array($generator->conditions())
        );
    }

    #[Test]
    public function generatesConditionsFor10KTable()
    {
        $generator = $this->factory->createForTable('sample_ranged_table_10k', 'entity_id');

        $this->assertEquals(
            [
                $this->conditionFactory->range(1, 2000),
                $this->conditionFactory->range(2001, 4000),
                $this->conditionFactory->range(4001, 6000),
                $this->conditionFactory->range(6001, 8000),
                $this->conditionFactory->range(8001, 10000),
                $this->conditionFactory->range(10001, 10001),
            ],
            iterator_to_array($generator->conditions())
        );
    }
}
