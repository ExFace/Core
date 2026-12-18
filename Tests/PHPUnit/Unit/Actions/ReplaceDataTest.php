<?php
namespace exface\Core\Tests\PHPUnit\Unit\Actions;

use exface\Core\Actions\ReplaceData;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\NumberDataType;
use exface\Core\Events\DataSheet\OnBeforeCreateDataEvent;
use exface\Core\Events\DataSheet\OnBeforeDeleteDataEvent;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Events\DataSheet\OnBeforeUpdateDataEvent;
use exface\Core\Exceptions\Actions\ActionConfigurationError;
use exface\Core\Exceptions\Actions\ActionInputError;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Facades\AbstractAjaxFacade\Elements\JExcelTrait;
use exface\Core\Factories\ConditionFactory;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use exface\Core\Widgets\DataButton;
use exface\Core\Widgets\DataSpreadSheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Exercises ReplaceData on real sheets, without a persisted model or a database.
 * 
 * The data source is simulated by events: reads return the rows in `$stored`, while deletes, updates and
 * creates are recorded and prevented.
 */
class ReplaceDataTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $object;
    private array $stored = ['1', '2', '3'];
    private array $deletedUids = [];
    private array $deleteFilters = [];
    private array $updatedUids = [];
    private array $createdRows = [];

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'replace-data-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        // Use a fixed locale as the session context is not available without starting the workbench
        $app = $this->workbench->getCoreApp();
        (new ReflectionProperty(App::class, 'translator'))->setValue($app, $app->getTranslator('en_US'));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->object = MetaObjectFactory::createTemporary($this->workbench, 'Replace fixture', '', DummyQueryBuilder::class, $connection, true, true);
        foreach (['ID', 'ORDER', 'NAME'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($this->object, $alias, $alias, $alias);
        }
        $this->object->setUidAttributeAlias('ID');
        
        $events = $this->workbench->eventManager();
        $events->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) {
            $sheet = $event->getDataSheet();
            if (! $sheet->getMetaObject()->isExactly($this->object)) {
                return;
            }
            $rows = [];
            foreach ($this->stored as $uid) {
                $rows[] = ['ID' => $uid];
            }
            $sheet->addRows($rows)->setFresh(true);
            $event->preventRead(true);
        });
        $events->addListener(OnBeforeDeleteDataEvent::getEventName(), function (OnBeforeDeleteDataEvent $event) {
            $sheet = $event->getDataSheet();
            if (! $sheet->getMetaObject()->isExactly($this->object)) {
                return;
            }
            if ($sheet->hasUidColumn(true)) {
                $this->deletedUids = array_merge($this->deletedUids, $sheet->getUidColumn()->getValues(false));
            } else {
                $this->deleteFilters[] = $sheet->getFilters()->toString();
            }
            $event->preventDelete(true);
        });
        $events->addListener(OnBeforeUpdateDataEvent::getEventName(), function (OnBeforeUpdateDataEvent $event) {
            if (! $event->getDataSheet()->getMetaObject()->isExactly($this->object)) {
                return;
            }
            $this->updatedUids = array_merge($this->updatedUids, $event->getDataSheet()->getUidColumn()->getValues(false));
            $event->preventUpdate();
        });
        $events->addListener(OnBeforeCreateDataEvent::getEventName(), function (OnBeforeCreateDataEvent $event) {
            if (! $event->getDataSheet()->getMetaObject()->isExactly($this->object)) {
                return;
            }
            $this->createdRows = array_merge($this->createdRows, $event->getDataSheet()->getRows());
            $event->preventCreate();
        });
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
     * Creates input data like a spreadsheet would send it: all rows plus the filters used to load them.
     */
    private function createInput(array $rows, ?string $orderFilter = 'O1', string $comparator = ComparatorDataType::EQUALS) : DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObject($this->object)->setAutoSort(false);
        foreach (['ID', 'ORDER', 'NAME'] as $expression) {
            $sheet->getColumns()->addFromExpression($expression);
        }
        $sheet->addRows($rows);
        if ($orderFilter !== null) {
            $sheet->getFilters()->addConditionFromString('ORDER', $orderFilter, $comparator);
        }
        return $sheet;
    }

    /**
     * Runs the ReplaceData implementation without invoking application authorization.
     * 
     * The required property `require_filter_attributes` is set to `ORDER` unless the test provides its own value.
     */
    private function replace(DataSheetInterface $input, array $uxon = []) : ResultInterface
    {
        $widget = WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
            'widget_type' => 'DataSpreadSheet', 'object_alias' => $this->object->getAliasWithNamespace()
        ]));
        $action = new ReplaceData($this->workbench->getCoreApp(), $widget);
        $action->setMetaObject($this->object);
        $action->importUxonObject(new UxonObject(array_merge(['name' => 'Replace fixture', 'require_filter_attributes' => ['ORDER']], $uxon)));
        return (new ReflectionMethod(ReplaceData::class, 'perform'))->invoke(
            $action, TaskFactory::createFromDataSheet($input), new DataTransaction(new DataManager($this->workbench))
        );
    }

    /**
     * Rows removed in the spreadsheet are deleted, remaining rows are updated and new ones created.
     */
    public function testRemovedRowsAreDeleted() : void
    {
        $this->replace($this->createInput([
            ['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept'],
            ['ID' => '3', 'ORDER' => 'O1', 'NAME' => 'kept too'],
            ['ID' => '', 'ORDER' => 'O1', 'NAME' => 'new']
        ]));
        self::assertSame(['2'], $this->deletedUids);
        self::assertSame(['1', '3'], array_values(array_filter($this->updatedUids)));
        self::assertSame(['new'], array_column($this->createdRows, 'NAME'));
    }

    /**
     * If the user removed all rows, everything matching the filters is deleted - but nothing else.
     */
    public function testEmptySpreadSheetDeletesOnlyRowsMatchingFilters() : void
    {
        $this->replace($this->createInput([]));
        self::assertCount(1, $this->deleteFilters);
        self::assertStringContainsString('ORDER', $this->deleteFilters[0]);
        self::assertStringContainsString('O1', $this->deleteFilters[0]);
    }

    /**
     * Without filters, replacing would delete all data of the object - this must be refused.
     */
    public function testMissingFiltersAreRejected() : void
    {
        try {
            $this->replace($this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']], null));
            self::fail('Expected an ActionInputError');
        } catch (ActionInputError $e) {
            // The user text comes from the message model of the code, the exception message is technical
            self::assertStringContainsString('has no filters with values', $e->getMessage());
            self::assertSame(ReplaceData::ERROR_CODE_NOT_LOADED, $e->getAlias());
            self::assertSame(LoggerInterface::WARNING, $e->getLogLevel());
            self::assertStringNotContainsString('ORDER', $e->getMessage());
            self::assertSame([], $this->deletedUids);
            self::assertSame([], $this->deleteFilters);
        }
    }

    /**
     * An empty filter widget sends a condition without value, that does not restrict data - this must be refused too.
     */
    public function testFiltersWithoutValuesAreRejected() : void
    {
        // Same as sent by the data configurator of a spreadsheet with an empty filter: the condition ignores
        // empty values, so it does not have a value at all.
        $input = $this->createInput([], null);
        $input->getFilters()->addCondition(
            ConditionFactory::createFromExpressionString($this->object, 'ORDER', '', ComparatorDataType::EQUALS, true)
        );
        try {
            $this->replace($input);
            self::fail('Expected an ActionInputError');
        } catch (ActionInputError $e) {
            self::assertSame([], $this->deleteFilters);
        }
    }

    /**
     * require_filter_attributes enforces filters over specific attributes - e.g. the relation to the parent.
     */
    public function testRequiredFilterAttributes() : void
    {
        $this->replace($this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']]), ['require_filter_attributes' => ['ORDER']]);
        self::assertSame(['2', '3'], $this->deletedUids);
        
        $this->expectException(ActionInputError::class);
        $this->expectExceptionMessage('NAME');
        $this->replace($this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']]), ['require_filter_attributes' => ['NAME']]);
    }

    /**
     * Required filters must match exactly: `=` would also match parts of texts, `[` multiple values.
     */
    public function testRequiredFiltersMustUseEqualsComparator() : void
    {
        foreach ([ComparatorDataType::IS, ComparatorDataType::IN] as $comparator) {
            try {
                $this->replace($this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']], 'O1', $comparator), ['require_filter_attributes' => ['ORDER']]);
                self::fail('Expected an ActionInputError for comparator ' . $comparator);
            } catch (ActionInputError $e) {
                self::assertStringContainsString('must use the comparator "=="', $e->getMessage());
            }
        }
        self::assertSame([], $this->deletedUids);
        self::assertSame([], $this->updatedUids);
    }

    /**
     * The action is not allowed without `require_filter_attributes` - nothing is written or deleted then.
     */
    public function testRequireFilterAttributesIsMandatory() : void
    {
        try {
            $this->replace($this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']]), ['require_filter_attributes' => []]);
            self::fail('Expected an ActionConfigurationError');
        } catch (ActionConfigurationError $e) {
            self::assertStringContainsString('require_filter_attributes', $e->getMessage());
            $this->assertNothingWasWritten();
        }
    }

    /**
     * A typo in `require_filter_attributes` is reported as a configuration error naming the attribute.
     */
    public function testUnknownRequiredAttributeIsConfigurationError() : void
    {
        try {
            $this->replace($this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']]), ['require_filter_attributes' => ['ORDERR']]);
            self::fail('Expected an ActionConfigurationError');
        } catch (ActionConfigurationError $e) {
            self::assertStringContainsString('ORDERR', $e->getMessage());
            $this->assertNothingWasWritten();
        }
    }

    /**
     * The result is always marked as modified: otherwise the UI would treat the saved rows as unsaved user input.
     */
    public function testResultIsAlwaysMarkedAsModified() : void
    {
        // Deleting is prevented by the test, so the data source reports no changes
        $result = $this->replace($this->createInput([]));
        self::assertTrue($result->isDataModified());
    }

    /**
     * A spreadsheet, that cannot be replaced safely (here: paged), is rejected when the button is validated for rendering.
     */
    public function testButtonIsValidatedWhenRendering() : void
    {
        $button = $this->createReplaceButton();
        $action = $button->getAction();
        $action->validateInputWidget($button->getInputWidget());
        $this->addToAssertionCount(1);
        
        $unsafe = $this->createReplaceButton(['paginate' => true]);
        $this->expectException(WidgetConfigurationError::class);
        $unsafe->getAction()->validateInputWidget($unsafe->getInputWidget());
    }

    /**
     * Creates an element rendering the spreadsheet with the shared JS of the jExcel facades.
     * 
     * Facade-specific parts are replaced by stubs: the configurator renders as a recognizable placeholder.
     * 
     * @param DataSpreadSheet $widget
     * @return object
     */
    private function createSpreadSheetElement(DataSpreadSheet $widget) : object
    {
        $configuratorElement = new class {
            /**
             * Renders a placeholder for the current filters of the configurator.
             */
            public function buildJsDataGetter() : string
            {
                return '{filters: CONFIGURATOR_GETTER}';
            }
        };
        $facade = new class($configuratorElement) {
            private object $element;
            
            /**
             * Keeps the configurator element to hand it out for every widget.
             */
            public function __construct(object $element)
            {
                $this->element = $element;
            }
            
            /**
             * Returns the same stub for every widget.
             */
            public function getElement() : object
            {
                return $this->element;
            }
        };
        return new class($widget, $facade) {
            use JExcelTrait {
                buildJsReplaceDataInput as public;
            }
            
            private WidgetInterface $widget;
            private object $facade;
            
            /**
             * Keeps the widget and the stubs for the trait.
             */
            public function __construct(WidgetInterface $widget, object $facade)
            {
                $this->widget = $widget;
                $this->facade = $facade;
            }
            
            /**
             * Returns the widget rendered by the trait.
             */
            public function getWidget() : WidgetInterface
            {
                return $this->widget;
            }
            
            /**
             * Returns the facade stub.
             */
            public function getFacade() : object
            {
                return $this->facade;
            }
        };
    }

    /**
     * The button sends all rows and the filters of the configurator - but only if the spreadsheet loaded data.
     * 
     * Without loaded data the filters are omitted: the action refuses to replace anything then instead of deleting 
     * rows matching filters of a spreadsheet, that never showed them.
     */
    public function testButtonSendsFiltersOnlyIfDataWasLoaded() : void
    {
        $button = $this->createReplaceButton();
        $element = $this->createSpreadSheetElement($button->getInputWidget());
        $js = $element->buildJsReplaceDataInput($button->getAction(), null);
        
        self::assertStringContainsString('rows: aRows', $js);
        self::assertStringContainsString('oWidget.bDataLoaded !== true', $js);
        self::assertStringContainsString('oData.filters = oConfig.filters', $js);
        self::assertStringContainsString('{filters: CONFIGURATOR_GETTER}', $js);
    }

    /**
     * Rendering the button fails for spreadsheets, that cannot be replaced safely.
     */
    public function testButtonRenderingRejectsUnsafeSpreadSheets() : void
    {
        $button = $this->createReplaceButton(['paginate' => true]);
        $element = $this->createSpreadSheetElement($button->getInputWidget());
        $this->expectException(WidgetConfigurationError::class);
        $element->buildJsReplaceDataInput($button->getAction(), null);
    }

    /**
     * Only spreadsheets showing all rows of their filters can be replaced safely.
     */
    public function testSpreadSheetSafetyCheck() : void
    {
        $create = function(array $uxon) {
            return WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject(array_merge([
                'widget_type' => 'DataSpreadSheet',
                'object_alias' => $this->object->getAliasWithNamespace(),
                'columns' => [['attribute_alias' => 'NAME']]
            ], $uxon)));
        };
        self::assertTrue($create(['filters' => [['attribute_alias' => 'ORDER', 'hidden' => true]]])->isReplacingDataByFiltersSafe());
        self::assertFalse($create(['paginate' => true])->isReplacingDataByFiltersSafe());
        self::assertFalse($create(['filters' => [['attribute_alias' => 'ORDER']]])->isReplacingDataByFiltersSafe());
    }

    /**
     * Adds a numeric attribute to the fixture object to test values validated by their data type.
     */
    private function addNumericAttribute() : void
    {
        MetaObjectFactory::addAttributeTemporary($this->object, 'PARENT', 'PARENT', 'PARENT', DataTypeFactory::createFromPrototype($this->workbench, NumberDataType::class));
    }

    /**
     * Creates input data with a numeric PARENT column and a filter with the given value over it.
     */
    private function createInputFilteredByParent(array $rows, string $filterValue) : DataSheetInterface
    {
        $input = $this->createInput([], null);
        $input->getColumns()->addFromExpression('PARENT');
        $input->addRows($rows);
        $input->getFilters()->addCondition(
            ConditionFactory::createFromExpressionString($this->object, 'PARENT', $filterValue, ComparatorDataType::EQUALS)
        );
        return $input;
    }

    /**
     * Asserts, that the data source was not touched at all.
     */
    private function assertNothingWasWritten() : void
    {
        self::assertSame([], $this->deletedUids);
        self::assertSame([], $this->deleteFilters);
        self::assertSame([], $this->updatedUids);
        self::assertSame([], $this->createdRows);
    }

    /**
     * Rows without a value get the (parsed) value of the required filter - existing values stay untouched.
     */
    public function testRequiredFilterValueFillsEmptyCells() : void
    {
        $this->addNumericAttribute();
        $updatedRows = [];
        $this->workbench->eventManager()->addListener(OnBeforeUpdateDataEvent::getEventName(), function (OnBeforeUpdateDataEvent $event) use (&$updatedRows) {
            if ($event->getDataSheet()->getMetaObject()->isExactly($this->object)) {
                $updatedRows = array_merge($updatedRows, $event->getDataSheet()->getRows());
            }
        });
        $this->replace($this->createInputFilteredByParent([
            ['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'empty', 'PARENT' => ''],
            ['ID' => '2', 'ORDER' => 'O1', 'NAME' => 'null', 'PARENT' => null],
            ['ID' => '3', 'ORDER' => 'O1', 'NAME' => 'own', 'PARENT' => '9'],
            ['ID' => '', 'ORDER' => 'O1', 'NAME' => 'new', 'PARENT' => '']
        ], '5'), ['require_filter_attributes' => ['PARENT']]);
        
        $parentsByName = array_column($updatedRows, 'PARENT', 'NAME');
        self::assertEquals(5, $parentsByName['empty']);
        self::assertEquals(5, $parentsByName['null']);
        self::assertEquals(9, $parentsByName['own']);
        self::assertEquals(5, $parentsByName['new']);
    }

    /**
     * The value is written into rows - a column for it is created if the spreadsheet does not have one.
     */
    public function testRequiredFilterValueCreatesMissingColumn() : void
    {
        $this->addNumericAttribute();
        $input = $this->createInput([['ID' => '', 'ORDER' => 'O1', 'NAME' => 'new']], null);
        $input->getFilters()->addCondition(
            ConditionFactory::createFromExpressionString($this->object, 'PARENT', '5', ComparatorDataType::EQUALS)
        );
        $this->replace($input, ['require_filter_attributes' => ['PARENT']]);
        self::assertCount(1, $this->createdRows);
        self::assertEquals(5, $this->createdRows[0]['PARENT']);
    }

    /**
     * A required filter must have a single value, that is valid for the data type of its attribute.
     * 
     * Otherwise rows cannot be assigned to the filtered data and nothing is written or deleted.
     */
    #[DataProvider('provideInvalidRequiredFilterValues')]
    public function testInvalidRequiredFilterValuesAreRejected(string $filterValue, string $expectedMessage, bool $emptyInput) : void
    {
        $this->addNumericAttribute();
        $rows = $emptyInput ? [] : [['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept', 'PARENT' => '']];
        try {
            $this->replace($this->createInputFilteredByParent($rows, $filterValue), ['require_filter_attributes' => ['PARENT']]);
            self::fail('Expected an ActionInputError');
        } catch (ActionInputError $e) {
            self::assertStringContainsString($expectedMessage, $e->getMessage());
            $this->assertNothingWasWritten();
        }
    }

    /**
     * @return array[]
     */
    public static function provideInvalidRequiredFilterValues() : array
    {
        return [
            'empty value' => ['', 'has no value', false],
            'list of values' => ['1,2', 'must have a single value', false],
            'not a number' => ['abc', 'is not valid for data type', false],
            'not a number and no rows' => ['abc', 'is not valid for data type', true],
            'list of values and no rows' => ['1,2', 'must have a single value', true],
        ];
    }

    /**
     * Creates a spreadsheet and a save button using ReplaceData, that belongs to it.
     * 
     * The button is created without toolbars as these require configuration, that is not available in unit tests.
     */
    private function createReplaceButton(array $spreadsheetUxon = [], ?string $inputRows = null) : DataButton
    {
        $page = UiPageFactory::createEmpty($this->workbench);
        // Buttons read this option when created - it is not available without the app configuration
        $this->workbench->getConfig()->setOption('WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED', true);
        $spreadsheet = WidgetFactory::createFromUxon($page, new UxonObject(array_merge([
            'widget_type' => 'DataSpreadSheet',
            'object_alias' => $this->object->getAliasWithNamespace(),
            'columns' => [['attribute_alias' => 'NAME']]
        ], $spreadsheetUxon)));
        $buttonUxon = ['widget_type' => 'DataButton', 'action' => ['alias' => 'exface.Core.ReplaceData', 'require_filter_attributes' => ['ORDER']]];
        if ($inputRows !== null) {
            $buttonUxon['input_rows'] = $inputRows;
        }
        return WidgetFactory::createFromUxon($page, new UxonObject($buttonUxon), $spreadsheet);
    }

    /**
     * Performs the action of the button with input data like a spreadsheet would send it.
     */
    private function performButtonAction(DataButton $button) : void
    {
        $input = $this->createInput([['ID' => '1', 'ORDER' => 'O1', 'NAME' => 'kept']]);
        (new ReflectionMethod(ReplaceData::class, 'perform'))->invoke(
            $button->getAction(), TaskFactory::createFromDataSheet($input), new DataTransaction(new DataManager($this->workbench))
        );
    }

    /**
     * A spreadsheet showing all of its rows can be replaced - with all rows passed by the button.
     */
    public function testActionAcceptsSafeTriggerWidgets() : void
    {
        foreach ([null, 'all', 'auto'] as $inputRows) {
            $this->deletedUids = [];
            $this->performButtonAction($this->createReplaceButton([], $inputRows));
            self::assertSame(['2', '3'], $this->deletedUids, 'input_rows: ' . ($inputRows ?? 'default'));
        }
    }

    /**
     * The action refuses to run if its widget does not show or pass all rows - on every call, not only when rendering.
     * 
     * Otherwise rows, that the user never saw or did not pass, would be deleted.
     */
    #[DataProvider('provideUnsafeTriggerWidgets')]
    public function testActionRefusesUnsafeTriggerWidgets(array $spreadsheetUxon, ?string $inputRows) : void
    {
        try {
            $this->performButtonAction($this->createReplaceButton($spreadsheetUxon, $inputRows));
            self::fail('Expected a WidgetConfigurationError');
        } catch (WidgetConfigurationError $e) {
            $this->assertNothingWasWritten();
        }
    }

    /**
     * @return array[]
     */
    public static function provideUnsafeTriggerWidgets() : array
    {
        return [
            'paged' => [['paginate' => true], null],
            'visible filter' => [['filters' => [['attribute_alias' => 'ORDER']]], null],
            'only selected rows' => [[], 'selected'],
            'only changed rows' => [[], 'changed'],
        ];
    }

    /**
     * The action must be based on the object of the spreadsheet, that sends its rows and filters.
     * 
     * Otherwise the filters would be applied to rows of another object. Nothing is written or deleted then.
     */
    public function testActionObjectMustMatchObjectOfSpreadSheet() : void
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $otherObject = MetaObjectFactory::createTemporary($this->workbench, 'Other fixture', '', DummyQueryBuilder::class, $connection, true, true);
        foreach (['ID', 'ORDER'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($otherObject, $alias, $alias, $alias);
        }
        $otherObject->setUidAttributeAlias('ID');
        
        $button = $this->createReplaceButton();
        $action = $button->getAction();
        // The unchanged action is valid, so the error below is caused by the different object only
        $action->validateInputWidget($button->getInputWidget());
        
        $action->setMetaObject($otherObject);
        try {
            $action->validateInputWidget($button->getInputWidget());
            self::fail('Expected a WidgetConfigurationError');
        } catch (WidgetConfigurationError $e) {
            self::assertStringContainsString('must be based on the object of the spreadsheet', $e->getMessage());
            $this->assertNothingWasWritten();
        }
    }

    /**
     * The spreadsheet may be based on an object derived from the object of the action: its rows and filters
     * are valid for the parent object too.
     * 
     * The other way round is refused (see above): the action would replace rows of a child object, while
     * the spreadsheet shows the rows of its parent.
     */
    public function testSpreadSheetObjectMayInheritFromObjectOfAction() : void
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $child = MetaObjectFactory::createTemporary($this->workbench, 'Child fixture', '', DummyQueryBuilder::class, $connection, true, true);
        $child->extendFromObject($this->object);
        
        $page = UiPageFactory::createEmpty($this->workbench);
        $this->workbench->getConfig()->setOption('WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED', true);
        $spreadsheet = WidgetFactory::createFromUxon($page, new UxonObject([
            'widget_type' => 'DataSpreadSheet',
            'object_alias' => $child->getAliasWithNamespace(),
            'columns' => [['attribute_alias' => 'NAME']]
        ]));
        $button = WidgetFactory::createFromUxon($page, new UxonObject([
            'widget_type' => 'DataButton',
            'action' => ['alias' => 'exface.Core.ReplaceData', 'require_filter_attributes' => ['ORDER']]
        ]), $spreadsheet);
        $button->getAction()->setMetaObject($this->object);
        
        $button->getAction()->validateInputWidget($spreadsheet);
        $this->addToAssertionCount(1);
    }

    /**
     * Required filter attributes must exist in the object of the spreadsheet - already when the button is rendered.
     */
    public function testRequiredAttributesMustExistInObjectOfSpreadSheet() : void
    {
        $page = UiPageFactory::createEmpty($this->workbench);
        $this->workbench->getConfig()->setOption('WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED', true);
        $spreadsheet = WidgetFactory::createFromUxon($page, new UxonObject([
            'widget_type' => 'DataSpreadSheet',
            'object_alias' => $this->object->getAliasWithNamespace(),
            'columns' => [['attribute_alias' => 'NAME']]
        ]));
        $button = WidgetFactory::createFromUxon($page, new UxonObject([
            'widget_type' => 'DataButton',
            'action' => ['alias' => 'exface.Core.ReplaceData', 'require_filter_attributes' => ['NOT_AN_ATTRIBUTE']]
        ]), $spreadsheet);
        
        try {
            $button->getAction()->validateInputWidget($spreadsheet);
            self::fail('Expected an ActionConfigurationError');
        } catch (ActionConfigurationError $e) {
            self::assertStringContainsString('NOT_AN_ATTRIBUTE', $e->getMessage());
        }
    }
}
