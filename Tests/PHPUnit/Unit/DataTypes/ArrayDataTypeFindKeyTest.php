<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\DataTypes\ArrayDataType;
use PHPUnit\Framework\TestCase;

/**
 * Verifies strict and case-insensitive array value searches preserve keys.
 */
class ArrayDataTypeFindKeyTest extends TestCase
{
    /**
     * Default matching is strict, including scalar types and string case.
     */
    public function testMatchesStrictlyByDefault() : void
    {
        $array = ['number' => 1, 'string' => '1', 'boolean' => true, 'label' => 'New'];

        self::assertSame('number', ArrayDataType::findKey($array, 1));
        self::assertSame('string', ArrayDataType::findKey($array, '1'));
        self::assertSame('boolean', ArrayDataType::findKey($array, true));
        self::assertNull(ArrayDataType::findKey($array, 'new'));
    }

    /**
     * Unicode string case is ignored without coercing other value types.
     */
    public function testIgnoresStringCaseWithoutCoercion() : void
    {
        $array = ['number' => 1, 'string' => '1', 'label' => "\u{00D6}ffnen"];

        self::assertSame('label', ArrayDataType::findKey($array, "\u{00F6}FFNEN", false));
        self::assertSame('string', ArrayDataType::findKey($array, '1', false));
        self::assertSame('number', ArrayDataType::findKey($array, 1, false));
        self::assertNull(ArrayDataType::findKey($array, true, false));
    }

    /**
     * Duplicate values return the first key even when a later match has exact case.
     */
    public function testReturnsFirstMatchingKey() : void
    {
        self::assertSame(0, ArrayDataType::findKey([0 => 'New', 'later' => 'NEW'], 'NEW', false));
        self::assertSame('', ArrayDataType::findKey(['' => null, 'later' => null], null));
    }

    /**
     * Missing values return null and searches do not normalize whitespace.
     */
    public function testDoesNotTrimOrInventMatches() : void
    {
        self::assertNull(ArrayDataType::findKey([], 'New'));
        self::assertNull(ArrayDataType::findKey(['New'], ' New ', false));
        self::assertNull(ArrayDataType::findKey(['New'], 'Missing', false));
    }
}
