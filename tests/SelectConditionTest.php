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
use Laminas\Db\Sql\Where;

class SelectConditionTest extends TestCase
{
    private SelectConditionFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new SelectConditionFactory();
    }

    #[Test]
    public function appliesImpossibleConditionWhenEmptyListOfValuesProvided(): void
    {
        $condition = $this->factory->in([]);

        $where = new Where();
        $condition->apply('some_field', $where);

        $this->assertEquals(
            (new Where())
                ->equalTo('some_field', null)
                ->notEqualTo('some_field', null),
            $where
        );
    }
    
    #[Test]
    public function appliesListOfValuesAsInConditionOnWhereInstance(): void
    {
        $condition = $this->factory->in([1, 2, 3]);


        $where = new Where();
        $condition->apply('field_name', $where);

        $this->assertEquals(
            (new Where())
                ->in('field_name', [1, 2, 3]),
            $where
        );
    }

    #[Test]
    #[TestWith([1, 1000])]
    #[TestWith([1000, 2000])]
    #[TestWith([400, 1567])]
    public function appliesRangeConditionIntoWhere(int $startRange, int $endRange): void
    {
        $condition = $this->factory->range($startRange, $endRange);

        $where = new Where();
        $condition->apply('field', $where);

        $this->assertEquals(
            (new Where())
                ->greaterThanOrEqualTo('field', $startRange)
                ->lessThanOrEqualTo('field', $endRange),
            $where
        );
    }
}
