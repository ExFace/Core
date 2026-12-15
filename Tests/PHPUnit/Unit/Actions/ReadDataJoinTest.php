<?php
namespace exface\Core\Tests\PHPUnit\Unit\Actions;

use exface\Core\Actions\ReadData;
use exface\Core\CommonLogic\Debugger\LogBooks\MarkdownLogBook;
use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Model\Relation;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\RelationCardinalityDataType;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Exceptions\Actions\ActionRuntimeError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Exercises joined ReadData orchestration with real sheets and event-backed source boundaries.
 *
 * These tests do not replace application-level authorization, persistence or facade acceptance tests.
 */
class ReadDataJoinTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $events;
    private MetaObjectInterface $types;
    private MetaObjectInterface $locations;
    private array $reads = [];
    private UxonObject $joinsUxon;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'read-join-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $this->events = $this->object(['ID', 'A', 'B', 'EXTRA', 'NAME']);
        $this->types = $this->object(['ID', 'NAME', 'REPORT']);
        $this->locations = $this->object(['ID', 'A', 'EXTRA']);
        $key = $this->events->getAttribute('B');
        $key->setRelationFlag(true);
        $this->events->addRelation(new Relation(
            $this->workbench,
            RelationCardinalityDataType::N_TO_ONE($this->workbench),
            $key->getId(),
            'B',
            '',
            $this->events,
            $key,
            $this->types->getId()
        ));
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
     * @param string[] $aliases
     * @return MetaObjectInterface
     */
    private function object(array $aliases) : MetaObjectInterface
    {
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($this->workbench, 'Read join fixture', '', DummyQueryBuilder::class, $connection);
        foreach ($aliases as $alias) {
            MetaObjectFactory::addAttributeTemporary($object, $alias, $alias, $alias);
        }
        $object->setUidAttributeAlias('ID');
        return $object;
    }

    /**
     * Supplies an external read through the supported event boundary, preserving requested projection.
     *
     * @param MetaObjectInterface $object
     * @param array[] $rows
     * @return void
     */
    private function source(MetaObjectInterface $object, array $rows) : void
    {
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) use ($object, $rows) {
            $sheet = $event->getDataSheet();
            if ($event->isPreventRead() || ! $sheet->getMetaObject()->isExactly($object)) {
                return;
            }
            $this->reads[$object->getId()] = ($this->reads[$object->getId()] ?? 0) + 1;
            $all = DataSheetFactory::createFromObject($object);
            foreach ($object->getAttributes() as $attribute) {
                $all->getColumns()->addFromAttribute($attribute);
            }
            $all->addRows($rows);
            $all = $all->extract($sheet->getFilters());
            $total = $all->countRows();
            $projection = array_fill_keys(array_keys($sheet->getColumns()->getAll()), null);
            $sheet->removeRows();
            foreach (array_slice($all->getRows(), $event->getOffset(), $event->getLimit() > 0 ? $event->getLimit() : null) as $row) {
                $sheet->addRow(array_intersect_key($row, $projection) + $projection, false, false);
            }
            $sheet->setCounterForRowsInDataSource($total)->setFresh(true);
            $event->preventRead(true);
            $this->workbench->eventManager()->dispatch(new OnReadDataEvent($sheet, $event->getLimit(), $event->getOffset(), $sheet->countRows()));
        });
    }

    /**
     * Builds the same nested mapped-join shape as the client example.
     *
     * @param WidgetInterface|null $widget
     * @return ReadData
     */
    private function action(?WidgetInterface $widget = null) : ReadData
    {
        $action = new ReadData($this->workbench->getCoreApp(), $widget);
        $this->joinsUxon = new UxonObject([[
            'join' => 'right',
            'join_on_columns' => [
                ['left' => 'A', 'right' => 'A'],
                ['left' => 'B', 'right' => 'B'],
                ['left' => 'EXTRA', 'right' => 'EXTRA']
            ],
            'join_on_filters' => [['left' => 'A', 'right' => 'REPORT']],
            'join_data_sheet_mapper' => [
                'from_object_alias' => $this->types->getAliasWithNamespace(),
                'to_object_alias' => $this->events->getAliasWithNamespace(),
                'inherit_columns' => false,
                'column_to_column_mappings' => [['from' => 'ID', 'to' => 'B']],
                'filter_to_column_mappings' => [['from' => 'REPORT', 'to' => 'A']],
                'joins' => [[
                    'join' => 'inner',
                    'join_on_columns' => [['left' => 'A', 'right' => 'A']],
                    'join_on_filters' => [['left' => 'A', 'right' => 'A']],
                    'join_data_sheet_mapper' => [
                        'from_object_alias' => $this->locations->getAliasWithNamespace(),
                        'to_object_alias' => $this->events->getAliasWithNamespace(),
                        'inherit_columns' => false,
                        'column_to_column_mappings' => [['from' => 'A', 'to' => 'A'], ['from' => 'EXTRA', 'to' => 'EXTRA']]
                    ]
                ]]
            ]
        ]]);
        $action->importUxonObject(new UxonObject(['joins' => $this->joinsUxon->toArray()]));
        return $action;
    }

    /**
     * @return DataSheetInterface
     */
    private function request() : DataSheetInterface
    {
        $sheet = DataSheetFactory::createFromObject($this->events);
        $sheet->getColumns()->addFromExpression('NAME');
        $sheet->getColumns()->addFromExpression('B__NAME');
        $sheet->getFilters()->addConditionFromString('A', '219', '==');
        $sheet->setAutoSort(false);
        return $sheet;
    }

    /**
     * Invokes protected orchestration without claiming full action lifecycle coverage.
     *
     * @param DataSheetInterface $sheet
     * @return DataSheetInterface
     */
    private function read(DataSheetInterface $sheet) : DataSheetInterface
    {
        $action = $this->action();
        return (new ReflectionMethod(ReadData::class, 'readWithJoins'))->invoke($action, $sheet, new MarkdownLogBook('Read join test'), $this->joinsUxon);
    }

    /**
     * Existing identity and values survive, requested labels are loaded and hidden keys break sort ties.
     *
     * @return void
     */
    public function testNestedTemplatesLabelsAndPaging() : void
    {
        $this->source($this->events, [['ID' => 'saved', 'A' => '219', 'B' => '20', 'EXTRA' => '5', 'NAME' => 'original']]);
        $this->source($this->types, [
            ['ID' => '10', 'NAME' => 'Zulu', 'REPORT' => '219'],
            ['ID' => '20', 'NAME' => 'Alpha', 'REPORT' => '219']
        ]);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '8'], ['A' => '219', 'EXTRA' => '5']]);
        $sheet = $this->request()->setRowsLimit(2);
        $sheet->getSorters()->addFromString('B__NAME', 'ASC');
        $result = $this->read($sheet);
        $this->assertSame(2, $result->countRows());
        $this->assertSame(4, $result->countRowsInDataSource());
        $this->assertTrue($result->isPaged());
        $this->assertSame(['Alpha', 'Alpha'], $result->getColumnValues('B__NAME'));
        $this->assertSame(['5', '8'], $result->getColumnValues('EXTRA'));
        $this->assertSame('saved', $result->getCellValue('ID', 0));
        $this->assertSame('original', $result->getCellValue('NAME', 0));
        $this->assertNull($result->getCellValue('ID', 1));
        $this->assertTrue($result->getColumns()->getByExpression('A')->getHidden());
        $this->assertSame(1, $this->reads[$this->events->getId()]);
        $this->assertSame(['B__NAME', 'A', 'B', 'EXTRA', 'ID'], array_map(static function ($sorter) {
            return $sorter->getAttributeAlias();
        }, array_values($result->getSorters()->getAll())));
    }

    /**
     * A completely empty main read still yields templates and is not read again by mapper preparation.
     *
     * @return void
     */
    public function testEmptyMainReadStillProducesTemplates() : void
    {
        $this->source($this->events, []);
        $this->source($this->types, [['ID' => '10', 'NAME' => 'Type', 'REPORT' => '219']]);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '5']]);
        $result = $this->read($this->request());
        $this->assertSame(1, $result->countRows());
        $this->assertSame('Type', $result->getCellValue('B__NAME', 0));
        $this->assertNull($result->getCellValue('ID', 0));
        $this->assertSame(1, $this->reads[$this->events->getId()]);
    }

    /**
     * No eligible source types must not be turned into rows by filter-to-column mapping.
     *
     * @return void
     */
    public function testEmptyTemplateSourceAndBeyondLastPage() : void
    {
        $this->source($this->events, []);
        $this->source($this->types, []);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '5']]);
        $result = $this->read($this->request()->setRowsLimit(2)->setRowsOffset(10));
        $this->assertSame(0, $result->countRows());
        $this->assertSame(0, $result->countRowsInDataSource());
        $this->assertFalse($result->isPaged());
        $this->assertSame(10, $result->getRowsOffset());
    }

    /**
     * Aggregated requests are rejected before any source is read.
     *
     * @return void
     */
    public function testRejectsAggregatedRequests() : void
    {
        $sheet = $this->request();
        $sheet->getAggregations()->addFromString('A');
        $this->expectException(ActionRuntimeError::class);
        $this->expectExceptionMessage('aggregations or footer totals');
        $this->read($sheet);
    }

    /**
     * A populated joined result can be sliced at or beyond its last page without losing its total.
     *
     * @return void
     */
    public function testLastAndBeyondLastPageKeepJoinedTotal() : void
    {
        $this->source($this->events, []);
        $this->source($this->types, [['ID' => '10', 'NAME' => 'Type', 'REPORT' => '219']]);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '8'], ['A' => '219', 'EXTRA' => '5']]);
        $last = $this->read($this->request()->setRowsLimit(1)->setRowsOffset(1));
        $this->assertSame(2, $last->countRowsInDataSource());
        $this->assertSame(['8'], $last->getColumnValues('EXTRA'));
        $this->assertFalse($last->isPaged());
        $beyond = $this->read($this->request()->setRowsLimit(1)->setRowsOffset(2));
        $this->assertSame(0, $beyond->countRows());
        $this->assertSame(2, $beyond->countRowsInDataSource());
        $this->assertFalse($beyond->isPaged());
    }

    /**
     * Collection handles renamed key columns and preserves already-populated related values.
     *
     * @return void
     */
    public function testRelatedCollectionUsesNamedKeysAndPreservesValues() : void
    {
        $this->source($this->types, [['ID' => '10', 'NAME' => 'Read label', 'REPORT' => '219']]);
        $sheet = DataSheetFactory::createFromObject($this->events);
        $sheet->getColumns()->addFromExpression('B', 'type_key');
        $sheet->getColumns()->addFromExpression('B__NAME');
        $sheet->getColumns()->addFromExpression('ID');
        $sheet->addRows([
            ['ID' => 'existing', 'type_key' => '10', 'B__NAME' => 'Original label'],
            ['ID' => null, 'type_key' => '10', 'B__NAME' => null]
        ]);
        (new ReflectionMethod(ReadData::class, 'reloadMissingRelatedColumns'))->invoke($this->action(), $sheet, new MarkdownLogBook('Related keys'));
        $this->assertSame(['Original label', 'Read label'], $sheet->getColumnValues('B__NAME'));
        $this->assertSame(['existing', null], $sheet->getColumnValues('ID'));
        $this->assertSame(1, $this->reads[$this->types->getId()]);
    }

    /**
     * Footer totals are rejected rather than returning pre-join aggregates.
     *
     * @return void
     */
    public function testRejectsFooterTotals() : void
    {
        $sheet = $this->request();
        $sheet->getColumns()->get('NAME')->importUxonObject(new UxonObject(['totals' => [['aggregator' => 'COUNT']]]));
        $this->expectException(ActionRuntimeError::class);
        $this->expectExceptionMessage('aggregations or footer totals');
        $this->read($sheet);
    }

    /**
     * Joined reads leave the caller's rows, projection, filters, sorters and paging untouched.
     *
     * @return void
     */
    public function testJoinedReadWorksOnAnIndependentCopy() : void
    {
        $this->source($this->events, []);
        $this->source($this->types, [['ID' => '10', 'NAME' => 'Type', 'REPORT' => '219']]);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '5'], ['A' => '219', 'EXTRA' => '8']]);
        $sheet = $this->request()->setRowsLimit(1)->setRowsOffset(1);
        $sheet->addRow(['NAME' => 'Caller data'], false, false);
        $sheet->setCounterForRowsInDataSource(9);
        $before = $sheet->exportUxonObject()->toArray();
        $filters = $sheet->getFilters();
        $column = $sheet->getColumns()->get('NAME');

        $result = $this->read($sheet);

        $this->assertNotSame($sheet, $result);
        $this->assertSame($before, $sheet->exportUxonObject()->toArray());
        $this->assertSame($filters, $sheet->getFilters());
        $this->assertSame($column, $sheet->getColumns()->get('NAME'));
        $this->assertSame(9, $sheet->countRowsInDataSource());
        $this->assertSame(1, $result->countRows());
        $this->assertSame(2, $result->countRowsInDataSource());
        $this->assertSame(['8'], $result->getColumnValues('EXTRA'));
    }

    /**
     * Preparation and unpaged reading must not leak mutations when a source fails.
     *
     * @return void
     */
    public function testFailedJoinedReadLeavesCallerUntouched() : void
    {
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) {
            if ($event->getDataSheet()->getMetaObject()->isExactly($this->events)) {
                throw new \exface\Core\Exceptions\RuntimeException('Fixture source read failed.');
            }
        });
        $sheet = $this->request()->setRowsLimit(2)->setRowsOffset(3);
        $sheet->addRow(['NAME' => 'Caller data'], false, false);
        $before = $sheet->exportUxonObject()->toArray();

        $this->expectException(\exface\Core\Exceptions\RuntimeException::class);
        $this->expectExceptionMessage('Fixture source read failed.');
        try {
            $this->read($sheet);
        } finally {
            $this->assertSame($before, $sheet->exportUxonObject()->toArray());
        }
    }

    /**
     * Fixed filters are applied only after copying, never transiently on the caller's sheet.
     *
     * @return void
     */
    public function testFixedFiltersOnlyAffectTheWorkingCopy() : void
    {
        $this->source($this->events, []);
        $this->source($this->types, [
            ['ID' => '10', 'NAME' => 'Wanted', 'REPORT' => '219'],
            ['ID' => '20', 'NAME' => 'Other report', 'REPORT' => '220']
        ]);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '5'], ['A' => '220', 'EXTRA' => '8']]);
        $sheet = $this->request();
        $sheet->getFilters()->removeAll();
        $filters = $sheet->getFilters();
        $before = $sheet->exportUxonObject()->toArray();
        $observedMainRead = false;
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) use ($sheet, $filters, $before, &$observedMainRead) {
            if ($event->getDataSheet()->getMetaObject()->isExactly($this->events)) {
                $observedMainRead = true;
                $this->assertNotSame($sheet, $event->getDataSheet());
                $this->assertSame($filters, $sheet->getFilters());
                $this->assertSame($before, $sheet->exportUxonObject()->toArray());
            }
        });
        $action = $this->action();
        $action->importUxonObject(new UxonObject([
            'filters' => ['operator' => 'AND', 'conditions' => [['expression' => 'A', 'comparator' => '==', 'value' => '219']]]
        ]));

        $result = (new ReflectionMethod(ReadData::class, 'readWithJoins'))->invoke($action, $sheet, new MarkdownLogBook('Fixed filters'), $this->joinsUxon);

        $this->assertTrue($observedMainRead);
        $this->assertSame(['219'], $result->getColumnValues('A'));
        $this->assertTrue($result->getFilters()->isEmpty());
        $this->assertSame($before, $sheet->exportUxonObject()->toArray());
    }

    /**
     * Fixed action filters constrain template reads but do not become request/context filters.
     *
     * @return void
     */
    public function testPerformUsesFixedFiltersAndRestoresRequestFilters() : void
    {
        $this->source($this->events, []);
        $this->source($this->types, [
            ['ID' => '10', 'NAME' => 'Wanted', 'REPORT' => '219'],
            ['ID' => '20', 'NAME' => 'Other report', 'REPORT' => '220']
        ]);
        $this->source($this->locations, [['A' => '219', 'EXTRA' => '5'], ['A' => '220', 'EXTRA' => '8']]);
        $widget = WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
            'widget_type' => 'DataTable',
            'object_alias' => $this->events->getAliasWithNamespace()
        ]));
        $action = $this->action($widget);
        $action->setMetaObject($this->events);
        $action->importUxonObject(new UxonObject([
            'name' => 'Joined read fixture',
            'result_message_text' => '%number% rows',
            'update_filter_context' => false,
            'filters' => ['operator' => 'AND', 'conditions' => [['expression' => 'A', 'comparator' => '==', 'value' => '219']]]
        ]));
        $sheet = $this->request();
        $sheet->getFilters()->removeAll();
        $task = TaskFactory::createFromDataSheet($sheet);
        $result = (new ReflectionMethod(ReadData::class, 'perform'))->invoke($action, $task, new DataTransaction(new DataManager($this->workbench)));
        $data = $result->getData();
        $this->assertSame(1, $data->countRows());
        $this->assertSame(['219'], $data->getColumnValues('A'));
        $this->assertTrue($data->getFilters()->isEmpty());
        $this->assertTrue($sheet->getFilters()->isEmpty());
    }
}
