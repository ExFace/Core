<?php
namespace exface\Core\Tests\PHPUnit\Unit\Exceptions;

use exface\Core\CommonLogic\Log\Logger;
use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\MessageFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use exface\Core\Widgets\DebugMessage;
use PHPUnit\Framework\TestCase;

/**
 * Covers literal exception text in diagnostic headings without loading a persisted metamodel.
 */
class ExceptionDiagnosticEscapingTest extends TestCase
{
    /**
     * Removes temporary metamodel fixtures from the shared factory cache.
     *
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
        parent::tearDown();
    }

    /**
     * Unaliased exceptions display HTML and Markdown input without interpreting it.
     *
     * @return void
     */
    public function testUnaliasedMessageIsLiteral() : void
    {
        $message = '<img src=x onerror=alert(1)> [open](javascript:alert(1))';
        $debug = $this->createDebugMessage();
        $exception = $this->getMockBuilder(RuntimeException::class)
            ->setConstructorArgs([$message])
            ->onlyMethods(['getDefaultAlias'])
            ->getMock();
        $exception->method('getDefaultAlias')->willReturn(null);
        $exception->createDebugWidget($debug);

        $html = MarkdownDataType::convertMarkdownToHtml($debug->findChildById('error_tab')->getWidget(0)->getValue());
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('[open](javascript:alert(1))', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<a ', $html);
    }

    /**
     * Message-model titles remain literal while the generated log link and trusted description keep working.
     *
     * @return void
     */
    public function testAliasedMessageAndTitleAreLiteral() : void
    {
        $debug = $this->createDebugMessage();
        $message = "Invalid <svg onload=alert(1)>\n\n[open](javascript:alert(1))";
        $exception = new RuntimeException($message, '6VCYFND');
        $model = MessageFactory::createError($debug->getWorkbench(), '<img src=x onerror=alert(1)>', '', '**Description**');
        (new \ReflectionProperty(RuntimeException::class, 'messageModel'))->setValue($exception, $model);
        $exception->createDebugWidget($debug);

        $tab = $debug->findChildById('error_tab');
        $html = MarkdownDataType::convertMarkdownToHtml($tab->getWidget(0)->getValue());
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('&lt;svg onload=alert(1)&gt;', $html);
        self::assertStringContainsString('[open](javascript:alert(1))', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<svg', $html);
        self::assertStringContainsString('operation=showLogId', $html);
        self::assertStringContainsString('<strong>Description</strong>', MarkdownDataType::convertMarkdownToHtml($tab->getWidget(1)->getValue()));
    }

    /**
     * Rendering failures do not reintroduce raw exception input in the simplified diagnostic.
     *
     * @return void
     */
    public function testFallbackMessageIsLiteral() : void
    {
        $debug = $this->createDebugMessage();
        $exception = $this->getMockBuilder(RuntimeException::class)
            ->setConstructorArgs(['<img src=x onerror=alert(1)>', '6VCYFND'])
            ->onlyMethods(['getMessageModel'])
            ->getMock();
        $exception->method('getMessageModel')->willThrowException(new \RuntimeException('Model unavailable'));
        $exception->createDebugWidget($debug);

        $html = MarkdownDataType::convertMarkdownToHtml($debug->findChildById('error_tab')->getWidget(0)->getValue());
        self::assertStringContainsString('Failed to render error properly', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    /**
     * Uses real widgets and Workbench, omitting unrelated context collection and stack trace generation.
     *
     * @return DebugMessage
     */
    private function createDebugMessage() : DebugMessage
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'exception-diagnostic-escaping-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        (new \ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, new Logger());
        (new \ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, new Model($workbench));
        $app = $workbench->getCoreApp();
        (new \ReflectionProperty(App::class, 'translator'))->setValue($app, $app->getTranslator('en_US'));
        $debug = new DebugMessage(UiPageFactory::createEmpty($workbench));
        $object = MetaObjectFactory::createTemporary(
            $workbench,
            'Diagnostic fixture',
            '',
            DummyQueryBuilder::class,
            DataConnectionFactory::createFromPrototype($workbench, TransparentConnector::class)
        );
        MetaObjectFactory::addAttributeTemporary($object, 'DESCRIPTION', 'Description', '');
        $debug->setMetaObject($object);
        $debug->addTab($debug->createTab()->setId('stacktrace_tab'));
        $debug->addTab($debug->createTab()->setId('context_tab'));
        return $debug;
    }
}
