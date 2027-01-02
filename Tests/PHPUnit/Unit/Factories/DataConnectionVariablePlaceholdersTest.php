<?php
namespace exface\Core\Tests\PHPUnit\Unit\Factories;

use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\LocalFileConnector;
use exface\Core\Exceptions\TemplateRenderer\TemplateRendererRuntimeError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use exface\Core\Templates\Placeholders\EnvironmentVariablePlaceholders;
use exface\Core\Templates\Placeholders\SystemVariablePlaceholders;
use PHPUnit\Framework\TestCase;

/**
 * Covers JSON-safe connection variable substitution without a persisted metamodel.
 */
class DataConnectionVariablePlaceholdersTest extends TestCase
{
    private const VARIABLE = 'EXFACE_TEST_CONNECTION_MULTILINE_VALUE';

    private array $server;

    private string|false $environmentValue;

    /**
     * {@inheritDoc}
     * @see \PHPUnit\Framework\TestCase::setUp()
     */
    protected function setUp() : void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->environmentValue = getenv(self::VARIABLE);
    }

    /**
     * {@inheritDoc}
     * @see \PHPUnit\Framework\TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        $_SERVER = $this->server;
        putenv($this->environmentValue === false
            ? self::VARIABLE
            : self::VARIABLE . '=' . $this->environmentValue);
        parent::tearDown();
    }

    /**
     * Server values must survive serialization and reach the connector unchanged.
     *
     * @return void
     */
    public function testImportsSystemValuesWithoutChangingTheirContents() : void
    {
        foreach ($this->values() as $value) {
            $_SERVER[self::VARIABLE] = $value;
            $connection = $this->createConnection('[#~system:' . self::VARIABLE . '#]');

            $this->assertSame($value, $connection->getName());
            $this->assertSame($value, $connection->exportUxonObject()->getProperty('name'));
        }
    }

    /**
     * Environment values must survive serialization and reach the connector unchanged.
     *
     * @return void
     */
    public function testImportsEnvironmentValuesWithoutChangingTheirContents() : void
    {
        foreach ($this->values() as $value) {
            putenv(self::VARIABLE . '=' . $value);
            $connection = $this->createConnection('[#~env:' . self::VARIABLE . '#]');

            $this->assertSame($value, $connection->getName());
            $this->assertSame($value, $connection->exportUxonObject()->getProperty('name'));
        }
    }

    /**
     * Escaping must preserve surrounding text and unresolved connector placeholders.
     *
     * @return void
     */
    public function testPreservesEmbeddedAndUnrelatedPlaceholders() : void
    {
        $value = "first\r\n\"second\"\\third";
        $_SERVER[self::VARIABLE] = $value;
        putenv(self::VARIABLE . '=' . $value);

        $connection = $this->createConnection(
            'before [#~system:' . self::VARIABLE . '#] / [#~env:' . self::VARIABLE . '#] [#~other:value#] after'
        );

        $this->assertSame('before ' . $value . ' / ' . $value . ' [#~other:value#] after', $connection->getName());
    }

    /**
     * Resolvers used outside JSON must continue returning raw text by default.
     *
     * @return void
     */
    public function testPlainTextResolversDoNotEscapeValues() : void
    {
        $value = "first\n\"second\"\\third\t";
        $_SERVER[self::VARIABLE] = $value;
        putenv(self::VARIABLE . '=' . $value);

        $this->assertSame(
            ['~system:' . self::VARIABLE => $value],
            (new SystemVariablePlaceholders())->resolve(['~system:' . self::VARIABLE])
        );
        $this->assertSame(
            ['~env:' . self::VARIABLE => $value],
            (new EnvironmentVariablePlaceholders())->resolve(['~env:' . self::VARIABLE])
        );
    }

    /**
     * Missing server variables must still surface an explicit rendering error.
     *
     * @return void
     */
    public function testMissingSystemVariableStillRaisesError() : void
    {
        unset($_SERVER[self::VARIABLE]);
        $this->expectException(TemplateRendererRuntimeError::class);
        $this->expectExceptionMessage('Could not find server variable "' . self::VARIABLE . '"');
        $this->createConnection('[#~system:' . self::VARIABLE . '#]');
    }

    /**
     * Missing environment variables must still surface an explicit rendering error.
     *
     * @return void
     */
    public function testMissingEnvironmentVariableStillRaisesError() : void
    {
        putenv(self::VARIABLE);
        $this->expectException(TemplateRendererRuntimeError::class);
        $this->expectExceptionMessage('Could not find environment variable "' . self::VARIABLE . '"');
        $this->createConnection('[#~env:' . self::VARIABLE . '#]');
    }

    /**
     * Provides ordinary, empty and JSON-sensitive values, including a multiline formula.
     *
     * @return string[]
     */
    private function values() : array
    {
        return [
            'ordinary-value',
            '',
            '0',
            "=If(\n\tmodel == \"example-model\",\r\n\tinput_tokens * 0.01,\r\t0\n)",
            "literal\\n and C:\\temp\\formula with \"quotes\"\tand\nline breaks"
        ];
    }

    /**
     * Exercises the shared connection importer using a real, unstarted Workbench.
     *
     * @param string $name
     * @return DataConnectionInterface
     */
    private function createConnection(string $name) : DataConnectionInterface
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'connection-variable-placeholders-unit-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);

        return DataConnectionFactory::create(
            new DataConnectorSelector($workbench, LocalFileConnector::class),
            new UxonObject(['name' => $name])
        );
    }
}
