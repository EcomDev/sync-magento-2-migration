<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration\Sql;


use EcomDev\MagentoMigration\TestDb;
use EcomDev\MySQL2JSONL\Import\ImportMode;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Laminas\Db\Sql\Ddl\Column\Integer;
use Laminas\Db\Sql\Ddl\Column\Varchar;
use Laminas\Db\Sql\Ddl\Constraint\PrimaryKey;
use Laminas\Db\Sql\Ddl\CreateTable;
use Laminas\Db\Sql\Ddl\Index\Index;
use Laminas\Db\Sql\Sql;

class TableResolverTest extends TestCase
{
    private const array FIXTURE_TABLES = [
        'some_table',
        'another_table',
        'table_with_numeric_text',
        'multi_source_table',
    ];

    /** @var TableResolverFactory */
    private $resolverFactory;

    /** @var Sql */
    private $sql;

    private TestDb $testDb;

    private Adapter $connection;

    protected function setUp(): void
    {
        $this->testDb = new TestDb();
        $this->connection = $this->testDb->createMagentoTwoConnection();

        $this->resolverFactory = TableResolverFactory::createFromAdapter($this->connection);

        $this->loadTableFixtures($this->connection);
    }

    protected function tearDown(): void
    {
        $this->dropFixtureTables($this->connection);
    }
    
    #[Test]
    public function resolvesExistingValue()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $this->assertEquals(
            [1, 3, 4],
            array_map(
                function (Identifier $id) use ($resolver) {
                    return $resolver->resolve($id);
                },
                [
                    $resolver->unresolved('value1'),
                    $resolver->unresolved('value3'),
                    $resolver->unresolved('value4')
                ]
            )
        );
    }

    #[Test]
    public function resolvesNumericValues()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('table_with_numeric_text', 'numeric_text', 'id');

        $this->assertEquals(
            [1, 2, 3],
            array_map(
                function (Identifier $id) use ($resolver) {
                    return $resolver->resolve($id);
                },
                [
                    $resolver->unresolved('000001'),
                    $resolver->unresolved('123'),
                    $resolver->unresolved('123-123')
                ]
            )
        );
    }

    #[Test]
    public function doesNotBreakAfterResolve()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $unresolved =  $resolver->unresolved('value1');
        $resolver->resolve($unresolved);

        $second = $resolver->unresolved('value1');
        unset($unresolved);

        $this->assertEquals(1, $resolver->resolve($second));
    }

    #[Test]
    public function reusesUnresolvedYetValues()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $this->assertSame($resolver->unresolved('value1'), $resolver->unresolved('value1'));
    }
    
    #[Test]
    public function unresolvedValuesResultInException()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $valueOne = $resolver->unresolved('value1');
        $valueTwo = $resolver->unresolved('value2');

        $resolver->resolve($valueOne);

        $this->expectException(IdentifierNotResolved::class);

        $resolver->resolve($valueTwo);
    }
    
    #[Test]
    public function insertOnDuplicateSupportsResolverAndSkipsItemsThatAreUnResolvable()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $insert = InsertOnDuplicate::create('another_table', ['other_id', 'second_other'])
            ->withResolver($resolver)
            ->withRow($resolver->unresolved('value1'), 'other=value1')
            ->withRow($resolver->unresolved('value2'), 'other=value2')
            ->withRow($resolver->unresolved('value3'), 'other=value3')
            ->withRow($resolver->unresolved('value4'), 'other=value4')
        ;

        $insert->executeIfNotEmpty($this->sql);

        $this->assertEquals(
            [
                ['id' => '1', 'other_id' => '1', 'second_other' => 'value1'],
                ['id' => '2', 'other_id' => '3', 'second_other' => 'value1'],
                ['id' => '4', 'other_id' => '1', 'second_other' => 'value2'],
                ['id' => '8', 'other_id' => '4', 'second_other' => 'value4'],
                ['id' => '9', 'other_id' => '4', 'second_other' => 'value5'],
                ['id' => '10', 'other_id' => '1', 'second_other' => 'other=value1'],
                ['id' => '11', 'other_id' => '3', 'second_other' => 'other=value3'],
                ['id' => '12', 'other_id' => '4', 'second_other' => 'other=value4'],

            ],
            $this->fetchTableData('another_table')
        );
    }

    #[Test]
    public function insertOnDuplicateWorksWellWithMutlipleValuesResoves()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $insert = InsertOnDuplicate::create('another_table', ['other_id', 'second_other'])
            ->withResolver($resolver)
            ->withRow($resolver->unresolved('value1'), 'other=value1.1')
            ->withRow($resolver->unresolved('value3'), 'other=value3.1')
            ->withRow($resolver->unresolved('value4'), 'other=value4.1')
            ->flushIfLimitReached($this->sql, 3)
            ->withRow($resolver->unresolved('value1'), 'other=value1.2')
            ->withRow($resolver->unresolved('value3'), 'other=value3.2')
            ->withRow($resolver->unresolved('value4'), 'other=value4.2')
            ->flushIfLimitReached($this->sql, 3)
            ->withRow($resolver->unresolved('value1'), 'other=value1.3')
            ->withRow($resolver->unresolved('value3'), 'other=value3.3')
            ->withRow($resolver->unresolved('value4'), 'other=value4.3')
        ;

        $insert->executeIfNotEmpty($this->sql);

        $this->assertEquals(
            [
                ['id' => '1', 'other_id' => '1', 'second_other' => 'value1'],
                ['id' => '2', 'other_id' => '3', 'second_other' => 'value1'],
                ['id' => '4', 'other_id' => '1', 'second_other' => 'value2'],
                ['id' => '8', 'other_id' => '4', 'second_other' => 'value4'],
                ['id' => '9', 'other_id' => '4', 'second_other' => 'value5'],
                ['id' => '10', 'other_id' => '1', 'second_other' => 'other=value1.1'],
                ['id' => '11', 'other_id' => '3', 'second_other' => 'other=value3.1'],
                ['id' => '12', 'other_id' => '4', 'second_other' => 'other=value4.1'],
                ['id' => '13', 'other_id' => '1', 'second_other' => 'other=value1.2'],
                ['id' => '14', 'other_id' => '3', 'second_other' => 'other=value3.2'],
                ['id' => '15', 'other_id' => '4', 'second_other' => 'other=value4.2'],
                ['id' => '16', 'other_id' => '1', 'second_other' => 'other=value1.3'],
                ['id' => '17', 'other_id' => '3', 'second_other' => 'other=value3.3'],
                ['id' => '18', 'other_id' => '4', 'second_other' => 'other=value4.3'],
            ],
            $this->fetchTableData('another_table')
        );
    }

    #[Test]
    public function allowsToInsertMultiTableReferenceForResolver()
    {
        $simpleResolver = $this->resolverFactory->createSingleValueResolver(
            'some_table', 'other', 'id'
        );

        $resolver = $this->resolverFactory->createCombinedValueResolver(
            'another_table', 'id',
            'second_other', 'other_id',
            $simpleResolver
        );

        $insert = InsertOnDuplicate::create('another_table', ['id', 'other_id', 'second_other'])
            ->withResolver($resolver)
            ->withResolver($simpleResolver)
            ->onDuplicate(['other_id', 'second_other']);
        $insert
            ->withRow(
                $resolver->unresolved(['value1', 'value1']),
                $simpleResolver->unresolved('value1'),
                'other=value1'
            )
            ->withRow(
                $resolver->unresolved(['value2', 'value5']),
                $simpleResolver->unresolved('value2'),
                'other=invalid'
            )
            ->withRow(
                $resolver->unresolved(['value3', 'value3']),
                $simpleResolver->unresolved('value3'),
                'other=value5-3'
            )
        ;

        $insert->executeIfNotEmpty($this->sql);

        $this->assertEquals(
            [
                ['id' => '1', 'other_id' => '1', 'second_other' => 'other=value1'],
                ['id' => '2', 'other_id' => '3', 'second_other' => 'value1'],
                ['id' => '4', 'other_id' => '1', 'second_other' => 'value2'],
                ['id' => '8', 'other_id' => '4', 'second_other' => 'value4'],
                ['id' => '9', 'other_id' => '4', 'second_other' => 'value5'],
                ['id' => '10', 'other_id' => '3', 'second_other' => 'other=value5-3']
            ],
            $this->fetchTableData('another_table')
        );
    }

    #[Test]
    public function multiTableResolverDoesNotBreakAfterOriginalOneIsLost()
    {
        $simpleResolver = $this->resolverFactory->createSingleValueResolver(
            'some_table',
            'other',
            'id'
        );

        $resolver = $this->resolverFactory->createCombinedValueResolver(
            'another_table',
            'id',
            'second_other',
            'other_id',
            $simpleResolver
        );

        $value = $resolver->unresolved(['value1', 'value1']);
        $resolver->resolve($value);
        $resolvedInstance = $resolver->unresolved(['value1', 'value1']);
        unset($value);

        $this->assertEquals(1, $resolver->resolve($resolvedInstance));
    }

    #[Test]
    public function allowsToCreateAutoincrementedSingleTableResolver()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver(
            'some_table',
            'other',
            'id'
        )->withAutoIncrement(['other' => 'value']);

        $valueOne = $resolver->unresolved('value1');
        $valueTwo = $resolver->unresolved('value2');

        $this->assertEquals(
            [1, 10],
            [$resolver->resolve($valueOne), $resolver->resolve($valueTwo)]
        );
    }

    #[Test]
    public function resolvesValuesAcrossMultipleBatches(): void
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id')
            ->withBatchSize(2);

        $identifiers = [
            $resolver->unresolved('value1'),
            $resolver->unresolved('value3'),
            $resolver->unresolved('value4'),
        ];

        $this->assertSame(
            [1, 3, 4],
            array_map(
                static fn (Identifier $identifier): int => $resolver->resolve($identifier),
                $identifiers
            )
        );
    }

    #[Test]
    public function resolvesAutoIncrementedValuesAcrossMultipleBatches(): void
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id')
            ->withBatchSize(2)
            ->withAutoIncrement(['other' => 'value']);

        $identifiers = [
            $resolver->unresolved('value1'),
            $resolver->unresolved('new_value_a'),
            $resolver->unresolved('new_value_b'),
            $resolver->unresolved('new_value_c'),
        ];

        $resolved = array_map(
            static fn (Identifier $identifier): int => $resolver->resolve($identifier),
            $identifiers
        );

        $this->assertSame(1, $resolved[0]);
        $this->assertCount(4, array_unique($resolved));
        $this->assertGreaterThan(1, $resolved[1]);
        $this->assertGreaterThan($resolved[1], $resolved[2]);
        $this->assertGreaterThan($resolved[2], $resolved[3]);
    }

    #[Test]
    public function allowsToSpecifyFiltersForSingleValueResolver()
    {
        $resolver = $this->resolverFactory
            ->createSingleValueResolver(
                'some_table',
                'other',
                'id'
            )
            ->withFilter(['id' => [1, 3]]);

        $valueOne = $resolver->unresolved('value1');
        $valueThree = $resolver->unresolved('value3');
        $valueFour = $resolver->unresolved('value4');

        $resolver->resolve($valueOne);
        $resolver->resolve($valueThree);

        $this->expectException(IdentifierNotResolved::class);

        $resolver->resolve($valueFour);
    }


    #[Test]
    public function insertOnDuplicateAllowsToCreateFormattedFieldValues()
    {
        $resolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');

        $insert = InsertOnDuplicate::create('another_table', ['other_id', 'second_other'])
            ->withResolver($resolver)
            ->withFormatted('second_other', 'other=%s')
            ->withRow($resolver->unresolved('value1'), $resolver->unresolved('value1'))
            ->withRow($resolver->unresolved('value3'), 'value3')
            ->withRow($resolver->unresolved('value4'), $resolver->unresolved('value4'))
        ;

        $insert->executeIfNotEmpty($this->sql);

        $this->assertEquals(
            [
                ['id' => '1', 'other_id' => '1', 'second_other' => 'value1'],
                ['id' => '2', 'other_id' => '3', 'second_other' => 'value1'],
                ['id' => '4', 'other_id' => '1', 'second_other' => 'value2'],
                ['id' => '8', 'other_id' => '4', 'second_other' => 'value4'],
                ['id' => '9', 'other_id' => '4', 'second_other' => 'value5'],
                ['id' => '10', 'other_id' => '1', 'second_other' => 'other=1'],
                ['id' => '11', 'other_id' => '3', 'second_other' => 'other=value3'],
                ['id' => '12', 'other_id' => '4', 'second_other' => 'other=4'],

            ],
            $this->fetchTableData('another_table')
        );
    }

    #[Test]
    public function resolvesExistingIdWithMultiSourceResolver(): void
    {
        $this->seedMultiSourceRow(5, 1, 2, 'existing');
        [$multiResolver] = $this->createMultiSourceResolvers();

        $identifier = $multiResolver->unresolved([
            'some_id' => 'value1',
            'another_id' => ['value1', 'value3'],
        ]);

        $this->assertSame(5, $multiResolver->resolve($identifier));
    }

    #[Test]
    public function allocatesMissingIdWithMultiSourceResolver(): void
    {
        $this->seedMultiSourceRow(5, 1, 2, 'existing');
        [$multiResolver] = $this->createMultiSourceResolvers();

        $identifier = $multiResolver->unresolved([
            'some_id' => 'value3',
            'another_id' => ['value2', 'value1'],
        ]);

        $this->assertSame(6, $multiResolver->resolve($identifier));
        $this->assertTrue($multiResolver->isAllocatedId(6));
    }

    #[Test]
    public function skipsUnresolvableMultiSourceRowsInInsertOnDuplicate(): void
    {
        $this->seedMultiSourceRow(5, 1, 2, 'existing');
        [$multiResolver, $someResolver, $anotherResolver] = $this->createMultiSourceResolvers();

        InsertOnDuplicate::create('multi_source_table', ['id', 'some_id', 'another_id', 'label'])
            ->withResolver($multiResolver)
            ->withResolver($someResolver)
            ->withResolver($anotherResolver)
            ->onDuplicate(['label'])
            ->withRow(
                $multiResolver->unresolved(['some_id' => 'value1', 'another_id' => ['value1', 'value3']]),
                $someResolver->unresolved('value1'),
                $anotherResolver->unresolved(['value1', 'value3']),
                'updated'
            )
            ->withRow(
                $multiResolver->unresolved(['some_id' => 'missing', 'another_id' => ['value2', 'value1']]),
                $someResolver->unresolved('missing'),
                $anotherResolver->unresolved(['value2', 'value1']),
                'skipped-first'
            )
            ->withRow(
                $multiResolver->unresolved(['some_id' => 'value3', 'another_id' => ['missing', 'value1']]),
                $someResolver->unresolved('value3'),
                $anotherResolver->unresolved(['missing', 'value1']),
                'skipped-second'
            )
            ->executeIfNotEmpty($this->sql);

        $this->assertEquals(
            [
                ['id' => '5', 'some_id' => '1', 'another_id' => '2', 'label' => 'updated'],
            ],
            $this->fetchTableData('multi_source_table')
        );
    }

    #[Test]
    public function multiSourceResolverThrowsWhenAutoIncrementDisabledAndRowMissing(): void
    {
        $this->createMultiSourceTable();
        [$multiResolver] = $this->createMultiSourceResolvers();
        $multiResolver = $multiResolver->withoutAutoIncrement();

        $missingId = $multiResolver->unresolved([
            'some_id' => 'value3',
            'another_id' => ['value2', 'value1'],
        ]);

        $this->expectException(IdentifierNotResolved::class);
        $multiResolver->resolve($missingId);
    }

    /**
     * @return array{0: MultiSourceResolver, 1: SingleTableResolver, 2: CombinedTableResolver}
     */
    private function createMultiSourceResolvers(): array
    {
        $someResolver = $this->resolverFactory->createSingleValueResolver('some_table', 'other', 'id');
        $anotherResolver = $this->resolverFactory
            ->createCombinedValueResolver('another_table', 'id', 'second_other', 'other_id', $someResolver)
            ->withoutAutoIncrement();

        $multiResolver = $this->resolverFactory
            ->createMultiSourceResolver('multi_source_table', 'id', [
                'some_id' => $someResolver,
                'another_id' => $anotherResolver,
            ])
            ->withDefaultValues(['label' => '']);

        return [$multiResolver, $someResolver, $anotherResolver];
    }

    private function seedMultiSourceRow(int $id, int $someId, int $anotherId, string $label): void
    {
        $this->createMultiSourceTable();
        $this->sql->prepareStatementForSqlObject(
            $this->sql->insert('multi_source_table')->values([
                'id' => $id,
                'some_id' => $someId,
                'another_id' => $anotherId,
                'label' => $label,
            ])
        )->execute();
    }

    private function createMultiSourceTable(): void
    {
        $table = new CreateTable('multi_source_table');
        $table->addColumn(new Integer('id', false, null, ['identity' => true]))
            ->addColumn(new Integer('some_id'))
            ->addColumn(new Integer('another_id'))
            ->addColumn(new Varchar('label', 255))
            ->addConstraint(new PrimaryKey('id'))
            ->addConstraint(new Index(['some_id', 'another_id']));
        $this->connection->createStatement($this->sql->buildSqlString($table))->execute();
    }

    protected function loadTableFixtures(Adapter $connection): void
    {
        $this->sql = new Sql($connection);
        $this->dropFixtureTables($connection);

        $someTable = new CreateTable('some_table');
        $someTable->addColumn(new Integer('id', false, null, ['identity' => true]))
            ->addColumn(new Varchar('other', 255))
            ->addConstraint(new PrimaryKey('id'))
            ->addConstraint(new Index('other'));
        $connection->createStatement($this->sql->buildSqlString($someTable))->execute();

        $anotherTable = new CreateTable('another_table');
        $anotherTable->addColumn(new Integer('id', false, null, ['identity' => true]))
            ->addColumn(new Integer('other_id'))
            ->addColumn(new Varchar('second_other', 255))
            ->addConstraint(new PrimaryKey('id'))
            ->addConstraint(new Index(['other_id', 'second_other']));
        $connection->createStatement($this->sql->buildSqlString($anotherTable))->execute();

        $numericTable = new CreateTable('table_with_numeric_text');
        $numericTable->addColumn(new Integer('id', false, null, ['identity' => true]))
            ->addColumn(new Varchar('numeric_text', 255))
            ->addConstraint(new PrimaryKey('id'));
        $connection->createStatement($this->sql->buildSqlString($numericTable))->execute();

        $this->testDb->importFixture(
            dirname(__DIR__) . '/fixture/table-resolver',
            ImportMode::Truncate,
            $connection
        );
    }

    private function dropFixtureTables(Adapter $connection): void
    {
        foreach (self::FIXTURE_TABLES as $table) {
            $connection->createStatement($this->sql->buildSqlString(new DropTableIfExists($table)))->execute();
        }
    }

    public function fetchTableData(string $tableName)
    {
        return iterator_to_array($this->sql->prepareStatementForSqlObject($this->sql->select($tableName)->order('id asc'))->execute());
    }
}
