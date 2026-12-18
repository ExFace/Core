<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\DataManager;
use exface\Core\CommonLogic\DataSheets\DataSheet;
use exface\Core\CommonLogic\DataTransaction;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Events\DataSheet\OnUpdateDataEvent;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Facades\AbstractHttpFacade\Middleware\NodeEditorApi;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers the action effects returned by the NodeEditor API after saving.
 */
class NodeEditorApiEffectsTest extends TestCase
{
    /**
     * Every written object is reported once - including those written indirectly - while reads are ignored
     * and the observation ends with the save.
     *
     * @return void
     */
    public function testSaveReturnsEffectsForAllWrittenObjects() : void
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'node-editor-effects-test']);
        $nodes = new DataSheet($this->createObject($workbench, 'NODE'));
        $edges = new DataSheet($this->createObject($workbench, 'EDGE'));
        $others = new DataSheet($this->createObject($workbench, 'OTHER'));
        $transaction = new DataTransaction(new DataManager($workbench));
        $events = $workbench->eventManager();
        
        $facade = $this->createMock(AbstractAjaxFacade::class);
        $facade->method('getWorkbench')->willReturn($workbench);
        $api = new NodeEditorApi($facade);
        
        $result = (new ReflectionMethod(NodeEditorApi::class, 'trackEffects'))->invoke($api, function() use ($events, $nodes, $edges, $others, $transaction) {
            $events->dispatch(new OnCreateDataEvent($nodes, $transaction, 2));
            $events->dispatch(new OnUpdateDataEvent($nodes, $transaction, 1));
            $events->dispatch(new OnReadDataEvent($others, 5));
            $events->dispatch(new OnCreateDataEvent($edges, $transaction, 1));
            return new UxonObject(['nodes' => []]);
        });
        
        $this->assertEquals(
            [
                ['name' => '', 'effected_object' => 'test.App.NODE', 'handles_changes' => false],
                ['name' => '', 'effected_object' => 'test.App.EDGE', 'handles_changes' => false]
            ],
            $result->getProperty('effects')->toArray()
        );
        $this->assertSame([], $events->getListeners(OnCreateDataEvent::getEventName()));
    }
    
    /**
     * @param Workbench $workbench
     * @param string $alias
     * @return MetaObject
     */
    protected function createObject(Workbench $workbench, string $alias) : MetaObject
    {
        $object = new MetaObject(new Model($workbench));
        $object->setAlias($alias);
        $object->setNamespace('test.App');
        return $object;
    }
}
