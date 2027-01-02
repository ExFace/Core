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
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Checks, that ReadData only saves its filters in the window filter context if the task does not opt out.
 * 
 * Persisting the context itself needs a started workbench and is not covered here.
 */
class ReadDataFilterContextTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $object;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'read-filter-context-test']);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($this->workbench, new Model($this->workbench));
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->object = MetaObjectFactory::createTemporary($this->workbench, 'Filter context fixture', '', DummyQueryBuilder::class, $connection);
        foreach (['ID', 'NAME'] as $alias) {
            MetaObjectFactory::addAttributeTemporary($this->object, $alias, $alias, $alias);
        }
        $this->object->setUidAttributeAlias('ID');
        
        // Answer reads in-memory, so no data source is needed
        $this->workbench->eventManager()->addListener(OnBeforeReadDataEvent::getEventName(), function (OnBeforeReadDataEvent $event) {
            $sheet = $event->getDataSheet();
            if ($event->isPreventRead() || ! $sheet->getMetaObject()->isExactly($this->object)) {
                return;
            }
            $sheet->setFresh(true);
            $event->preventRead(true);
            $this->workbench->eventManager()->dispatch(new OnReadDataEvent($sheet, $event->getLimit(), $event->getOffset(), 0));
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
     * A task with `skip_filter_context` must not write its filters (e.g. `UID IN (...)`) to the context.
     *
     * @return void
     */
    public function testSkipFilterContextParameterLeavesContextUnchanged() : void
    {
        $task = $this->task('u1,u2');
        $task->setParameter(ReadData::TASK_PARAM_SKIP_FILTER_CONTEXT, '1');
        $this->assertSame([], $this->perform($task));
    }

    /**
     * Regular reads keep updating the filter context.
     *
     * @return void
     */
    public function testRegularReadUpdatesContext() : void
    {
        $this->assertSame(['ID'], $this->perform($this->task('u1,u2')));
    }

    /**
     * A falsy parameter value does not opt out.
     *
     * @return void
     */
    public function testFalsySkipParameterStillUpdatesContext() : void
    {
        $task = $this->task('u1,u2');
        $task->setParameter(ReadData::TASK_PARAM_SKIP_FILTER_CONTEXT, '0');
        $this->assertSame(['ID'], $this->perform($task));
    }

    /**
     * A non-scalar value (e.g. an array from a manipulated request) is ignored instead of breaking the read.
     *
     * @return void
     */
    public function testNonScalarSkipParameterIsIgnored() : void
    {
        $task = $this->task('u1,u2');
        $task->setParameter(ReadData::TASK_PARAM_SKIP_FILTER_CONTEXT, ['1']);
        $this->assertSame(['ID'], $this->perform($task));
    }

    /**
     * @param string $uids
     * @return TaskInterface
     */
    private function task(string $uids) : TaskInterface
    {
        $sheet = DataSheetFactory::createFromObject($this->object);
        $sheet->getColumns()->addFromExpression('ID');
        $sheet->getFilters()->addConditionFromString('ID', $uids, '[');
        return TaskFactory::createFromDataSheet($sheet);
    }

    /**
     * Performs a read and returns the filter expressions, that were passed to the filter context.
     * 
     * The real window context requires a started workbench (session, DB), so only the context
     * update itself is recorded here - the decision logic in perform() stays real.
     *
     * @param TaskInterface $task
     * @return string[]
     */
    private function perform(TaskInterface $task) : array
    {
        $widget = WidgetFactory::createFromUxon(UiPageFactory::createEmpty($this->workbench), new UxonObject([
            'widget_type' => 'DataTable',
            'object_alias' => $this->object->getAliasWithNamespace()
        ]));
        $action = new class($this->workbench->getCoreApp(), $widget) extends ReadData {
            public array $contextFilters = [];
            protected function updateFilterContext(\exface\Core\Interfaces\DataSheets\DataSheetInterface $data_sheet)
            {
                foreach ($data_sheet->getFilters()->getConditions() as $condition) {
                    $this->contextFilters[] = $condition->getExpression()->__toString();
                }
                return $this;
            }
        };
        $action->setMetaObject($this->object);
        $action->importUxonObject(new UxonObject([
            'name' => 'Filter context fixture',
            'result_message_text' => '%number% rows'
        ]));
        (new ReflectionMethod(ReadData::class, 'perform'))->invoke($action, $task, new DataTransaction(new DataManager($this->workbench)));
        return $action->contextFilters;
    }
}
