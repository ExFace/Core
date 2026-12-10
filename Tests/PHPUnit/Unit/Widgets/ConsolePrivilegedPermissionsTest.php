<?php
namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Widgets\Console;
use PHPUnit\Framework\TestCase;

/**
 * Specifies in which consoles privileged mode is offered at all.
 *
 * WHY: privileged mode only makes sense where it changes something - in consoles with catch-all regular
 * expressions or `allow_chaining`. Everywhere else the console must not offer the mode, because switching
 * it on would not change anything and would only confuse users. These checks only look at the
 * configuration, so no workbench is needed.
 */
class ConsolePrivilegedPermissionsTest extends TestCase
{
    /**
     * Defines the framework-global list separator needed by the Console (see ConsoleCommandAllowListTest).
     */
    protected function setUp(): void
    {
        if (!defined('EXF_LIST_SEPARATOR')) {
            define('EXF_LIST_SEPARATOR', ',');
        }
    }

    /**
     * Instantiates a real Console widget without the framework constructor (see ConsoleCommandAllowListTest).
     *
     * @param array $allowedCommands
     * @param bool $allowChaining
     * @return Console
     */
    private function createConsole(array $allowedCommands, bool $allowChaining = false): Console
    {
        /** @var Console $console */
        $console = (new \ReflectionClass(Console::class))->newInstanceWithoutConstructor();
        $console->setAllowedCommands(new UxonObject($allowedCommands));
        $console->setAllowChaining($allowChaining);
        return $console;
    }

    /**
     * Only listed commands - nothing to switch on.
     */
    public function testListedCommandsOnlyHaveNoPrivilegedPermissions(): void
    {
        $console = $this->createConsole(['git status', '/git log .*/']);
        $this->assertFalse($console->hasPrivilegedPermissions());
        $this->assertFalse($console->isPrivilegedModeAvailable());
    }

    /**
     * A catch-all regular expression is only usable in privileged mode.
     */
    public function testCatchAllIsPrivilegedPermission(): void
    {
        $this->assertTrue($this->createConsole(['git status', '/.*/'])->hasPrivilegedPermissions());
    }

    /**
     * Command chains are only usable in privileged mode.
     */
    public function testChainingIsPrivilegedPermission(): void
    {
        $this->assertTrue($this->createConsole(['git status'], true)->hasPrivilegedPermissions());
    }
}
