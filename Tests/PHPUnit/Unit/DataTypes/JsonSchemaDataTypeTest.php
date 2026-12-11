<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\JsonSchemaDataType;
use PHPUnit\Framework\TestCase;

/**
 * Verifies comparator guidance exposed in generated condition schemas.
 */
class JsonSchemaDataTypeTest extends TestCase
{
    /**
     * Every allowed comparator must be described using its existing symbolic name.
     *
     * @return void
     */
    public function testConditionSchemaDescribesEveryAllowedComparator() : void
    {
        $comparatorSchema = JsonSchemaDataType::buildSchemaForCondition()['properties']['comparator'];

        self::assertEqualsCanonicalizing(ComparatorDataType::getValuesStatic(), $comparatorSchema['enum']);
        foreach ($comparatorSchema['enum'] as $comparator) {
            self::assertStringContainsString(
                $comparator . ' (' . ComparatorDataType::findConstant($comparator) . ')',
                $comparatorSchema['description']
            );
        }
    }
}
