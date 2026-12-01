<?php

namespace exface\Core\Tests\PHPUnit\Unit\Actions;

use exface\Core\Actions\UxonValidate;
use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Log\Logger;
use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\Selectors\AppSelector;
use exface\Core\CommonLogic\Tasks\GenericTask;
use exface\Core\CommonLogic\Tasks\ResultJSON;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Actions\ActionRuntimeError;
use exface\Core\Exceptions\UxonSyntaxError;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Log\LogEntryInterface;
use exface\Core\Interfaces\Log\LogHandlerInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers the node-independent result returned when automatic UXON validation fails.
 */
class UxonValidateErrorTest extends TestCase
{
    /**
     * The diagnostic references the logged exception without exposing technical details outside debug mode.
     */
    public function testMalformedUxonReturnsLoggedGlobalDiagnostic() : void
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'uxon-validate-error-test',
            UxonValidate::CFG_AUTOMATIC_UXON_VALIDATION => true,
        ]);
        $logger = new Logger();
        $handler = new class implements LogHandlerInterface {
            public array $entries = [];

            /**
             * {@inheritDoc}
             * @see LogHandlerInterface::handle()
             */
            public function handle(LogEntryInterface $entry) : void
            {
                $this->entries[] = $entry;
            }
        };
        $logger->appendHandler($handler);
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);

        $action = new class(new App(new AppSelector($workbench, 'exface.Core'))) extends UxonValidate {
            /**
             * {@inheritDoc}
             * @see UxonValidate::perform()
             */
            public function perform(TaskInterface $task, DataTransactionInterface $transaction) : ResultInterface
            {
                return parent::perform($task, $transaction);
            }
        };
        $task = new GenericTask($workbench);
        $task->setParameter('uxon', '{ invalid');
        $result = $action->perform($task, new DataTransaction(new DataManager($workbench)));

        self::assertInstanceOf(ResultJSON::class, $result);
        self::assertCount(1, $handler->entries);
        $exception = $handler->entries[0]->getException();
        self::assertInstanceOf(ActionRuntimeError::class, $exception);
        self::assertInstanceOf(UxonSyntaxError::class, $exception->getPrevious());
        self::assertSame(
            [['path' => null, 'logid' => $exception->getId()]],
            json_decode($result->getContent(), true, 512, JSON_THROW_ON_ERROR)
        );
    }
}
