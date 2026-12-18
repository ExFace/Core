<?php
namespace exface\Core\Tests\PHPUnit\Unit\Widgets;

use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Exceptions\UxonParserError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use exface\Core\Widgets\Data;
use exface\Core\Widgets\DataSpreadSheet;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Checks the configuration of `lazy_loading_merges_user_data` and `lazy_row_matching_attribute_aliases`.
 * 
 * Uses a temporary meta object, so no persisted model is required.
 */
class DataSpreadSheetLazyMergeTest extends TestCase
{
    private Workbench $workbench;
    private string $objectAlias;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'spreadsheet-lazy-merge-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($this->workbench, 'Lazy merge fixture', '', DummyQueryBuilder::class, $connection);
        foreach (['ID', 'REPORT', 'TASK', 'COMMENT'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($object, $alias, $alias, $alias);
        }
        $object->setUidAttributeAlias('ID');
        $this->objectAlias = $object->getAliasWithNamespace();
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Creates a spreadsheet with the given additional UXON properties.
     * 
     * @param array $properties
     * @return DataSpreadSheet
     */
    private function createSpreadSheet(array $properties = []) : DataSpreadSheet
    {
        return WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject($properties + [
            'widget_type' => 'DataSpreadSheet',
            'object_alias' => $this->objectAlias,
            'columns' => [
                ['attribute_alias' => 'REPORT', 'hidden' => true],
                ['attribute_alias' => 'TASK', 'hidden' => true],
                ['attribute_alias' => 'COMMENT']
            ]
        ]));
    }

    /**
     * Replaces the logger of the test workbench by a mock to check logged exceptions.
     * 
     * @param \PHPUnit\Framework\MockObject\Rule\InvocationOrder $expectedCalls
     * @return void
     */
    private function mockLogger(\PHPUnit\Framework\MockObject\Rule\InvocationOrder $expectedCalls) : void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($expectedCalls)->method('logException');
        (new ReflectionProperty(Workbench::class, 'logger'))->setValue($this->workbench, $logger);
    }

    public function testMergingIsOffByDefault() : void
    {
        $sheet = $this->createSpreadSheet();
        self::assertFalse($sheet->getLazyLoadingMergesUserData());
        self::assertSame([], $sheet->getLazyRowMatchingColumns());
    }

    public function testMatchingColumnsAreResolved() : void
    {
        $sheet = $this->createSpreadSheet([
            'lazy_loading_merges_user_data' => true,
            'lazy_row_matching_attribute_aliases' => ['REPORT', 'TASK']
        ]);
        self::assertTrue($sheet->getLazyLoadingMergesUserData());
        self::assertSame(['REPORT', 'TASK'], array_map(fn($col) => $col->getAttributeAlias(), $sheet->getLazyRowMatchingColumns()));
    }

    public function testMergingWithoutMatchingAliasesIsAnError() : void
    {
        // The configuration is checked while the widget is imported - the factory wraps the error
        $this->expectException(UxonParserError::class);
        $this->expectExceptionMessage('lazy_row_matching_attribute_aliases is required');
        $this->createSpreadSheet(['lazy_loading_merges_user_data' => true]);
    }

    public function testMatchingAliasWithoutColumnIsAnError() : void
    {
        $sheet = $this->createSpreadSheet([
            'lazy_loading_merges_user_data' => true,
            'lazy_row_matching_attribute_aliases' => ['ID']
        ]);
        $this->expectException(WidgetConfigurationError::class);
        $sheet->getLazyRowMatchingColumns();
    }

    public function testMatchingAliasesWithoutMergingAreLogged() : void
    {
        $this->mockLogger($this->once());
        $sheet = $this->createSpreadSheet(['lazy_row_matching_attribute_aliases' => ['REPORT']]);
        self::assertFalse($sheet->getLazyLoadingMergesUserData());
        // The check runs only once
        $sheet->getLazyRowMatchingColumns();
    }

    public function testMergingWithoutLazyLoadingIsLogged() : void
    {
        $this->mockLogger($this->once());
        $sheet = $this->createSpreadSheet([
            'lazy_loading_merges_user_data' => true,
            'lazy_row_matching_attribute_aliases' => ['REPORT']
        ]);
        // The lazy_loading setter needs a started workbench for the configurator widget, so set the property directly
        // and let the next change of the merge config trigger the check again
        (new ReflectionProperty(Data::class, 'lazy_loading'))->setValue($sheet, false);
        $sheet->setLazyRowMatchingAttributeAliases(['REPORT']);
        self::assertTrue($sheet->getLazyLoadingMergesUserData());
    }
}
