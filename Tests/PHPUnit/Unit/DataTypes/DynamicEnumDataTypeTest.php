<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\DataTypes\StringEnumDataType;
use exface\Core\Factories\DataTypeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Verifies dynamic enum parsing preserves the enum's base value type.
 */
class DynamicEnumDataTypeTest extends TestCase
{
    /**
     * Numeric codes remain numbers when supplied as numbers or trimmed strings.
     */
    public function testParsesNumericCodesAsNumbers() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([0 => 'None', 10 => 'New', '2.5' => 'Partial']);

        foreach ([10, '10', ' 10 '] as $input) {
            self::assertSame(10, $type->parse($input));
        }
        self::assertSame(0, $type->parse(0));
        self::assertSame(0, $type->parse('0'));
        self::assertSame(2.5, $type->parse(2.5));
        self::assertSame(2.5, $type->parse(' 2.5 '));
    }

    /**
     * Labels resolve to numeric codes, including fractional codes.
     */
    public function testParsesNumericEnumLabelsAsNumbers() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([10 => 'New', '2.5' => 'Partial']);
        $type->setShowValues(false);

        self::assertSame(10, $type->parse(' New '));
        self::assertSame(2.5, $type->parse('Partial'));
    }

    /**
     * Empty inputs remain null when the enum has no empty code.
     */
    public function testPreservesNullAndEmptyInputs() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([10 => 'New']);

        self::assertNull($type->parse(null));
        self::assertNull($type->parse('   '));
    }

    /**
     * String enum codes are not converted to numbers and still accept labels.
     */
    public function testPreservesStringEnumCodesAndLabels() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), StringEnumDataType::class);
        $type->setValues(['01' => 'First', 'NEW' => 'New']);
        $type->setShowValues(false);

        self::assertSame('01', $type->parse(' 01 '));
        self::assertSame('01', $type->parse('First'));
        self::assertSame('NEW', $type->parse('New'));
    }
}
