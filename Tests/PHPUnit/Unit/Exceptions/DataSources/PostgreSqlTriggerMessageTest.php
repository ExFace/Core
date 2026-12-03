<?php
namespace exface\Core\Tests\PHPUnit\Unit\Exceptions\DataSources;

use exface\Core\DataConnectors\PostgreSqlConnector;
use exface\Core\Exceptions\DataSources\DataQueryConstraintError;
use exface\Core\Exceptions\DataSources\DataQueryFailedError;
use exface\Core\Exceptions\DataSources\PostgreSqlError;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Interfaces\DataSources\DataQueryInterface;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Model\MessageInterface;
use exface\Core\Interfaces\Model\ModelInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PostgreSqlTriggerMessageTest extends TestCase
{
    /**
     * The message and code survive the normal constraint-error wrapper.
     */
    public function testConstraintMessageAndParameters() : void
    {
        [$workbench, $connector] = $this->environment();
        $error = $this->postgresError($connector, [
            'SQLSTATE' => '23514',
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"Runway","serviceCategory":"Air"}}}'
        ]);
        $wrapper = new DataQueryConstraintError($this->createStub(DataQueryInterface::class), $connector, 'technical error', null, $error);
        $wrapper->setUseExceptionMessageAsTitle(true);

        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $wrapper->getAlias());
        $message = $wrapper->getMessageModel($workbench);
        self::assertSame('Runway: Air', $message->getTitle());
        self::assertSame('Hint Runway', $message->getHint());
        self::assertSame('Details Air', $message->getDescription());
        self::assertSame('technical error', $wrapper->getMessage());
        $outer = new RuntimeException('outer error', null, $wrapper);
        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $outer->getAlias());
        self::assertSame('Runway: Air', $outer->getMessageModel($workbench)->getTitle());
    }

    /**
     * A primary-message payload also works for the default P0001 error path.
     */
    public function testPrimaryMessageAndNonConstraintWrapper() : void
    {
        [$workbench, $connector] = $this->environment();
        $error = $this->postgresError($connector, [
            'SQLSTATE' => 'P0001',
            'MESSAGE_PRIMARY' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"P","serviceCategory":"S"}}}'
        ]);
        $wrapper = new DataQueryFailedError($this->createStub(DataQueryInterface::class), 'technical error', null, $error);
        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $wrapper->getAlias());
        self::assertSame('P: S', $wrapper->getMessageModel($workbench)->getTitle());
    }

    /**
     * The Ajax response exposes the code and escapes substituted values.
     */
    public function testAjaxErrorResponse() : void
    {
        [$workbench, $connector] = $this->environment();
        $error = $this->postgresError($connector, [
            'SQLSTATE' => '23514',
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"<P>","serviceCategory":"S"}}}'
        ]);
        $wrapper = new DataQueryConstraintError($this->createStub(DataQueryInterface::class), $connector, 'technical error', null, $error);
        $wrapper->setUseExceptionMessageAsTitle(true);
        $facade = $this->getMockBuilder(AbstractAjaxFacade::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getWorkbench', 'isShowingErrorDetails', 'buildResponseData', 'getPageTemplateFilePathDefault'])
            ->getMock();
        $facade->expects(self::once())->method('getWorkbench')->willReturn($workbench);
        $facade->expects(self::once())->method('isShowingErrorDetails')->willReturn(false);
        $response = $facade->buildResponseDataError($wrapper);

        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $response['error']['code']);
        self::assertSame('&lt;P&gt;: S', $response['error']['title']);
        self::assertSame('Hint &lt;P&gt;', $response['error']['hint']);
        self::assertSame('Details S', $response['error']['description']);
        self::assertArrayNotHasKey('message', $response['error']);
    }

    /**
     * Invalid or unresolved payloads must not replace the original error.
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadFallsBack(string $detail) : void
    {
        [$workbench, $connector, $logger] = $this->environment(true);
        $logger->expects(self::atLeastOnce())->method('warning');
        $error = $this->postgresError($connector, ['MESSAGE_DETAIL' => $detail]);
        $wrapper = new DataQueryConstraintError($this->createStub(DataQueryInterface::class), $connector, 'technical error', null, $error);
        $wrapper->setUseExceptionMessageAsTitle(true);
        self::assertSame('8557PH7', $wrapper->getAlias());
        self::assertSame('technical error', $wrapper->getMessageModel($workbench)->getTitle());
        self::assertSame('technical error', $wrapper->getMessage());
    }

    /**
     * Invalid payload examples.
     */
    public static function invalidPayloads() : array
    {
        return [
            ['{'],
            ['{"exface":{"message_code":"BAD_CODE"}}'],
            ['{"exface":{"message_code":"UNKNOWN"}}'],
            ['{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":[]}}'],
            ['{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":123}}}'],
        ];
    }

    /**
     * Missing placeholders are logged and leave the original error intact.
     */
    public function testMissingParameterFallsBack() : void
    {
        [$workbench, $connector, $logger] = $this->environment(true);
        $logger->expects(self::once())->method('logException');
        $error = $this->postgresError($connector, [
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"P"}}}'
        ]);
        self::assertNull($error->getTriggerMessageModel($workbench));
        self::assertSame('6T2T2UI', $error->getAlias());
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
    }

    /**
     * A failing model loader is logged without replacing the PostgreSQL error.
     */
    public function testMessageLoadingFailureFallsBack() : void
    {
        [$workbench, $connector, $logger] = $this->environment(true, true);
        $logger->expects(self::once())->method('logException');
        $error = $this->postgresError($connector, [
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY"}}'
        ]);
        self::assertNull($error->getTriggerMessageModel($workbench));
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
        self::assertSame('technical error', $error->getMessage());
    }

    /**
     * Ordinary PostgreSQL diagnostics continue through the existing path.
     */
    public function testOrdinaryErrorIsUnchanged() : void
    {
        [$workbench, $connector, $logger] = $this->environment(true);
        $logger->expects(self::never())->method('warning');
        $error = $this->postgresError($connector, ['MESSAGE_DETAIL' => 'Key (id)=(1) already exists.']);
        self::assertNull($error->getTriggerMessageModel($workbench));
        self::assertSame('6T2T2UI', $error->getAlias());
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
    }

    /**
     * PostgreSQL unique errors may omit DETAIL, including errors raised by a trigger.
     */
    public function testUniqueErrorWithoutDetail() : void
    {
        [, $connector] = $this->environment();
        $error = $this->postgresError($connector, ['SQLSTATE' => '23505']);
        self::assertSame([], $error->getAffectedColumnValues());
        self::assertNull($error->getAffectedTableName());
    }

    /**
     * Construct a workbench with deterministic message-model data.
     */
    private function environment(bool $expectLogging = false, bool $failLoading = false) : array
    {
        $loader = $this->createStub(ModelLoaderInterface::class);
        $loader->method('loadMessageData')->willReturnCallback(function (MessageInterface $message) use ($failLoading) : MessageInterface {
            if ($message->getCode() === 'DUPLICATE-SERVICE-CATEGORY') {
                if ($failLoading) {
                    throw new \RuntimeException('Model unavailable');
                }
                $message->setTitle('[#participant#]: [#serviceCategory#]')
                    ->setHint('Hint [#participant#]')
                    ->setDescription('Details [#serviceCategory#]');
            } elseif ($message->getCode() === '6T2T2UI') {
                $message->setTitle('SQL query failed');
            }
            return $message;
        });
        $model = $this->createStub(ModelInterface::class);
        $model->method('getModelLoader')->willReturn($loader);
        $logger = $expectLogging ? $this->createMock(LoggerInterface::class) : $this->createStub(LoggerInterface::class);
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('model')->willReturn($model);
        $workbench->method('getLogger')->willReturn($logger);
        $connector = $this->createStub(PostgreSqlConnector::class);
        $connector->method('getWorkbench')->willReturn($workbench);
        return [$workbench, $connector, $logger];
    }

    /**
     * Supply diagnostics without requiring a running PostgreSQL server.
     */
    private function postgresError(PostgreSqlConnector $connector, array $details) : PostgreSqlError
    {
        $error = new PostgreSqlError($connector, 'technical error', '6T2T2UI');
        $property = new \ReflectionProperty(PostgreSqlError::class, 'details');
        $property->setValue($error, $details);
        return $error;
    }
}
