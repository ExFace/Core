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
use exface\Core\Interfaces\AppInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Model\MessageInterface;
use exface\Core\Interfaces\Model\ModelInterface;
use exface\Core\Interfaces\TranslationInterface;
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
        $loadCount = 0;
        [$workbench, $connector] = $this->environment(false, false, function (MessageInterface $message) use (&$loadCount) : void {
            if ($message->getCode() === 'DUPLICATE-SERVICE-CATEGORY') {
                $loadCount++;
            }
        });
        $error = $this->postgresError($connector, [
            'SQLSTATE' => '23514',
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"Runway","serviceCategory":"Air"}}}'
        ], $this->metaObject($workbench));
        $wrapper = $this->wrapQueryError($connector, $error);

        self::assertTrue($error->hasTriggerMessage());
        self::assertTrue($error->hasTriggerMessage());
        self::assertSame(1, $loadCount);
        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $wrapper->getAlias());
        $message = $wrapper->getMessageModel($workbench);
        self::assertSame($error->getMessageModel($workbench), $message);
        self::assertSame('Runway: Air', $message->getTitle());
        self::assertSame('Hint Runway', $message->getHint());
        self::assertSame('Details Air', $message->getDescription());
        self::assertSame('Constraint violation', $wrapper->getMessage());
        self::assertSame('technical error', $error->getMessage());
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
        $wrapper = $this->wrapQueryError($connector, $error);
        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $wrapper->getAlias());
        self::assertSame('P: S', $wrapper->getMessageModel($workbench)->getTitle());
        self::assertSame($error->getMessageModel($workbench), $wrapper->getMessageModel($workbench));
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
        ], $this->metaObject($workbench));
        $wrapper = $this->wrapQueryError($connector, $error);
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
        $error = $this->postgresError($connector, ['SQLSTATE' => '23514', 'MESSAGE_DETAIL' => $detail], $this->metaObject($workbench));
        $wrapper = $this->wrapQueryError($connector, $error);
        self::assertSame('8557PH7', $wrapper->getAlias());
        self::assertSame('Constraint violation', $wrapper->getMessageModel($workbench)->getTitle());
        self::assertSame('Constraint violation', $wrapper->getMessage());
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
        self::assertFalse($error->hasTriggerMessage());
        self::assertSame('6T2T2UI', $error->getAlias());
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
    }

    /**
     * Missing placeholders in non-title fields are logged and use the standard error.
     */
    #[DataProvider('missingSecondaryFieldPlaceholders')]
    public function testMissingSecondaryFieldPlaceholderFallsBack(string $messageCode) : void
    {
        [$workbench, $connector, $logger] = $this->environment(true);
        $logger->expects(self::once())->method('logException');
        $error = $this->postgresError($connector, [
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"' . $messageCode . '","parameters":{}}}'
        ]);

        self::assertFalse($error->hasTriggerMessage());
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
    }

    /**
     * Message codes whose title is valid but a secondary field cannot render.
     */
    public static function missingSecondaryFieldPlaceholders() : array
    {
        return [
            ['HINT-ONLY-TEST'],
            ['DESCRIPTION-ONLY-TEST'],
        ];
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
        self::assertFalse($error->hasTriggerMessage());
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
        self::assertSame('technical error', $error->getMessage());
    }

    /**
     * A failed message load while wrapping leaves the normal constraint error intact.
     */
    public function testConstraintMessageLoadingFailureFallsBack() : void
    {
        [$workbench, $connector, $logger] = $this->environment(true, true);
        $logger->expects(self::once())->method('logException');
        $error = $this->postgresError($connector, [
            'SQLSTATE' => '23514',
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{}}}'
        ], $this->metaObject($workbench));
        $wrapper = $this->wrapQueryError($connector, $error);

        self::assertSame('8557PH7', $wrapper->getAlias());
        self::assertSame('Constraint violation', $wrapper->getMessageModel($workbench)->getTitle());
        self::assertSame($error, $wrapper->getPrevious());
    }

    /**
     * Non-constraint errors also resolve trigger messages when wrapped.
     */
    public function testNonConstraintMessageLoadingFailureFallsBack() : void
    {
        $available = false;
        [$workbench, $connector, $logger] = $this->environment(true, false, function (MessageInterface $message) use (&$available) : void {
            if ($message->getCode() === 'DUPLICATE-SERVICE-CATEGORY' && ! $available) {
                throw new \RuntimeException('Model unavailable');
            }
        });
        $logger->expects(self::once())->method('logException');
        $error = $this->postgresError($connector, [
            'SQLSTATE' => 'P0001',
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"P","serviceCategory":"S"}}}'
        ]);
        $wrapper = $this->wrapQueryError($connector, $error);
        $available = true;

        self::assertSame($error, $wrapper->getPrevious());
        self::assertSame('6T2T2UI', $wrapper->getAlias());
        self::assertSame('SQL query failed', $wrapper->getMessageModel($workbench)->getTitle());
    }

    /**
     * Ordinary PostgreSQL diagnostics continue through the existing path.
     */
    public function testOrdinaryErrorIsUnchanged() : void
    {
        [$workbench, $connector, $logger] = $this->environment(true);
        $logger->expects(self::never())->method('warning');
        $error = $this->postgresError($connector, ['MESSAGE_DETAIL' => 'Key (id)=(1) already exists.']);
        self::assertFalse($error->hasTriggerMessage());
        self::assertSame('6T2T2UI', $error->getAlias());
        self::assertSame('SQL query failed', $error->getMessageModel($workbench)->getTitle());
    }

    /**
     * An ordinary constraint keeps its generated message and default alias.
     */
    public function testOrdinaryConstraintIsUnchanged() : void
    {
        [$workbench, $connector] = $this->environment();
        $error = $this->postgresError($connector, [
            'SQLSTATE' => '23514',
            'MESSAGE_DETAIL' => 'A check constraint was violated.'
        ], $this->metaObject($workbench));
        $wrapper = $this->wrapQueryError($connector, $error);

        self::assertSame('8557PH7', $wrapper->getAlias());
        self::assertSame('Constraint violation', $wrapper->getMessageModel($workbench)->getTitle());
        self::assertSame($error, $wrapper->getPrevious());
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
     * Constraint subclasses inherit the same connector-configured trigger message.
     */
    #[DataProvider('constraintSqlStates')]
    public function testConstraintSubclassesUseTriggerMessage(string $sqlState) : void
    {
        [$workbench, $connector] = $this->environment();
        $error = $this->postgresError($connector, [
            'SQLSTATE' => $sqlState,
            'MESSAGE_DETAIL' => '{"exface":{"message_code":"DUPLICATE-SERVICE-CATEGORY","parameters":{"participant":"P","serviceCategory":"S"}}}'
        ], $this->metaObject($workbench));
        $wrapper = $this->wrapQueryError($connector, $error);

        self::assertInstanceOf(DataQueryConstraintError::class, $wrapper);
        self::assertSame($error, $wrapper->getPrevious());
        self::assertSame('DUPLICATE-SERVICE-CATEGORY', $wrapper->getAlias());
        self::assertSame('P: S', $wrapper->getMessageModel($workbench)->getTitle());
    }

    /**
     * PostgreSQL constraint violation types.
     */
    public static function constraintSqlStates() : array
    {
        return [['23505'], ['23503'], ['23502'], ['23514']];
    }

    /**
     * Construct a workbench with deterministic message-model data.
     */
    private function environment(bool $expectLogging = false, bool $failLoading = false, ?callable $onLoad = null) : array
    {
        $loader = $this->createStub(ModelLoaderInterface::class);
        $loader->method('loadMessageData')->willReturnCallback(function (MessageInterface $message) use ($failLoading, $onLoad) : MessageInterface {
            if ($onLoad !== null) {
                $onLoad($message);
            }
            if ($message->getCode() === 'DUPLICATE-SERVICE-CATEGORY') {
                if ($failLoading) {
                    throw new \RuntimeException('Model unavailable');
                }
                $message->setTitle('[#participant#]: [#serviceCategory#]')
                    ->setHint('Hint [#participant#]')
                    ->setDescription('Details [#serviceCategory#]');
            } elseif ($message->getCode() === '6T2T2UI') {
                $message->setTitle('SQL query failed');
            } elseif ($message->getCode() === 'HINT-ONLY-TEST') {
                $message->setTitle('Valid title')->setHint('[#missing#]');
            } elseif ($message->getCode() === 'DESCRIPTION-ONLY-TEST') {
                $message->setTitle('Valid title')->setDescription('[#missing#]');
            }
            return $message;
        });
        $model = $this->createStub(ModelInterface::class);
        $model->method('getModelLoader')->willReturn($loader);
        $logger = $expectLogging ? $this->createMock(LoggerInterface::class) : $this->createStub(LoggerInterface::class);
        $workbench = $this->createStub(WorkbenchInterface::class);
        $workbench->method('model')->willReturn($model);
        $workbench->method('getLogger')->willReturn($logger);
        $translator = $this->createStub(TranslationInterface::class);
        $translator->method('translate')->willReturn('Constraint violation');
        $app = $this->createStub(AppInterface::class);
        $app->method('getTranslator')->willReturn($translator);
        $workbench->method('getCoreApp')->willReturn($app);
        $connector = $this->createStub(PostgreSqlConnector::class);
        $connector->method('getWorkbench')->willReturn($workbench);
        return [$workbench, $connector, $logger];
    }

    /**
     * Provide a known affected object for constraint-message generation.
     */
    private function metaObject(WorkbenchInterface $workbench) : MetaObjectInterface
    {
        $object = $this->createStub(MetaObjectInterface::class);
        $object->method('getWorkbench')->willReturn($workbench);
        $object->method('getName')->willReturn('Test object');
        return $object;
    }

    /**
     * Supply diagnostics without requiring a running PostgreSQL server.
     */
    private function postgresError(PostgreSqlConnector $connector, array $details, ?MetaObjectInterface $object = null) : PostgreSqlError
    {
        $error = new PostgreSqlError($connector, 'technical error', '6T2T2UI');
        $property = new \ReflectionProperty(PostgreSqlError::class, 'details');
        $property->setValue($error, $details);
        if ($object !== null) {
            $property = new \ReflectionProperty(PostgreSqlError::class, 'obj');
            $property->setValue($error, $object);
        }
        return $error;
    }

    /**
     * Exercise the connector's wrapper selection without a PostgreSQL server.
     */
    private function wrapQueryError(PostgreSqlConnector $connector, PostgreSqlError $error) : DataQueryFailedError
    {
        $method = new \ReflectionMethod(PostgreSqlConnector::class, 'wrapQueryError');
        return $method->invoke($connector, $this->createStub(DataQueryInterface::class), $error);
    }
}
