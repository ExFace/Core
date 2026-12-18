<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\HttpStatusCodeDataType;
use exface\Core\DataTypes\NumberEnumDataType;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Tests\PHPUnit\Support\LiteralPrefixStaticEnumDataType;
use PHPUnit\Framework\TestCase;

/**
 * Verifies enum label fallback respects the display-prefix setting.
 */
class EnumShowValuesTest extends TestCase
{
    /**
     * Ordinary static enums must not strip literal prefixes from their labels.
     */
    public function testPreservesLiteralStaticLabelPrefixes() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), LiteralPrefixStaticEnumDataType::class);

        self::assertSame(10, $type->getValueOfLabel('10 New'));
        self::assertSame(10, $type->parse('10 New'));
        self::assertNull($type->getValueOfLabel('New'));
    }

    /**
     * HTTP status codes retain their opt-in setting and existing setter.
     */
    public function testRespectsHttpStatusDisplaySetting() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), HttpStatusCodeDataType::class);

        self::assertSame(404, $type->getValueOfLabel('404 Not Found'));
        self::assertSame(404, $type->getValueOfLabel('Not Found'));

        $type->setShowValues(false);
        self::assertSame(404, $type->getValueOfLabel('Not Found'));
        self::assertSame(404, $type->parse('Not Found'));
        self::assertNull($type->getValueOfLabel('404 Not Found'));
    }

    /**
     * Dynamic enums only accept generated prefixes while they are displayed.
     */
    public function testRespectsDynamicDisplaySetting() : void
    {
        $type = DataTypeFactory::createFromPrototype(new Workbench(), NumberEnumDataType::class);
        $type->setValues([1 => 'Major']);

        self::assertSame(1, $type->getValueOfLabel('1 Major'));
        self::assertSame(1, $type->getValueOfLabel('Major'));

        $type->setShowValues(false);
        self::assertSame(1, $type->getValueOfLabel('Major'));
        self::assertSame(1, $type->parse('Major'));
        self::assertNull($type->getValueOfLabel('1 Major'));
    }
}
