<?php
namespace exface\Core\Tests\PHPUnit\Unit\DataTypes;

use exface\Core\DataTypes\MarkdownDataType;
use PHPUnit\Framework\TestCase;

/**
 * Tests reusable Markdown placeholder escape cleanup without a Workbench.
 */
class MarkdownEscapeCleanupTest extends TestCase
{
    /**
     * Both editor escapes are removed only in complete placeholders, without recursive replacements.
     */
    public function testSanitizesPlaceholderEscapesAndPreservesOtherMarkdown() : void
    {
        $markdown = "\\# Literal heading\n\\~literal\\~ \\[not a placeholder]\n"
            . "\\[#concept#] [#concept#] \\[#\\~input:UID#] [#\\~input:UID#]\n"
            . "[#=User('LOCALE')#] [#path\\file#] \\[#unfinished";
        $expected = "\\# Literal heading\n\\~literal\\~ \\[not a placeholder]\n"
            . "[#concept#] [#concept#] [#~input:UID#] [#~input:UID#]\n"
            . "[#=User('LOCALE')#] [#path\\file#] \\[#unfinished";

        self::assertSame($expected, MarkdownDataType::sanitizePlaceholders($markdown));
        self::assertSame($expected, MarkdownDataType::sanitizePlaceholders($expected));
        self::assertSame('', MarkdownDataType::sanitizePlaceholders(''));
    }
}