<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\Model\App;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\CommonLogic\Workflows\AbstractNodeGraph;
use exface\Core\CommonLogic\Workflows\NodeTemplateGroup;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Workflows\EndNodeInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Interfaces\Workflows\StartNodeInterface;
use exface\Core\Workflows\Nodes\GenericEndNode;
use exface\Core\Workflows\Nodes\GenericStartNode;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers the storage-independent structure of node graphs: aliases, validation, templates and UXON round trips.
 * 
 * Uses a minimal graph fixture without storage, so no database is required.
 */
class NodeGraphStructureTest extends TestCase
{
    /**
     * Missing aliases are generated from node names - unique, transliterated and not starting with a digit.
     * 
     * @return void
     */
    public function testMissingAliasesAreGeneratedUniquely() : void
    {
        $graph = $this->createGraph([
            'nodes' => [
                ['name' => 'Review ticket'],
                ['name' => 'Review ticket'],
                ['name' => '42'],
                ['name' => 'Prüfen'],
                ['alias' => 'fixed', 'name' => 'Fixed']
            ]
        ]);
        $aliases = array_map(function($node) { return $node->getAlias(); }, $graph->getNodes());
        $this->assertSame(['review_ticket', 'review_ticket_2', 'node_42', 'prufen', 'fixed'], $aliases);
    }
    
    /**
     * Rendering a new node gives it an alias, that is not used in the graph yet.
     * 
     * @return void
     */
    public function testRenderNodeGeneratesAliasUnusedInGraph() : void
    {
        $graph = $this->createGraph(['nodes' => [['name' => 'Fix']]]);
        $node = $graph->renderNode(new UxonObject(['name' => 'Fix']));
        $this->assertSame('fix_2', $node->getAlias());
        $this->assertCount(1, $graph->getNodes());
    }
    
    /**
     * A valid graph with nested groups and edges between out- and in-ports passes validation.
     * 
     * @return void
     */
    public function testValidGraphPassesValidation() : void
    {
        $graph = $this->createGraph([
            'nodes' => [
                ['class' => '\\exface\\Core\\Workflows\\Nodes\\GroupNode', 'alias' => 'outer'],
                ['class' => '\\exface\\Core\\Workflows\\Nodes\\GroupNode', 'alias' => 'inner', 'group_parent_alias' => 'outer'],
                ['alias' => 'a', 'group_parent_alias' => 'inner'],
                ['alias' => 'b']
            ],
            'edges' => [
                ['from_node_alias' => 'a', 'from_port_alias' => 'out', 'to_node_alias' => 'b', 'to_port_alias' => 'in']
            ]
        ]);
        $this->assertSame($graph, $graph->validate());
    }
    
    /**
     * Generic nodes are rounded by default. A configured shape is stored with the node, the default is not.
     * 
     * @return void
     */
    public function testGenericNodeShape() : void
    {
        $graph = $this->createGraph([
            'nodes' => [
                ['alias' => 'a'],
                ['alias' => 'b', 'shape' => 'start']
            ]
        ]);
        $this->assertSame('rounded', $graph->getNode('a')->getShape());
        $this->assertArrayNotHasKey('shape', $graph->getNode('a')->exportUxonConfig()->toArray());
        $this->assertSame('start', $graph->getNode('b')->getShape());
        $this->assertSame('start', $graph->getNode('b')->exportUxonConfig()->getProperty('shape'));
        $this->expectException(DataTypeCastingError::class);
        $graph->getNode('a')->setShape('diamond');
    }
    
    /**
     * Start and end nodes are pointed, have a single default port and cannot be connected backwards.
     * 
     * @return void
     */
    public function testStartAndEndNodes() : void
    {
        $nodes = [
            ['class' => '\\' . GenericStartNode::class, 'alias' => 'start'],
            ['alias' => 'step'],
            ['class' => '\\' . GenericEndNode::class, 'alias' => 'end']
        ];
        $graph = $this->createGraph([
            'nodes' => $nodes,
            'edges' => [
                ['from_node_alias' => 'start', 'from_port_alias' => 'out', 'to_node_alias' => 'step', 'to_port_alias' => 'in'],
                ['from_node_alias' => 'step', 'from_port_alias' => 'out', 'to_node_alias' => 'end', 'to_port_alias' => 'in']
            ]
        ]);
        $this->assertSame($graph, $graph->validate());
        
        $start = $graph->getNode('start');
        $this->assertInstanceOf(StartNodeInterface::class, $start);
        $this->assertSame(['out'], array_map(function($port) { return $port->getAlias(); }, $start->getPorts()));
        $this->assertSame('start', $start->exportUxonObject()->getProperty('shape'), 'The editor gets the default shape');
        $this->assertFalse($start->exportUxonConfig()->hasProperty('shape'), 'The default shape is not stored');
        
        $end = $graph->getNode('end');
        $this->assertInstanceOf(EndNodeInterface::class, $end);
        $this->assertSame(['in'], array_map(function($port) { return $port->getAlias(); }, $end->getPorts()));
        $this->assertSame('end', $end->exportUxonObject()->getProperty('shape'));
        
        // An end node with an out-port still cannot have successors
        $nodes[2]['ports'] = [['alias' => 'in', 'direction' => 'in'], ['alias' => 'out', 'direction' => 'out']];
        $graph = $this->createGraph([
            'nodes' => $nodes,
            'edges' => [['from_node_alias' => 'end', 'from_port_alias' => 'out', 'to_node_alias' => 'step', 'to_port_alias' => 'in']]
        ]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * A generic group is a placeholder group: its type, icon and ports are fully configurable and it can contain nodes.
     * 
     * @return void
     */
    public function testGenericGroupNodeIsConfigurablePlaceholderGroup() : void
    {
        $graph = $this->createGraph([
            'nodes' => [
                ['class' => '\\exface\\Core\\Workflows\\Nodes\\GenericGroupNode', 'alias' => 'default_group'],
                [
                    'class' => '\\exface\\Core\\Workflows\\Nodes\\GenericGroupNode',
                    'alias' => 'loop',
                    'type_name' => 'For each data row',
                    'icon' => 'repeat',
                    'color' => '#ff9800',
                    'gates' => [
                        ['alias' => 'in', 'direction' => 'in', 'position' => 'left'],
                        ['alias' => 'out', 'direction' => 'out', 'position' => 'right']
                    ]
                ],
                ['alias' => 'a', 'group_parent_alias' => 'loop']
            ]
        ]);
        $this->assertSame($graph, $graph->validate());
        
        $default = $graph->getNode('default_group');
        $this->assertTrue($default->isGroup());
        $this->assertSame('Generic group', $default->getTypeName());
        $this->assertSame([], $default->getPorts());
        
        $loop = $graph->getNode('loop');
        $this->assertTrue($loop->isGroup());
        $this->assertSame('For each data row', $loop->getTypeName());
        $this->assertSame('repeat', $loop->getIcon());
        $this->assertCount(2, $loop->getPorts());
        $this->assertTrue($loop->exportUxonObject()->getProperty('is_group'));
    }
    
    /**
     * Two nodes must not share an alias.
     * 
     * @return void
     */
    public function testDuplicateAliasIsRejected() : void
    {
        $graph = $this->createGraph(['nodes' => [['alias' => 'a'], ['alias' => 'a']]]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * Aliases differing only in case are duplicates too - most SQL collations would reject them anyway.
     * 
     * @return void
     */
    public function testDuplicateAliasIsCaseInsensitive() : void
    {
        $graph = $this->createGraph(['nodes' => [['alias' => 'Review'], ['alias' => 'review']]]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * Edges must lead from an out-port to an in-port.
     * 
     * @return void
     */
    public function testEdgeFromInPortIsRejected() : void
    {
        $graph = $this->createGraph([
            'nodes' => [['alias' => 'a'], ['alias' => 'b']],
            'edges' => [['from_node_alias' => 'a', 'from_port_alias' => 'in', 'to_node_alias' => 'b', 'to_port_alias' => 'in']]
        ]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * Edges must reference existing ports.
     * 
     * @return void
     */
    public function testEdgeToMissingPortIsRejected() : void
    {
        $graph = $this->createGraph([
            'nodes' => [['alias' => 'a'], ['alias' => 'b']],
            'edges' => [['from_node_alias' => 'a', 'from_port_alias' => 'out', 'to_node_alias' => 'b', 'to_port_alias' => 'missing']]
        ]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * Only group nodes can contain other nodes.
     * 
     * @return void
     */
    public function testNonGroupParentIsRejected() : void
    {
        $graph = $this->createGraph(['nodes' => [['alias' => 'a'], ['alias' => 'b', 'group_parent_alias' => 'a']]]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * Groups must not contain themselves - directly or indirectly.
     * 
     * @return void
     */
    public function testGroupCycleIsRejected() : void
    {
        $graph = $this->createGraph([
            'nodes' => [
                ['class' => '\\exface\\Core\\Workflows\\Nodes\\GroupNode', 'alias' => 'g1', 'group_parent_alias' => 'g2'],
                ['class' => '\\exface\\Core\\Workflows\\Nodes\\GroupNode', 'alias' => 'g2', 'group_parent_alias' => 'g1']
            ]
        ]);
        $this->expectException(NodeGraphValidationError::class);
        $graph->validate();
    }
    
    /**
     * Exporting and re-importing a graph yields the same model - including default ports and edge styles.
     * Read-only properties for the editor (e.g. `type_caption`) are exported, but ignored when importing.
     * 
     * @return void
     */
    public function testUxonRoundTrip() : void
    {
        $graph = $this->createGraph([
            'name' => 'Round trip',
            'diagram' => ['zoom' => 2],
            'nodes' => [
                ['alias' => 'a', 'name' => 'A', 'icon' => 'user', 'diagram' => ['x' => 10, 'y' => 20]],
                ['alias' => 'b', 'name' => 'B', 'ports' => [['alias' => 'in', 'direction' => 'in'], ['alias' => 'no', 'direction' => 'out', 'position' => 'bottom']]]
            ],
            'edges' => [
                ['from_node_alias' => 'a', 'from_port_alias' => 'out', 'to_node_alias' => 'b', 'to_port_alias' => 'in', 'line' => 'dashed', 'name' => 'next']
            ]
        ]);
        $exported = $graph->exportUxonObject()->toArray();
        $nodeA = $exported['nodes'][0];
        $this->assertSame(['in', 'out'], array_column($nodeA['ports'], 'alias'), 'Generic nodes get default ports');
        $this->assertSame(['x' => 10, 'y' => 20], $nodeA['diagram']);
        $this->assertNotEmpty($nodeA['type_caption'], 'The type caption is exported for the editor even if no type_name is set');
        $this->assertSame('dashed', $exported['edges'][0]['line']);
        
        $reimported = $this->createGraph($exported)->exportUxonObject()->toArray();
        $this->assertEquals($exported, $reimported);
    }
    
    /**
     * Node templates must not carry instance data like alias, attributes, group or position.
     * 
     * @return void
     */
    public function testNodeTemplateStripsInstanceData() : void
    {
        $graph = $this->createGraph([
            'nodes' => [
                ['class' => '\\exface\\Core\\Workflows\\Nodes\\GroupNode', 'alias' => 'g'],
                ['alias' => 'a', 'name' => 'Review', 'icon' => 'user', 'group_parent_alias' => 'g', 'attributes' => ['UID' => '0x01'], 'diagram' => ['x' => 1, 'y' => 2, 'width' => 120]]
            ]
        ]);
        $graph->addNodeTemplate($graph->getNode('a'), 'Mine');
        $graph->addNodeTemplate($graph->getNode('a'), 'mine');
        $groups = $graph->getNodeTemplateGroups();
        $this->assertCount(2, $groups, 'Templates with the same group name (case-insensitive) end up in the same group');
        $userGroup = $groups[1];
        $this->assertTrue($userGroup->isUserDefined());
        $this->assertCount(2, $userGroup->getNodes());
        $template = $userGroup->getNodes()[0]->toArray();
        $this->assertSame('Review', $template['name']);
        $this->assertSame('user', $template['icon']);
        $this->assertArrayNotHasKey('alias', $template);
        $this->assertArrayNotHasKey('attributes', $template);
        $this->assertArrayNotHasKey('group_parent_alias', $template);
        $this->assertSame(['width' => 120], $template['diagram']);
        $this->assertSame('Mine', $graph->exportUxonObject()->toArray()['templates_for_nodes'][0]['group_name']);
    }
    
    /**
     * Creates a minimal in-memory graph without storage
     * 
     * @param array $uxon
     * @return NodeGraphInterface
     */
    private function createGraph(array $uxon) : NodeGraphInterface
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'NodeGraphStructureTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        $app = $workbench->getCoreApp();
        (new ReflectionProperty(App::class, 'translator'))->setValue($app, $app->getTranslator('en_US'));
        $graph = new class($workbench) extends AbstractNodeGraph {
            protected function getNodeTemplateGroupsBuiltIn() : array { return [new NodeTemplateGroup(new UxonObject(['group_name' => 'Built-in', 'nodes' => []]))]; }
            public function isNew() : bool { return true; }
            public function getVersion() : ?string { return null; }
            public function getAliasWithNamespace() : ?string { return null; }
            public function getAliasWithNamespaceAndVersion() : ?string { return null; }
            public function getButtonToEditGraph() : ?UxonObject { return null; }
            public function getButtonToEditNode() : ?UxonObject { return null; }
            public function getButtonToEditEdge() : ?UxonObject { return null; }
            public function save(?DataTransactionInterface $transaction = null) : NodeGraphInterface { return $this; }
            public function reload() : NodeGraphInterface { return $this; }
        };
        return $graph->update(new UxonObject($uxon));
    }
}