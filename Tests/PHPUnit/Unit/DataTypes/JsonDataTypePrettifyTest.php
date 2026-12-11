<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\DataTypes\JsonDataType;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers lossless whitespace-only JSON formatting and structured input compatibility.
 */
class JsonDataTypePrettifyTest extends TestCase
{
    /**
     * Formatting preserves original tokens even when PHP cannot represent their values.
     *
     * @param string $json
     * @param string $expected
     * @return void
     */
    #[DataProvider('jsonValues')]
    public function testPreservesJsonTokens(string $json, string $expected): void
    {
        self::assertSame($expected, JsonDataType::prettify($json, true));
        self::assertSame($expected, JsonDataType::prettify($expected, true));
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function jsonValues(): iterable
    {
        yield 'large integer' => ['{"id":9223372036854775807123}', "{\n    \"id\": 9223372036854775807123\n}"];
        yield 'overflowing exponent' => ['{"measurement":1e400}', "{\n    \"measurement\": 1e400\n}"];
        yield 'numeric spelling' => ['[1.2300,-0,1E+02,1e-400]', "[\n    1.2300,\n    -0,\n    1E+02,\n    1e-400\n]"];
        yield 'duplicate keys' => ['{"key":1,"key":2}', "{\n    \"key\": 1,\n    \"key\": 2\n}"];
        yield 'empty containers and scalars' => [
            " \t[ { }, [ ], true, false, null ]\r\n",
            "[\n    {},\n    [],\n    true,\n    false,\n    null\n]"
        ];
        yield 'nested containers' => [
            '{"rows":[{"value":0}],"empty":{}}',
            "{\n    \"rows\": [\n        {\n            \"value\": 0\n        }\n    ],\n    \"empty\": {}\n}"
        ];
        yield 'string escapes and punctuation' => [
            '{"text":" { [ , : ] } \\"quoted\\" \\\\ \\u00e4 \\/ \\n"}',
            "{\n    \"text\": " . '" { [ , : ] } \\"quoted\\" \\\\ \\u00e4 \\/ \\n"' . "\n}"
        ];
        yield 'top-level string' => [' "a b" ', '"a b"'];
        yield 'top-level null' => [' null ', 'null'];
        yield 'top-level number' => [' 123456789012345678901234567890 ', '123456789012345678901234567890'];
    }

    /**
     * PHP arrays and objects still use the standard JSON encoder.
     *
     * @return void
     */
    public function testFormatsStructuredInput(): void
    {
        self::assertSame("{\n    \"rows\": []\n}", JsonDataType::prettify(['rows' => []]));
        self::assertSame('{}', JsonDataType::prettify(new \stdClass()));
    }

    /**
     * Default formatting uses native normalization rather than the lossless scanner.
     *
     * @return void
     */
    public function testUsesFastFormattingByDefault(): void
    {
        $json = '{"value":1.2300,"key":1,"key":2,"text":"\u0061"}';
        $expected = "{\n    \"value\": 1.23,\n    \"key\": 2,\n    \"text\": \"a\"\n}";

        self::assertSame($expected, JsonDataType::prettify($json));
        self::assertSame($expected, JsonDataType::prettify($json, false));
        self::assertSame('null', JsonDataType::prettify('null'));
    }

    /**
     * Native encoding must report overflow instead of returning an empty result.
     *
     * @return void
     */
    public function testReportsNativeNumericOverflow(): void
    {
        $this->expectException(DataTypeCastingError::class);
        JsonDataType::prettify('{"measurement":1e400}');
    }

    /**
     * Lossless formatting validates input too.
     *
     * @return void
     */
    public function testRejectsInvalidLosslessJson(): void
    {
        $this->expectException(DataTypeCastingError::class);
        JsonDataType::prettify('{"incomplete":', true);
    }

    /**
     * Invalid input must not be silently replaced with a JSON null value.
     *
     * @return void
     */
    public function testRejectsInvalidJson(): void
    {
        $this->expectException(DataTypeCastingError::class);
        JsonDataType::prettify('{"incomplete":');
    }
}
