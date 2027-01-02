<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\Model\Behaviors\StateMachineState;
use exface\Core\CommonLogic\Selectors\BehaviorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\CommonLogic\Workflows\GraphLayoutRules;
use exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph;
use exface\Core\CommonLogic\Workflows\AbstractCoreWorkflow;
use exface\Core\CommonLogic\Workflows\NodeEditorOptions;
use exface\Core\Factories\WorkflowFactory;
use exface\Core\Workflows\GenericWorkflow;
use exface\Core\DataTypes\NodeShapeDataType;
use exface\Core\Factories\FormulaFactory;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Workflows\Edges\ActionEdge;
use exface\Core\Workflows\Edges\GenericEdge;
use exface\Core\Workflows\Implications\CommunicationImplication;
use exface\Core\Workflows\Implications\LockImplication;
use exface\Core\Workflows\Nodes\StateMachineStateNode;
use exface\Core\Workflows\StateMachineBehaviorGraph;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Converting the configuration of a StateMachineBehavior into a graph and back - without a model database.
 * 
 * The storage access of the graph is replaced by fixtures (see `TestStateMachineBehaviorGraph`).
 */
class StateMachineBehaviorGraphTest extends TestCase
{
    const BEHAVIOR_UID = '0x11f100000000000000000000000000aa';
    
    const ACTION_UID = '0x11f100000000000000000000000000bb';
    
    private ?Workbench $workbench = null;
    
    /**
     * States become nodes with an in-port and an out-port per transition. Named transitions become dashed
     * edges with the name, action transitions become action edges, plain transitions edges without name.
     * Plain self-transitions and transitions to unknown states are not drawn.
     * 
     * @return void
     */
    public function testStatesAndTransitionsBecomeNodesAndEdges() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        
        $nodes = [];
        foreach ($graph->getNodes() as $node) {
            $this->assertInstanceOf(StateMachineStateNode::class, $node);
            $nodes[(string) $node->getAlias()] = $node;
        }
        $this->assertEquals(['10', '20', '90', '99'], array_map('strval', array_keys($nodes)));
        $this->assertSame('New', $nodes['10']->getName());
        $this->assertSame(NodeShapeDataType::START, $nodes['10']->getShape(), 'The default state is the start state');
        $this->assertSame(NodeShapeDataType::RECT, $nodes['20']->getShape());
        $this->assertSame(NodeShapeDataType::END, $nodes['90']->getShape());
        
        $ports = array_map(function($port) { return $port->getAlias(); }, $nodes['20']->getPorts());
        $this->assertSame(['in', 'to_90', 'to_99'], $ports, 'The plain self-transition 20 > 20 gets no port');
        
        $edges = [];
        foreach ($graph->getEdges() as $edge) {
            $edges[$edge->getFromNodeAlias() . '>' . $edge->getToNodeAlias()] = $edge;
        }
        $this->assertSame(['10>20', '20>90', '20>99', '99>10'], array_keys($edges), 'The transition to unknown state 55 is skipped');
        
        $this->assertInstanceOf(ActionEdge::class, $edges['10>20']);
        $this->assertSame('Approve', $edges['10>20']->getName());
        $this->assertSame('my.App.ApproveDialog', $edges['10>20']->getActionAlias());
        $this->assertSame(self::ACTION_UID, $edges['10>20']->getActionUid());
        
        $this->assertInstanceOf(GenericEdge::class, $edges['20>90']);
        $this->assertFalse($edges['20>90']->isEditable(), 'Transitions are part of their state');
        $this->assertFalse($graph->exportUxonObject()->getProperty('edges')->toArray()[2]['editable'] ?? true);
        $this->assertSame('Close', $edges['20>90']->getName());
        $this->assertSame(GraphEdgeInterface::LINE_DASHED, $edges['20>90']->getLine());
        $this->assertSame('to_90', $edges['20>90']->getFromPortAlias());
        $this->assertSame('in', $edges['20>90']->getToPortAlias());
        
        $this->assertSame('in', $edges['99>10']->getToPortAlias(), 'Legacy transition lists produce plain edges');
        $this->assertNull($edges['99>10']->getName());
    }
    
    /**
     * Notifications of a state become communication implications, all locks are summarized in one implication
     * 
     * @return void
     */
    public function testStateRestrictionsBecomeImplications() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        $implications = $graph->getNode('20')->getImplications();
        
        $this->assertCount(2, $implications);
        $this->assertInstanceOf(CommunicationImplication::class, $implications[0]);
        $this->assertSame('notification_1', $implications[0]->getAlias());
        $this->assertInstanceOf(LockImplication::class, $implications[1]);
        $this->assertSame([], $graph->getNode('99')->getImplications());
    }
    
    /**
     * A roundtrip through the editor keeps the configuration of the behavior. Only the positions are added
     * to `_diagram` and the order of the stored properties is kept.
     * 
     * @return void
     */
    public function testEditorRoundtripOnlyAddsDiagram() : void
    {
        $config = $this->getBehaviorConfig();
        $graph = $this->loadGraph($config);
        
        $model = $graph->exportUxonObject()->toArray();
        foreach ($model['nodes'] as $i => $node) {
            if ($node['alias'] === '20') {
                $model['nodes'][$i]['diagram'] = ['x' => 100, 'y' => 50];
            }
        }
        $graph->update(new UxonObject($model));
        
        $stored = $graph->callBuildConfigForStorage(new UxonObject($config))->toArray();
        $expected = $config;
        $expected['_diagram'] = ['nodes' => ['20' => ['x' => 100, 'y' => 50]]];
        $this->assertSame(array_keys($expected), array_keys($stored));
        $this->assertEquals($expected, $stored);
        
        // The diagram is applied again when loading the stored configuration
        $reloaded = $this->loadGraph($stored);
        $this->assertSame(['x' => 100, 'y' => 50], $reloaded->getNode('20')->getDiagram()->toArray());
    }
    
    /**
     * Renaming an action in the editor of an action edge renames it in all transitions
     * 
     * @return void
     */
    public function testRenamedActionIsRenamedInTransitions() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        
        $model = $graph->exportUxonObject()->toArray();
        foreach ($model['edges'] as $i => $edge) {
            if (($edge['action_alias'] ?? null) !== null) {
                $model['edges'][$i]['attributes']['ALIAS'] = 'ReleaseDialog';
            }
        }
        $graph->update(new UxonObject($model));
        
        $stored = $graph->callBuildConfigForStorage(new UxonObject($this->getBehaviorConfig()))->toArray();
        $this->assertSame('my.App.ReleaseDialog', $stored['states']['10']['transitions']['20']);
    }
    
    /**
     * States, that lead to no other state, are end states unless `end_state` is set explicitly
     * 
     * @return void
     */
    public function testEndStatesAreDetectedFromTransitions() : void
    {
        $this->assertTrue(StateMachineState::isEndStateByTransitions([], 100), 'Empty transitions');
        $this->assertTrue(StateMachineState::isEndStateByTransitions(['100' => ''], 100), 'Plain self-transition');
        $this->assertTrue(StateMachineState::isEndStateByTransitions(['100' => 'my.App.Edit'], '100'), 'Self-transition with action');
        $this->assertTrue(StateMachineState::isEndStateByTransitions([100], 100), 'Legacy list with self-transition');
        $this->assertFalse(StateMachineState::isEndStateByTransitions(null, 100), 'Unrestricted transitions');
        $this->assertFalse(StateMachineState::isEndStateByTransitions(['100' => '', '10' => ''], 100));
        $this->assertFalse(StateMachineState::isEndStateByTransitions([10], 100), 'Legacy list');
        
        $config = $this->getBehaviorConfig();
        $config['states']['90'] = ['name' => 'Closed', 'transitions' => ['90' => '']];
        $config['states']['99']['end_state'] = false;
        $config['states']['99']['transitions'] = [];
        $graph = $this->loadGraph($config);
        $this->assertSame(NodeShapeDataType::END, $graph->getNode('90')->getShape());
        $this->assertSame(NodeShapeDataType::RECT, $graph->getNode('99')->getShape(), 'Explicit end_state: false wins');
    }
    
    /**
     * The state machine needs its own layout: start/end states in separate columns and edges kept apart.
     * Only rules differing from the defaults are exported for the editor.
     * 
     * @return void
     */
    public function testLayoutRulesAreExportedForTheEditor() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        $this->assertSame([
            'start_nodes_first' => true,
            'end_nodes_last' => true,
            'port_order' => 'by_position',
            'avoid_edge_overlaps' => true
        ], $graph->exportUxonObject()->getProperty('layout')->toArray());
        $this->assertTrue((new GraphLayoutRules())->exportUxonObject()->isEmpty(), 'Default rules are not exported');
        
        // The layout is read-only: sending it back from the editor does not break the graph
        $graph->update($graph->exportUxonObject());
        $this->assertCount(4, $graph->getNodes());
    }
    
    /**
     * Behavior graphs do not let users add or delete anything, as everything is derived from the behavior
     * configuration - only options differing from the defaults are exported.
     * 
     * @return void
     */
    public function testEditorOptionsAreExportedForTheEditor() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        $this->assertSame([
            'draw_edges' => false,
            'delete_edges' => false,
            'add_nodes' => false,
            'delete_nodes' => false,
            'render_graph_on_change' => true
        ], $graph->exportUxonObject()->getProperty('editor_options')->toArray());
        
        $options = $graph->getEditorOptions();
        $this->assertFalse($options->isAddNodesAllowed());
        $this->assertTrue($options->isRenderGraphOnChange());
        $this->assertTrue((new NodeEditorOptions())->exportUxonObject()->isEmpty(), 'Default options are not exported');
        $this->assertTrue((new NodeEditorOptions())->isDrawEdgesAllowed(), 'Everything is allowed by default');
    }
    
    /**
     * Abstract prototypes cannot be instantiated: the factory creates an empty graph of a concrete prototype
     * for them - e.g. to get the editor buttons.
     * 
     * @return void
     */
    public function testFactoryCreatesEmptyGraphsOfConcretePrototypes() : void
    {
        $workbench = $this->getWorkbench();
        $this->assertInstanceOf(StateMachineBehaviorGraph::class, WorkflowFactory::createEmptyNodeGraph($workbench, AbstractBehaviorGraph::class));
        $this->assertInstanceOf(GenericWorkflow::class, WorkflowFactory::createEmptyNodeGraph($workbench, AbstractCoreWorkflow::class));
        $this->assertInstanceOf(StateMachineBehaviorGraph::class, WorkflowFactory::createNodeGraph($workbench, '\\' . StateMachineBehaviorGraph::class));
    }
    
    /**
     * The graph decides if an edge is editable and the editor sends this flag back with every edge: generic edges
     * keep it, action edges derive it from their action.
     * 
     * @return void
     */
    public function testEditableFlagOfEdgesSurvivesRoundtrip() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        $graph->update($graph->exportUxonObject());
        foreach ($graph->getEdges() as $edge) {
            $this->assertSame($edge instanceof ActionEdge, $edge->isEditable(), 'Only action edges with a model are editable');
        }
        
        $edge = new GenericEdge($graph, new UxonObject(['from_node_alias' => '10', 'from_port_alias' => 'to_20', 'to_node_alias' => '20', 'to_port_alias' => 'in', 'editable' => false]));
        $this->assertFalse($edge->isEditable());
        $this->assertFalse($edge->exportUxonObject()->getProperty('editable'));
        $this->assertTrue((new GenericEdge($graph))->isEditable());
    }
    
    /**
     * The graph property dialog shows the whole configuration incl. `states`. Changing the states there rebuilds
     * the nodes, while later changes of nodes still win over the (then outdated) configuration in the attributes.
     * 
     * @return void
     */
    public function testStatesChangedInPropertyDialogRebuildTheGraph() : void
    {
        $graph = $this->loadGraph($this->getBehaviorConfig());
        $model = $graph->exportUxonObject()->toArray();
        $attrConfig = json_decode($model['attributes']['CONFIG_UXON'], true);
        $this->assertArrayHasKey('states', $attrConfig, 'The dialog gets the complete configuration');
        
        // Change a state in the dialog
        $attrConfig['states']['10']['name'] = 'Draft';
        $attrConfig['states']['10']['transitions']['90'] = 'Skip';
        $model['attributes']['CONFIG_UXON'] = json_encode($attrConfig);
        $graph->update(new UxonObject($model));
        $this->assertSame('Draft', $graph->getNode('10')->getName());
        $this->assertSame(['in', 'to_20', 'to_55', 'to_90'], array_map(function($p) { return $p->getAlias(); }, $graph->getNode('10')->getPorts()));
        
        // Change a node afterwards - the attributes were synchronized, so the node wins
        $model = $graph->exportUxonObject()->toArray();
        foreach ($model['nodes'] as $i => $node) {
            if ((string) $node['alias'] === '20') {
                $model['nodes'][$i]['state']['name'] = 'Released';
            }
        }
        $graph->update(new UxonObject($model));
        $this->assertSame('Released', $graph->getNode('20')->getName());
        $this->assertSame('Draft', $graph->getNode('10')->getName());
        $stored = $graph->callBuildConfigForStorage(new UxonObject($this->getBehaviorConfig()))->toArray();
        $this->assertSame('Released', $stored['states']['20']['name']);
        $this->assertSame('Skip', $stored['states']['10']['transitions']['90']);
    }
    
    /**
     * `IsA()` decides, if a behavior can be shown as a graph
     * 
     * @return void
     */
    public function testIsAFormula() : void
    {
        $isA = function(string $args) {
            return FormulaFactory::createFromString($this->getWorkbench(), '=IsA(' . $args . ')')->evaluate();
        };
        $interface = "'exface/Core/Interfaces/Workflows/NodeGraphImplementationInterface'";
        
        $this->assertTrue($isA("'exface/core/Behaviors/StateMachineBehavior.php', " . $interface));
        $this->assertFalse($isA("'exface/core/Behaviors/TimeStampingBehavior.php', " . $interface));
        $this->assertTrue($isA("'exface/Core/Actions/ShowDialog', 'exface/Core/Actions/ShowWidget'"));
        $this->assertFalse($isA("'exface/core/Behaviors/NotExistingBehavior.php', " . $interface));
        $this->assertFalse($isA("'', " . $interface));
    }
    
    /**
     * 
     * @return array
     */
    private function getBehaviorConfig() : array
    {
        return [
            'state_attribute_alias' => 'STATUS',
            'default_state' => 10,
            'states' => [
                '10' => [
                    'name' => 'New',
                    'transitions' => ['20' => 'my.App.ApproveDialog', '55' => 'Unknown']
                ],
                '20' => [
                    'name' => 'Approved',
                    'disable_delete' => true,
                    'notifications' => [['channel' => 'exface.Core.NOTIFICATION', 'title' => 'Approved']],
                    'transitions' => ['20' => '', '90' => 'Close', '99' => '']
                ],
                '90' => [
                    'name' => 'Closed',
                    'end_state' => true
                ],
                '99' => [
                    'name' => 'Cancelled',
                    'transitions' => [10]
                ]
            ],
            'show_state_as_dropdown' => true
        ];
    }
    
    /**
     * 
     * @param array $config
     * @return TestStateMachineBehaviorGraph
     */
    private function loadGraph(array $config) : TestStateMachineBehaviorGraph
    {
        $workbench = $this->getWorkbench();
        TestStateMachineBehaviorGraph::$behaviorRow = [
            'UID' => self::BEHAVIOR_UID,
            'MODIFIED_ON' => '2026-01-01 00:00:00',
            'NAME' => 'Status',
            'DESCRIPTION' => null,
            'OBJECT' => '0x11f100000000000000000000000000cc',
            'BEHAVIOR' => 'exface/core/Behaviors/StateMachineBehavior.php',
            'APP' => '0x31000000000000000000000000000000',
            'CONFIG_UXON' => json_encode($config)
        ];
        TestStateMachineBehaviorGraph::$actionRows = [[
            'UID' => self::ACTION_UID,
            'MODIFIED_ON' => '2026-01-01 00:00:00',
            'NAME' => 'Approve',
            'ALIAS' => 'ApproveDialog',
            'ALIAS_WITH_NS' => 'my.App.ApproveDialog',
            'APP' => '0x11f100000000000000000000000000dd',
            'OBJECT' => '0x11f100000000000000000000000000cc',
            'ACTION_PROTOTYPE' => 'exface/core/Actions/ShowDialog.php',
            'SHORT_DESCRIPTION' => null,
            'DOCS' => null,
            'USE_IN_OBJECT_BASKET_FLAG' => 0,
            'CONFIG_UXON' => '{"icon":"check"}'
        ]];
        return new TestStateMachineBehaviorGraph($workbench, new BehaviorSelector($workbench, self::BEHAVIOR_UID));
    }
    
    /**
     * 
     * @return Workbench
     */
    private function getWorkbench() : Workbench
    {
        if ($this->workbench === null) {
            $this->workbench = new Workbench([
                'SERVER.INSTALLATION_NAME' => 'StateMachineBehaviorGraphTest',
                'DEBUG.LIVE_CLASS_AUTOLOADER' => false
            ]);
            // Errors and type names are translated: use a fixed locale, that does not need a started workbench
            $app = $this->workbench->getCoreApp();
            (new ReflectionProperty(App::class, 'translator'))->setValue($app, $app->getTranslator('en_US'));
        }
        return $this->workbench;
    }
}

/**
 * State machine graph reading the behavior and its actions from fixtures instead of the model database
 */
class TestStateMachineBehaviorGraph extends StateMachineBehaviorGraph
{
    public static array $behaviorRow = [];
    
    public static array $actionRows = [];
    
    /**
     * 
     * @param UxonObject $storedConfig
     * @return UxonObject
     */
    public function callBuildConfigForStorage(UxonObject $storedConfig) : UxonObject
    {
        return $this->buildConfigForStorage($storedConfig);
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::readBehaviorRow()
     */
    protected function readBehaviorRow(string $uid) : ?array
    {
        return static::$behaviorRow;
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::readActionRows()
     */
    protected function readActionRows(array $aliases, array $uids = []) : array
    {
        $result = ['aliases' => [], 'uids' => []];
        foreach (static::$actionRows as $row) {
            $result['aliases'][mb_strtolower($row['ALIAS_WITH_NS'])] = $row;
            $result['uids'][$row['UID']] = $row;
        }
        return $result;
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::getSystemAttributeAliases()
     */
    protected function getSystemAttributeAliases(string $objectAlias) : array
    {
        return ['UID', 'MODIFIED_ON'];
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph::getAction()
     */
    protected function getAction(string $actionAlias)
    {
        return null;
    }
}
