<?php
namespace exface\Core\Tests\PHPUnit\Unit\Actions;

use exface\Core\Actions\ReadData;
use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Exercises task prefill joins on real sheets, without a persisted model or UI.
 * 
 * @author Miriam Seitz
 */
class ReadDataTaskJoinTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $object;
    private int $reads = 0;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'read-task-join-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->object = MetaObjectFactory::createTemporary($this->workbench, 'Task join fixture', '', DummyQueryBuilder::class, $connection);
        foreach (['ID', 'LOCATION', 'TYPE', 'DESCRIPTION', 'NOTES'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($this->object, $alias, $alias, $alias);
        }
        $this->object->setUidAttributeAlias('ID');
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) {
            if (! $event->getDataSheet()->getMetaObject()->isExactly($this->object)) {
                return;
            }
            $this->reads++;
            $event->getDataSheet()->addRows([
                ['ID' => '1', 'LOCATION' => 'A', 'TYPE' => 'PLAN', 'DESCRIPTION' => 'old', 'NOTES' => 'old'],
                ['ID' => '2', 'LOCATION' => 'B', 'TYPE' => 'PLAN', 'DESCRIPTION' => 'new', 'NOTES' => 'new']
            ])->setFresh(true);
            $event->preventRead(true);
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
     * Runs the ReadData implementation without invoking application authorization.
     */
    private function read(?DataSheetInterface $prefill = null, string $joinSheetPlaceholder = '[#~task:prefill#]') : DataSheetInterface
    {
        $alias = $this->object->getAliasWithNamespace();
        $widget = WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
            'widget_type' => 'DataTable', 'object_alias' => $alias
        ]));
        $action = new ReadData($this->workbench->getCoreApp(), $widget);
        $action->setMetaObject($this->object);
        $action->importUxonObject(new UxonObject([
            'name' => 'Task join fixture',
            'result_message_text' => '%number% rows',
            'update_filter_context' => false,
            'joins' => [[
                'join' => 'left',
                'join_data_sheet' => $joinSheetPlaceholder,
                'join_on_columns' => [
                    ['left' => 'LOCATION', 'right' => 'LOCATION'],
                    ['left' => 'TYPE', 'right' => 'TYPE']
                ],
                'join_data_sheet_mapper' => [
                    'from_object_alias' => $alias,
                    'to_object_alias' => $alias,
                    'inherit_columns' => false,
                    'column_to_column_mappings' => [
                        ['from' => 'DESCRIPTION', 'to' => 'DESCRIPTION'],
                        ['from' => 'NOTES', 'to' => 'NOTES']
                    ]
                ]
            ]]
        ]));
        $sheet = DataSheetFactory::createFromObject($this->object)->setAutoSort(false);
        foreach (['ID', 'LOCATION', 'TYPE', 'DESCRIPTION', 'NOTES'] as $expression) {
            $sheet->getColumns()->addFromExpression($expression);
        }
        $task = TaskFactory::createFromDataSheet($sheet);
        if ($prefill !== null) {
            $task->setPrefillData($prefill);
        }
        return (new ReflectionMethod(ReadData::class, 'perform'))->invoke(
            $action, $task, new DataTransaction(new DataManager($this->workbench))
        )->getData();
    }

    /**
     * A first load without prefill still returns the server rows.
     */
    public function testFirstLoadWithoutPrefill() : void
    {
        $result = $this->read();
        self::assertSame(['old', 'new'], $result->getColumnValues('DESCRIPTION'));
        self::assertFalse($result->hasUserInput());
        self::assertSame(1, $this->reads);
    }

    /**
     * A misspelled placeholder in a join is an error - it must not be silently kept as text.
     */
    public function testUnknownPlaceholderThrows() : void
    {
        $this->expectException(\Throwable::class);
        $this->read(null, '[#~taks:prefill#]');
    }

    /**
     * The join with task data is recognized on the parsed UXON, independently of whitespace around the placeholder.
     */
    public function testJoiningTaskDataIsDetectedOnParsedJoin() : void
    {
        $alias = $this->object->getAliasWithNamespace();
        $widget = WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
            'widget_type' => 'DataTable', 'object_alias' => $alias
        ]));
        $action = new ReadData($this->workbench->getCoreApp(), $widget);
        $action->setMetaObject($this->object);
        $action->importUxonObject(new UxonObject([
            'joins' => [[
                'join_data_sheet' => ' [#~task:prefill#] ',
                'join_on_columns' => [['left' => 'LOCATION', 'right' => 'LOCATION']]
            ]]
        ]));
        self::assertTrue($action->isJoiningTaskData('prefill'));
        self::assertFalse($action->isJoiningTaskData('input'));
        self::assertSame(['LOCATION'], $action->getJoinKeysForTaskData('prefill'));
    }

    /**
     * User input is not read again: the mapper copies only configured cells; keys and server-only rows are retained.
     */
    public function testRefreshWithUserInput() : void
    {
        $description = "Edited \"value\"\nwith a backslash \\";
        $prefill = DataSheetFactory::createFromObject($this->object)->addRows([
            ['ID' => null, 'LOCATION' => 'A', 'TYPE' => 'PLAN', 'DESCRIPTION' => $description, 'NOTES' => null],
            ['ID' => '2', 'LOCATION' => 'B', 'TYPE' => 'ACTUAL', 'DESCRIPTION' => 'wrong type', 'NOTES' => 'wrong type']
        ])->setUserInput(true);
        $result = $this->read($prefill);
        self::assertSame(['1', '2'], $result->getColumnValues('ID'));
        self::assertSame([$description, 'new'], $result->getColumnValues('DESCRIPTION'));
        self::assertSame([null, 'new'], $result->getColumnValues('NOTES'));
        self::assertTrue($result->hasUserInput());
        self::assertSame(1, $this->reads);
    }

    /**
     * Without row_key_attribute_aliases, a spreadsheet identifies its rows by the keys of the user input join -
     * not by the UID, that template rows do not have yet.
     */
    public function testSpreadSheetRowKeysFromUserInputJoin() : void
    {
        $alias = $this->object->getAliasWithNamespace();
        $spreadsheet = WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
            'widget_type' => 'DataSpreadSheet',
            'object_alias' => $alias,
            'lazy_loading_action' => [
                'alias' => 'exface.Core.ReadData',
                'joins' => [[
                    'join' => 'left',
                    'join_data_sheet' => '[#~task:prefill#]',
                    'join_on_columns' => [
                        ['left' => 'LOCATION', 'right' => 'LOCATION'],
                        ['left' => 'TYPE', 'right' => 'TYPE']
                    ]
                ]]
            ],
            'columns' => [
                ['attribute_alias' => 'LOCATION', 'hidden' => true],
                ['attribute_alias' => 'TYPE', 'hidden' => true],
                ['attribute_alias' => 'DESCRIPTION']
            ]
        ]));
        $keys = array_map(fn($col) => $col->getDataColumnName(), $spreadsheet->getRowKeyColumns());
        self::assertSame(['LOCATION', 'TYPE'], $keys);
    }

    /**
     * Unsaved changes survive a refresh only if the lazy loading action joins the prefill - even without 
     * explicit join keys.
     */
    public function testSpreadSheetKeepsUserInputOnRefreshOnlyWithPrefillJoin() : void
    {
        $alias = $this->object->getAliasWithNamespace();
        $createSpreadSheet = function(array $joins) use ($alias) {
            return WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
                'widget_type' => 'DataSpreadSheet',
                'object_alias' => $alias,
                'lazy_loading_action' => [
                    'alias' => 'exface.Core.ReadData',
                    'joins' => $joins
                ],
                'columns' => [
                    ['attribute_alias' => 'DESCRIPTION']
                ]
            ]));
        };
        self::assertTrue($createSpreadSheet([['join' => 'left', 'join_data_sheet' => '[#~task:prefill#]']])->isUserInputKeptOnRefresh());
        self::assertFalse($createSpreadSheet([['join' => 'left', 'join_data_sheet' => '[#~task:input#]']])->isUserInputKeptOnRefresh());
    }
}
