<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\DataTypes\StringEnumDataType;
use exface\Core\Exceptions\DataTypes\DataTypeValidationError;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Tests\PHPUnit\Support\NumericStaticEnumDataType;
use exface\Core\Tests\PHPUnit\Support\StringStaticEnumDataType;
use PHPUnit\Framework\TestCase;

/**
 * Covers shared label lookup and static enum parsing regressions.
 */
class EnumValueOfLabelTest extends TestCase
{
    /**
     * Both numeric implementations return typed codes, including zero and fractions.
     */
    public function testLooksUpNumericLabels() : void
    {
        foreach ([NumberEnumDataType::class, NumericStaticEnumDataType::class] as $prototype) {
            $type = DataTypeFactory::createFromPrototype(new Workbench(), $prototype);
            if ($type instanceof NumberEnumDataType) {
                $type->setValues([0 => 'None', 10 => 'New', '2.5' => 'Partial']);
                $type->setShowValues(false);
            }
            self::assertSame(0, $type->getValueOfLabel(' NONE '));
            self::assertSame(10, $type->getValueOfLabel('nEw'));
            self::assertSame(2.5, $type->getValueOfLabel('PARTIAL'));
            self::assertNull($type->getValueOfLabel('Missing'));
        }
    }

    /**
     * Case folding supports Unicode and duplicate labels resolve to the first match.
     */
    public function testLooksUpStringLabels() : void
    {
        foreach ([StringEnumDataType::class, StringStaticEnumDataType::class] as $prototype) {
            $type = DataTypeFactory::createFromPrototype(new Workbench(), $prototype);
            if ($type instanceof StringEnumDataType) {
                $type->setValues(['FIRST' => 'New', 'SECOND' => 'NEW', 'OPEN' => "\u{00D6}ffnen"]);
                $type->setShowValues(false);
            }
            self::assertSame('FIRST', $type->getValueOfLabel(' new '));
            self::assertSame('OPEN', $type->getValueOfLabel("\u{00F6}FFNEN"));
            self::assertNull($type->getValueOfLabel('Missing'));
        }
    }

    /**
     * Dynamic lookup accepts labels with and without configured value prefixes.
     */
    public function testLooksUpPrefixedDisplayLabels() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([10 => 'New']);

        self::assertSame(10, $type->getValueOfLabel(' 10 NEW '));
        self::assertSame(10, $type->getValueOfLabel('New'));
    }

    /**
     * Static string parsing reaches label lookup despite wrapped casting errors.
     */
    public function testParsesStaticStringLabelsAndValues() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), StringStaticEnumDataType::class);

        self::assertSame('FIRST', $type->parse(' new '));
        self::assertSame('OPEN', $type->parse("\u{00F6}FFNEN"));
        self::assertSame('SECOND', $type->parse('second'));
        self::assertSame('New', $type->getLabelOfValue('first'));
        self::assertNull($type->getLabelOfValue('Missing'));
    }

    /**
     * Static numeric parsing handles labels, numeric inputs, nulls and fractions.
     */
    public function testParsesStaticNumericLabelsAndValues() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumericStaticEnumDataType::class);

        self::assertSame(0, $type->parse('NONE'));
        self::assertSame(10, $type->parse(' nEw '));
        self::assertSame(10, $type->parse(10));
        self::assertSame(10, $type->parse(' 10 '));
        self::assertSame(2.5, $type->parse(2.5));
        self::assertSame(2.5, $type->parse('PARTIAL'));
        self::assertNull($type->parse(null));
        self::assertNull($type->parse(''));
    }

    /**
     * Numeric parent parsing must not let unknown codes bypass enum validation.
     */
    public function testRejectsUnknownStaticNumericCode() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumericStaticEnumDataType::class);

        $this->expectException(DataTypeValidationError::class);
        $type->parse(99);
    }

    /**
     * Unknown labels retain the datatype validation exception contract.
     */
    public function testRejectsUnknownStaticStringLabel() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), StringStaticEnumDataType::class);

        $this->expectException(DataTypeValidationError::class);
        $type->parse('Missing');
    }
}
