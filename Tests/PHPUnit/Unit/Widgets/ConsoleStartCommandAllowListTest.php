<?php
namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use exface\Core\Widgets\Console;
use exface\Core\CommonLogic\UxonObject;

/**
 * Specifies which start commands may authorize themselves.
 *
 * Why: consoles that only define start_commands (e.g. the app repair console) must keep working, while
 * data-produced commands and placeholder-led templates must never grant permission. No shell command is
 * executed; only the authorization decision is asserted.
 */
class ConsoleStartCommandAllowListTest extends TestCase
{
    /**
     * Creates a real Console without its constructor, so the test needs no UiPage or workbench.
     */
    private function createConsole(array $allowed = null, array $start = null, bool $startFirst = false): Console
    {
        /** @var Console $console */
        $console = (new \ReflectionClass(Console::class))->newInstanceWithoutConstructor();
        if ($startFirst && $start !== null) {
            $console->setStartCommands(new UxonObject($start));
        }
        if ($allowed !== null) {
            $console->setAllowedCommands(new UxonObject($allowed));
        }
        if (! $startFirst && $start !== null) {
            $console->setStartCommands(new UxonObject($start));
        }
        return $console;
    }

    /**
     * Commands a repair-style console (start command only) must allow or deny.
     */
    public static function repairConsoleCases(): array
    {
        return [
            ['action axenox.PackageManager:InstallApp exface.Core', true],
            ['action axenox.PackageManager:InstallApp a.B,c.D', true],
            ['action axenox.PackageManager:InstallApp exface.Core & whoami', false],
            ['action axenox.PackageManager:InstallApp -x', false],
            ['action axenox.PackageManager:InstallApp $(whoami)', false],
            ['action axenox.PackageManager:InstallApp a b', false],
        ];
    }

    /**
     * A literal-led start command template is allowed with strict single-token placeholders.
     */
    #[DataProvider('repairConsoleCases')]
    public function testLiteralLedStartCommandTemplateIsAllowedStrictly(string $command, bool $expected): void
    {
        $console = $this->createConsole(null, ['action axenox.PackageManager:InstallApp [#ALIAS#]']);
        $this->assertSame($expected, $console->isCommandAllowed($command));
    }

    /**
     * A placeholder-only start command lets data choose the executable, so it must never authorize itself.
     */
    public function testPlaceholderLedStartCommandIsNotAllowed(): void
    {
        $console = $this->createConsole(null, ['[#behat_command#]']);
        $this->assertFalse($console->isCommandAllowed('whoami'));
        $this->assertFalse($console->isCommandAllowed('vendor/bin/action axenox.BDT:RunTest --tags=@a'));
    }

    /**
     * Prefilled (data-produced) commands must not become permissions, even if they start with a literal.
     */
    public function testPrefilledCommandsDoNotGrantPermission(): void
    {
        $console = $this->createConsole(null, ['[#behat_command#]']);
        // Simulates doPrefill(): the resolved commands are data and are stored without touching templates.
        $property = new \ReflectionProperty(Console::class, 'startCommands');
        $property->setValue($console, ['vendor/bin/action axenox.BDT:RunTest --tags="@a" & whoami']);
        $this->assertFalse($console->isCommandAllowed($console->getStartCommands()[0]));
    }

    /**
     * The result must not depend on the order of allowed_commands and start_commands in UXON.
     */
    public function testUxonPropertyOrderDoesNotMatter(): void
    {
        foreach ([true, false] as $startFirst) {
            $console = $this->createConsole(['git status'], ['action my.App:Do [#ALIAS#]'], $startFirst);
            $this->assertTrue($console->isCommandAllowed('git status'));
            $this->assertTrue($console->isCommandAllowed('action my.App:Do my.Alias'));
            $this->assertFalse($console->isCommandAllowed('whoami'));
            $this->assertSame(['git status'], $console->getAllowedCommands());
        }
    }


    /**
     * Keeps the payload of the original finding blocked: an allowed command followed by a second command.
     *
     * Moved here from the former proof-of-concept ConsoleWidgetTest, which reproduced the substring match.
     */
    public function testOriginalInjectionPayloadIsBlocked(): void
    {
        $console = $this->createConsole(['git status'], ['git status']);
        $this->assertTrue($console->isCommandAllowed('git status'));
        $this->assertFalse($console->isCommandAllowed('git status & echo INJECTION_SENTINEL'));
        $this->assertFalse($console->isCommandAllowed('git status && echo INJECTION_SENTINEL'));
    }
}