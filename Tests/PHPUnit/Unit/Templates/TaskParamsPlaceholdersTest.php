<?php
namespace exface\Core\Tests\PHPUnit\Unit\Templates;

use exface\Core\Templates\Placeholders\TaskParamsPlaceholders;
use PHPUnit\Framework\TestCase;

/**
 * Covers the detection of a single task placeholder in a string.
 * 
 * @author Miriam Seitz
 */
class TaskParamsPlaceholdersTest extends TestCase
{
    /**
     * @return array
     */
    public static function providerTaskParamInPlaceholder() : array
    {
        return [
            'prefill' => ['[#~task:prefill#]', 'prefill'],
            'whitespace around' => [" [#~task:data#]\n", 'data'],
            'other prefix' => ['[#~config:foo#]', null],
            'whitespace inside brackets is not resolved by renderers' => ['[# ~task:prefill #]', null],
            'text around' => ['text [#~task:data#]', null],
            'multiple' => ['[#~task:a#][#~task:b#]', null],
            'no placeholder' => ['{"object_alias":"x"}', null],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }

    /**
     * @dataProvider providerTaskParamInPlaceholder
     * 
     * @param string|null $value
     * @param string|null $expected
     * @return void
     */
    public function testFindTaskParamInPlaceholder(?string $value, ?string $expected) : void
    {
        $this->assertSame($expected, TaskParamsPlaceholders::findTaskParamInPlaceholder($value));
    }
}
