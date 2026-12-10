<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Security\Authorization\UiPageAuthorizationPoint;
use exface\Core\CommonLogic\Security\SecurityManager;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Facades\WebConsoleFacade;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prevents quoted option data from changing executable detection and path normalization.
 *
 * The facade is a partial mock only to replace widget lookup and the installation root; no call
 * expectations are needed, hence AllowMockObjectsWithoutExpectations.
 */
#[AllowMockObjectsWithoutExpectations]
class WebConsoleCommandParsingTest extends TestCase
{
    /**
     * Keeps quoted operators out of chain detection so only the executable path is normalized.
     */
    public function testQuotedOptionOperatorsDoNotMakeTheCommandComplex() : void
    {
        $facade = (new \ReflectionClass(WebConsoleFacade::class))->newInstanceWithoutConstructor();
        $getCommand = new \ReflectionMethod(WebConsoleFacade::class, 'getCommand');
        foreach ([
            'vendor/bin/action axenox.BDT:RunTest --tags="@A&&@B"',
            'vendor/bin/action axenox.BDT:RunTest --tags="A && B | (C)"'
        ] as $command) {
            $this->assertSame('vendor/bin/action', $getCommand->invoke($facade, $command));
        }
        $this->assertSame('git status && git push', $getCommand->invoke($facade, 'git status && git push'));
    }

    /**
     * Keeps the real request and authorization flow testable without loading a persisted metamodel.
     *
     * Only widget lookup and the installation location are replaced. The real, disabled page
     * authorization point still verifies that the widget belongs to its real in-memory page.
     */
    private function createFacadeForDirectory(string $root, array $startCommands = []) : WebConsoleFacade
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'webconsole-command-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $point = (new \ReflectionClass(UiPageAuthorizationPoint::class))->newInstanceWithoutConstructor();
        $point->setDisabled(true);
        $security = (new \ReflectionClass(SecurityManager::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(SecurityManager::class, 'authPoints'))->setValue($security, [
            UiPageAuthorizationPoint::class => $point
        ]);
        (new \ReflectionProperty(Workbench::class, 'security'))->setValue($workbench, $security);
        $widget = WidgetFactory::create(UiPageFactory::createBlank($workbench, ''), 'Console');
        $widget->setAllowedCommands(new UxonObject(['git status', 'cd [#DIRECTORY#]']));
        $widget->setStartCommands(new UxonObject($startCommands));

        $facade = $this->getMockBuilder(WebConsoleFacade::class)
            ->setConstructorArgs([new FacadeSelector($workbench, WebConsoleFacade::class)])
            ->onlyMethods(['getWidgetFromRequest', 'getRootDirectory', 'setupStreaming'])
            ->getMock();
        $facade->method('getWidgetFromRequest')->willReturn($widget);
        $facade->method('getRootDirectory')->willReturn($root);
        $facade->method('setupStreaming')->willReturnSelf();
        return $facade;
    }

    /**
     * Rejects traversal in the request itself, rather than relying on a later cd command.
     */
    #[DataProvider('escapingWorkingDirectories')]
    public function testRejectsRequestWorkingDirectoriesOutsideRoot(string $cwd) : void
    {
        $facade = $this->createFacadeForDirectory(sys_get_temp_dir());
        $request = (new ServerRequest('POST', '/api/webconsole'))->withParsedBody([
            'cmd' => 'git status',
            'cwd' => $cwd
        ]);
        $original = getcwd();
        $this->assertNotFalse($original);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Working directory must stay within the installation root');
        try {
            (new \ReflectionMethod(WebConsoleFacade::class, 'performCommand'))->invoke($facade, $request);
        } finally {
            if (getcwd() !== $original) {
                chdir($original);
            }
        }
    }

    /**
     * Covers both separator styles because browser requests need not use the server's native style.
     *
     * @return array
     */
    public static function escapingWorkingDirectories() : array
    {
        return [['../..'], ['..\\..']];
    }

    /**
     * Normalizes safe request and cd paths identically without treating sibling prefixes as parents.
     */
    public function testNormalizesWorkingDirectoriesWithinRoot() : void
    {
        $facade = $this->createFacadeForDirectory(sys_get_temp_dir());
        $normalize = new \ReflectionMethod(WebConsoleFacade::class, 'normalizePath');
        $root = realpath(sys_get_temp_dir());
        $this->assertNotFalse($root);
        $this->assertSame($root, $normalize->invoke($facade, 'folder/..'));
        $this->assertSame($root, $normalize->invoke($facade, 'folder\\..'));
        $this->assertSame($root . DIRECTORY_SEPARATOR . '..notes', $normalize->invoke($facade, '..notes'));
        $this->assertNull($normalize->invoke($facade, '/etc'));
        $this->assertNull($normalize->invoke($facade, 'C:\\Windows'));
        $this->assertNull($normalize->invoke($facade, '\\\\server\\share'));
    }

    /**
     * Keeps the validated canonical directory, actual process cwd and relative response header consistent.
     */
    public function testAllowedCdUsesCanonicalWorkingDirectory() : void
    {
        $original = getcwd();
        $this->assertNotFalse($original);
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'exface-console-' . bin2hex(random_bytes(8));
        $child = $root . DIRECTORY_SEPARATOR . 'child';
        $this->assertTrue(mkdir($child, 0777, true));
        try {
            $facade = $this->createFacadeForDirectory($root);
            $request = (new ServerRequest('POST', '/api/webconsole'))->withParsedBody([
                'cmd' => 'cd ..',
                'cwd' => 'child'
            ]);
            $response = (new \ReflectionMethod(WebConsoleFacade::class, 'performCommand'))->invoke($facade, $request);
            $this->assertSame(realpath($child), getcwd());
            $this->assertSame('', $response->getHeaderLine('X-CWD'));
        } finally {
            chdir($original);
            rmdir($child);
            rmdir($root);
        }
    }
}