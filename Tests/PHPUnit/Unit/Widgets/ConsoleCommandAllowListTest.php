<?php
namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use PHPUnit\Framework\TestCase;
use exface\Core\Widgets\Console;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\Security\CommandAllowListConfigError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;

/**
 * Specifies how the Console widget authorizes complete commands.
 *
 * Why: Console::isCommandAllowed() must allow exactly the configured commands and reject anything that
 * merely contains one of them or chains another command after it. The web console facade relies on the
 * same check, so these rules protect every interactive console. No shell command is executed.
 *
 * Start command rules (literal-led templates are allowed, placeholder-led ones are not) are covered by
 * ConsoleStartCommandAllowListTest; value types, regex entries and chaining by CommandAllowListTest.
 */
class ConsoleCommandAllowListTest extends TestCase
{
    /**
     * Defines the framework-global list separator.
     *
     * Why: the Console uses EXF_LIST_SEPARATOR as the default delimiter for placeholder value lists, so the
     * constant must exist when a Console is created. The normal workbench bootstrap defines it, but these
     * unit tests run without it.
     */
    protected function setUp(): void
    {
        if (!defined('EXF_LIST_SEPARATOR')) {
            define('EXF_LIST_SEPARATOR', ',');
        }
    }

    /**
     * Instantiate a real Console widget without the framework constructor.
     *
     * Why: the allow-list is owned by the real widget; we keep its real methods but skip the
     * constructor (which needs a UiPage and workbench), so the test stays a pure unit test.
     */
    private function createConsoleAllowing(array $allowedCommands): Console
    {
        /** @var Console $console */
        $console = (new \ReflectionClass(Console::class))->newInstanceWithoutConstructor();
        $console->setAllowedCommands(new UxonObject($allowedCommands));
        return $console;
    }

    /**
     * Keeps the owning widget and invalid permission visible together in configuration diagnostics.
     *
     * Why: an invalid entry (here a broken regular expression) must fail loudly with the widget attached,
     * and the previously valid permissions must stay in effect.
     */
    public function testInvalidAllowListRetainsWidgetAndOriginalCause() : void
    {
        $console = $this->createConsoleAllowing(['git status']);
        try {
            $console->setAllowedCommands(new UxonObject(['/(unclosed/']));
            $this->fail('Expected invalid regex configuration to fail.');
        } catch (WidgetConfigurationError $error) {
            $this->assertSame($console, $error->getWidget());
            $this->assertInstanceOf(CommandAllowListConfigError::class, $error->getPrevious());
            $this->assertStringContainsString('not a valid regular expression', $error->getMessage());
        }
        $this->assertSame(['git status'], $console->getAllowedCommands());
        $this->assertTrue($console->isCommandAllowed('git status'));
        $this->assertFalse($console->isCommandAllowed('whoami'));
    }

    /**
     * The exact configured command must be allowed.
     *
     * Why: baseline positive case - the check must not break legitimate usage.
     */
    public function testExactAllowedCommandIsAllowed(): void
    {
        $console = $this->createConsoleAllowing(['git status']);
        $this->assertTrue($console->isCommandAllowed('git status'));
    }

    /**
     * An allowed command followed by a shell separator must be rejected.
     *
     * Why: this was the original vulnerability - a substring match let "<allowed> & <anything>" reach the
     * shell. Commands are now matched completely and chain operators are rejected unless chaining is enabled.
     */
    public function testAllowedCommandWithTrailingSeparatorIsRejected(): void
    {
        $console = $this->createConsoleAllowing(['git status']);
        $this->assertFalse($console->isCommandAllowed('git status & echo INJECTION_SENTINEL'));
        $this->assertFalse($console->isCommandAllowed('git status; whoami'));
        $this->assertFalse($console->isCommandAllowed('git status && whoami'));
        $this->assertFalse($console->isCommandAllowed('git status | cat'));
    }

    /**
     * A command that merely CONTAINS an allowed command as a substring must be rejected.
     *
     * Why: guards both ends of the match - leading or trailing extra text must not pass.
     */
    public function testSubstringOfAllowedCommandIsRejected(): void
    {
        $console = $this->createConsoleAllowing(['git status']);
        $this->assertFalse($console->isCommandAllowed('echo git status'));
        $this->assertFalse($console->isCommandAllowed('git status --porcelain'));
    }

    /**
     * A completely unrelated command must be rejected.
     *
     * Why: baseline negative case.
     */
    public function testUnrelatedCommandIsRejected(): void
    {
        $console = $this->createConsoleAllowing(['git status']);
        $this->assertFalse($console->isCommandAllowed('rm -rf some_dir'));
    }

    /**
     * With no configured commands, nothing is allowed.
     *
     * Why: an empty allow-list must fail closed, not open.
     */
    public function testEmptyAllowListAllowsNothing(): void
    {
        $console = $this->createConsoleAllowing([]);
        $this->assertFalse($console->isCommandAllowed('git status'));
    }

    /**
     * A plain allow-list entry (no regex delimiters) is a literal command, matched exactly and safely.
     *
     * Why: entries without delimiters used to be passed to preg_match() as patterns, which produced a PHP
     * warning and silently denied everything. Core now builds the pattern itself, so the entry matches its
     * exact command and still rejects injection.
     */
    public function testPlainAllowListEntryIsMatchedLiterallyAndSafely(): void
    {
        /** @var Console $console */
        $console = (new \ReflectionClass(Console::class))->newInstanceWithoutConstructor();
        $console->setAllowedCommands(new UxonObject(['git status'])); // raw, non-delimited entry

        $this->assertTrue($console->isCommandAllowed('git status'));
        $this->assertFalse($console->isCommandAllowed('git status & echo INJECTION_SENTINEL'));
    }
}