<?php
namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Widgets\Console;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Specifies that an invalid command configuration of a Console is reported when its UXON is imported.
 *
 * WHY: the allow-list is compiled lazily, because its UXON properties may come in any order. Designers must
 * still see a broken configuration when the page or dialog is loaded - not only when the first command runs.
 */
class ConsoleConfigurationValidationTest extends TestCase
{
    /**
     * Creates an empty Console on a blank in-memory page - no persisted metamodel needed.
     *
     * @return Console
     */
    private function createConsole() : Console
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'console-configuration-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        return WidgetFactory::create(UiPageFactory::createBlank($workbench, ''), 'Console');
    }

    /**
     * Configurations that can only be detected once all properties are known.
     *
     * @return array
     */
    public static function invalidConfigurations() : array
    {
        return [
            'regex in strict console' => [['security_level' => 'strict', 'allowed_commands' => ['git status', '/git .*/']]],
            'regex in strict console, level last' => [['allowed_commands' => ['/git .*/'], 'security_level' => 'strict']],
            'chaining in strict console' => [['allow_chaining' => true, 'security_level' => 'strict', 'allowed_commands' => ['git status']]],
            'unknown security level' => [['security_level' => 'open', 'allowed_commands' => ['git status']]]
        ];
    }

    /**
     * Invalid combinations fail while the widget is created.
     */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationFailsOnImport(array $uxon) : void
    {
        $this->expectException(WidgetConfigurationError::class);
        $this->createConsole()->importUxonObject(new UxonObject($uxon));
    }

    /**
     * A valid strict configuration imports without errors and keeps its rules.
     */
    public function testValidStrictConfigurationImports() : void
    {
        $console = $this->createConsole();
        $console->importUxonObject(new UxonObject([
            'security_level' => 'strict',
            'allowed_commands' => ['git status', ['command' => 'vendor/bin/behat', 'arguments' => 'path', 'flags' => ['dry-run']]],
            'start_commands' => ['git status']
        ]));
        $this->assertSame('strict', $console->getSecurityLevel());
        $this->assertTrue($console->isCommandAllowed('vendor/bin/behat x.feature --dry-run'));
    }
}
