<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\DataTypes\StringEnumDataType;
use exface\Core\Factories\DataTypeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Verifies case-insensitive dynamic enum label parsing.
 */
class DynamicEnumLabelParsingTest extends TestCase
{
    /**
     * Mixed-case labels still resolve to numeric codes after whitespace trimming.
     */
    public function testParsesNumericEnumLabelsWithoutCaseSensitivity() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([0 => 'None', 10 => 'New']);
        $type->setShowValues(false);

        self::assertSame(0, $type->parse('NONE'));
        self::assertSame(10, $type->parse(' nEw '));
    }

    /**
     * Label matching handles non-ASCII case pairs and keeps the first duplicate.
     */
    public function testParsesStringEnumLabelsWithoutCaseSensitivity() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), StringEnumDataType::class);
        $type->setValues(['FIRST' => 'New', 'SECOND' => 'NEW', 'OPEN' => "\u{00D6}ffnen"]);
        $type->setShowValues(false);

        self::assertSame('FIRST', $type->parse('new'));
        self::assertSame('OPEN', $type->parse("\u{00F6}FFNEN"));
    }

    /**
     * Exact enum values take precedence over labels with different casing.
     */
    public function testPrefersEnumValuesOverCaseInsensitiveLabels() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), StringEnumDataType::class);
        $type->setValues(['new' => 'Existing', 'OTHER' => 'NEW']);
        $type->setShowValues(false);

        self::assertSame('new', $type->parse('new'));
        self::assertSame('OTHER', $type->parse('NeW'));
    }

    /**
     * Value-prefixed display labels remain supported.
     */
    public function testParsesValuePrefixedLabelsWithoutCaseSensitivity() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([10 => 'New']);

        self::assertSame(10, $type->parse(' 10 nEW '));
    }
}
