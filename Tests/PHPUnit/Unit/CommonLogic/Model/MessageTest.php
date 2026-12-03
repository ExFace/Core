<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Model;

use exface\Core\CommonLogic\Model\Message;
use exface\Core\Exceptions\TemplateRenderer\PlaceholderNotFoundError;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\Core\Interfaces\Model\MessageInterface;
use exface\Core\Interfaces\Model\ModelInterface;
use exface\Core\Interfaces\TemplateRenderers\PlaceholderResolverInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MessageTest extends TestCase
{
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

        self::assertSame($message, $message->setPlaceholders(['name' => '[#other#]', 'other' => 'unused']));
        self::assertNotInstanceOf(PlaceholderResolverInterface::class, $message);
        self::assertSame('Hello [#other#]', $message->getTitle());
        self::assertSame('Hello [#other#]', $message->getTitle());
        self::assertSame('Hint [#other#]', $message->getHint());
        self::assertSame('Details [#other#]', $message->getDescription());

        $message->setPlaceholders(['name' => 'New']);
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
     * Missing values retain the string renderer's strict failure behavior.
     */
    public function testMissingValueThrows() : void
    {
        $message = new Message($this->createStub(WorkbenchInterface::class), 'TEST');
        $message->setTitle('[#name#]')->setPlaceholders(['name' => 'value']);
        $message->setPlaceholders(['other' => 'unused']);
        $this->expectException(PlaceholderNotFoundError::class);
        $message->getTitle();
    }

    /**
     * Missing placeholders in every text field use the strict replacement path.
     */
    #[DataProvider('textFields')]
    public function testMissingValuesInTextFields(string $setter, string $getter) : void
    {
        $message = new Message($this->createStub(WorkbenchInterface::class), 'TEST');
        $message->$setter('[#missing#]');
        $this->expectException(PlaceholderNotFoundError::class);
        $message->$getter();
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
