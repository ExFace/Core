<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\HttpStatusCodeDataType;
use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\DataTypes\StringEnumDataType;
use exface\Core\Factories\DataTypeFactory;
use PHPUnit\Framework\TestCase;

/**
 * Verifies value prefixes affect enum display but do not prevent label parsing.
 */
class EnumUnprefixedLabelTest extends TestCase
{
    /**
     * Dynamic numeric labels accept both forms and retain numeric result types.
     */
    public function testParsesDynamicNumericLabelsWithAndWithoutPrefixes() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([0 => 'None', 1 => 'Major', '2.5' => 'Partial']);
        $labels = $type->getLabels();

        foreach (['Major', '1 Major', ' major '] as $label) {
            self::assertSame(1, $type->getValueOfLabel($label));
            self::assertSame(1, $type->parse($label));
        }
        self::assertSame(0, $type->parse('NONE'));
        self::assertSame(2.5, $type->parse('partial'));
        self::assertSame($labels, $type->getLabels());
    }

    /**
     * Raw labels also work with custom display delimiters and string enum codes.
     */
    public function testParsesDynamicStringLabelsWithCustomDelimiter() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), StringEnumDataType::class);
        $type->setValues(['OPEN' => "\u{00D6}ffnen"]);
        $type->setValueLabelDelimiter(': ');

        self::assertSame('OPEN', $type->getValueOfLabel("\u{00F6}FFNEN"));
        self::assertSame('OPEN', $type->parse("open: \u{00F6}FFNEN"));
        self::assertSame('OPEN', $type->parse("\u{00F6}FFNEN"));
        self::assertNull($type->getValueOfLabel('Missing'));
    }

    /**
     * Static HTTP status labels support raw phrases without changing display options.
     */
    public function testParsesStaticLabelsWithAndWithoutPrefixes() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), HttpStatusCodeDataType::class);
        $labels = $type->getLabels();

        foreach (['Not Found', '404 Not Found', ' not found '] as $label) {
            self::assertSame(404, $type->getValueOfLabel($label));
            self::assertSame(404, $type->parse($label));
        }
        self::assertNull($type->getValueOfLabel('403 Not Found'));
        self::assertNull($type->getValueOfLabel('Missing'));
        self::assertSame($labels, $type->getLabels());
    }

    /**
     * Full display labels take precedence over ambiguous unprefixed labels.
     */
    public function testPrefersFullDisplayLabels() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([1 => 'Major', 2 => '1 Major']);

        self::assertSame(1, $type->getValueOfLabel('1 Major'));
        self::assertSame(2, $type->getValueOfLabel('2 1 Major'));
        self::assertSame(1, $type->parse('Major'));
    }
}
