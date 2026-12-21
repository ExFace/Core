<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Model;

use exface\Core\CommonLogic\Model\Message;
use exface\Core\Exceptions\TemplateRenderer\TemplateRendererRuntimeError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\Core\Interfaces\Model\MessageInterface;
use exface\Core\Interfaces\Model\ModelInterface;
use exface\Core\Interfaces\TemplateRenderers\PlaceholderResolverInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Templates\BracketHashStringTemplateRenderer;
use exface\Core\Templates\Placeholders\ArrayPlaceholders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MessageTest extends TestCase
{
    /**
     * An injected renderer resolves placeholders in all translated message fields.
     */
    public function testInjectedRenderer() : void
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $message = new Message($workbench, 'TEST');
        $message->setTitle('Hello [#name#]')->setHint('Hint [#name#]')->setDescription('Details [#name#]');
        $renderer = new BracketHashStringTemplateRenderer($workbench);
        $renderer->addPlaceholder(new ArrayPlaceholders(['name' => 'Alex']));

        self::assertSame($message, $message->setTemplateRenderer($renderer));
        self::assertSame('Hello Alex', $message->getTitle());
        self::assertSame('Hint Alex', $message->getHint());
        self::assertSame('Details Alex', $message->getDescription());
    }

    /**
     * A renderer provided by an inner exception is retained through the error chain.
     */
    public function testExceptionRendererSurvivesWrapping() : void
    {
        $loader = $this->createStub(ModelLoaderInterface::class);
        $loader->method('loadMessageData')->willReturnCallback(
            fn (MessageInterface $message) : MessageInterface => $message->setTitle('Hello [#name#]')
        );
        $model = $this->createStub(ModelInterface::class);
        $model->method('getModelLoader')->willReturn($loader);
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('model')->willReturn($model);
        $error = new class('technical', 'TEST') extends RuntimeException {
            protected function getMessageTemplateRenderer(WorkbenchInterface $workbench) : ?BracketHashStringTemplateRenderer
            {
                $renderer = new BracketHashStringTemplateRenderer($workbench);
                $renderer->addPlaceholder(new ArrayPlaceholders(['name' => 'Alex']));
                return $renderer;
            }
        };
        $wrapper = new class('outer', null, $error) extends RuntimeException {
            protected function getMessageTemplateRenderer(WorkbenchInterface $workbench) : ?BracketHashStringTemplateRenderer
            {
                $renderer = new BracketHashStringTemplateRenderer($workbench);
                $renderer->addPlaceholder(new ArrayPlaceholders(['name' => 'Outer']));
                return $renderer;
            }
        };

        self::assertSame($error->getMessageModel($workbench), $wrapper->getMessageModel($workbench));
        self::assertSame('Hello Alex', $wrapper->getMessageModel($workbench)->getTitle());
    }

    /**
     * Errors from an injected renderer retain their original context.
     */
    public function testInjectedRendererFailureIsNotReplaced() : void
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $message = new Message($workbench, 'TEST');
        $message->setTitle('[#missing#]')->setTemplateRenderer(new BracketHashStringTemplateRenderer($workbench));

        $this->expectException(TemplateRendererRuntimeError::class);
        $message->getTitle();
    }

    /**
     * Runtime values render all fields without changing the model templates.
     */
    public function testLazyLoadingAndReplacingValues() : void
    {
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::once())->method('loadMessageData')->willReturnCallback(
            function (MessageInterface $message) : MessageInterface {
                return $message->setTitle('Hello [#name#]')
                    ->setHint('Hint [#name#]')
                    ->setDescription('Details [#name#]');
            }
        );
        $model = $this->createStub(ModelInterface::class);
        $model->method('getModelLoader')->willReturn($loader);
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('model')->willReturn($model);
        $message = new Message($workbench, 'TEST');

        self::assertSame('Hello [#name#]', $message->getTitle());
        self::assertSame('Hint [#name#]', $message->getHint());
        self::assertSame('Details [#name#]', $message->getDescription());

        $renderer = new BracketHashStringTemplateRenderer($workbench);
        $renderer->addPlaceholder(new ArrayPlaceholders(['name' => '[#other#]', 'other' => 'unused']));
        self::assertSame($message, $message->setTemplateRenderer($renderer));
        self::assertNotInstanceOf(PlaceholderResolverInterface::class, $message);
        self::assertSame('Hello [#other#]', $message->getTitle());
        self::assertSame('Hello [#other#]', $message->getTitle());
        self::assertSame('Hint [#other#]', $message->getHint());
        self::assertSame('Details [#other#]', $message->getDescription());

        $renderer = new BracketHashStringTemplateRenderer($workbench);
        $renderer->addPlaceholder(new ArrayPlaceholders(['name' => 'New']));
        $message->setTemplateRenderer($renderer);
        self::assertSame('Hello New', $message->getTitle());
        self::assertSame('Hint New', $message->getHint());
        self::assertSame('Details New', $message->getDescription());
    }

    /**
     * Optional fields and texts without placeholders remain unchanged.
     */
    public function testOptionalFieldsAndPlainText() : void
    {
        $loader = $this->createMock(ModelLoaderInterface::class);
        $loader->expects(self::once())->method('loadMessageData')->willReturnCallback(
            fn (MessageInterface $message) : MessageInterface => $message->setTitle('Plain')
        );
        $model = $this->createStub(ModelInterface::class);
        $model->method('getModelLoader')->willReturn($loader);
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('model')->willReturn($model);
        $message = new Message($workbench, 'TEST');
        self::assertSame('Plain', $message->getTitle());
        self::assertNull($message->getHint());
        self::assertNull($message->getDescription());
    }

    /**
     * Without a renderer, placeholder templates remain unchanged in every text field.
     */
    #[DataProvider('textFields')]
    public function testTextWithoutRendererRemainsUnchanged(string $setter, string $getter) : void
    {
        $workbench = $this->createStub(WorkbenchInterface::class);
        $message = new Message($workbench, 'TEST');
        $message->$setter('[#missing#]');
        self::assertSame('[#missing#]', $message->$getter());
        $renderer = new BracketHashStringTemplateRenderer($workbench);
        $renderer->addPlaceholder(new ArrayPlaceholders(['missing' => 'resolved']));
        $message->setTemplateRenderer($renderer);
        self::assertSame('resolved', $message->$getter());
    }

    /**
     * Message text field getter and setter pairs.
     */
    public static function textFields() : array
    {
        return [
            ['setTitle', 'getTitle'],
            ['setHint', 'getHint'],
            ['setDescription', 'getDescription'],
        ];
    }
}
