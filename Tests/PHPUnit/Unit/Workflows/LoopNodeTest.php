<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Workflows\GenericNodeGraph;
use exface\Core\Workflows\Nodes\GenericGroupNode;
use exface\Core\Workflows\Nodes\GenericLoopNode;
use exface\Core\Workflows\Ports\LoopGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the gates of loops and groups - the ports, that can be connected from inside the group too.
 */
class LoopNodeTest extends TestCase
{
    /**
     * Without any configuration a loop has a start, a result collector and a failure gate - each with
     * an icon depending on its purpose.
     * 
     * @return void
     */
    public function testDefaultLoopHasStartCollectorAndFailureGates() : void
    {
        $loop = new GenericLoopNode($this->createGraph(), new UxonObject(['alias' => 'loop']));
        $export = $loop->exportUxonObject()->toArray();
        
        $this->assertTrue($export['is_group']);
        $this->assertSame('loop', $export['group_kind']);
        $this->assertSame('repeat', $export['icon'], 'Loops have a default icon');
        $this->assertArrayNotHasKey('ports', $export, 'Loops have gates instead of ports');
        $this->assertSame(['in', 'result', 'failed'], array_column($export['gates'], 'alias'));
        $this->assertContainsOnlyInstancesOf(LoopGate::class, $loop->getPorts());
        $this->assertSame(['in' => 'play', 'result' => 'step-forward', 'failed' => 'exclamation-triangle'], $export['gate_icons']);
        $this->assertNull($loop->getPort('in')->getCollector(), 'Starts do not collect anything');
        $this->assertSame('last_value', $loop->getPort('result')->getCollector());
        $this->assertTrue($loop->getPort('failed')->isFailureGate());
    }
    
    /**
     * Collectors, results for zero iterations and icons are configured in the gates themselves. 
     * Icons come from the gate or from its purpose.
     * 
     * @return void
     */
    public function testCollectorsAndIconsAreConfiguredInTheGates() : void
    {
        $loop = new GenericLoopNode($this->createGraph(), new UxonObject([
            'alias' => 'loop',
            'gates' => [
                ['alias' => 'in', 'direction' => 'in'],
                ['alias' => 'count', 'direction' => 'out', 'collector' => 'count', 'value_if_empty' => -1, 'icon' => 'calculator'],
                ['alias' => 'rows', 'direction' => 'out', 'collector' => 'collect_rows'],
                ['alias' => 'custom', 'direction' => 'out', 'collector' => 'my_future_collector'],
                ['alias' => 'errors', 'direction' => 'out', 'collector' => 'failures']
            ]
        ]));
        
        $this->assertSame(-1, $loop->getPort('count')->getValueIfEmpty());
        $this->assertSame([], $loop->getPort('rows')->getValueIfEmpty(), 'Defaults of the collector are used');
        $this->assertSame('my_future_collector', $loop->getPort('custom')->getCollectorName(), 'Unknown collectors are kept for sketching');
        $this->assertTrue($loop->getPort('errors')->isFailureGate());
        $this->assertSame(
            ['in' => 'play', 'count' => 'calculator', 'rows' => 'list', 'custom' => 'cog', 'errors' => 'exclamation-triangle'], 
            $loop->exportUxonObject()->toArray()['gate_icons']
        );
        
        // Only the configuration is stored - default icons and values are derived from it
        $config = $loop->exportUxonConfig()->toArray();
        $this->assertSame(['alias' => 'count', 'direction' => 'out', 'position' => 'right', 'icon' => 'calculator', 'collector' => 'count', 'value_if_empty' => -1], $config['gates'][1]);
        $this->assertSame(['alias' => 'rows', 'direction' => 'out', 'position' => 'right', 'collector' => 'collect_rows'], $config['gates'][2]);
        $this->assertArrayNotHasKey('gate_icons', $config);
        $this->assertArrayNotHasKey('group_kind', $config);
    }
    
    /**
     * Groups only have gates: `ports` are rejected and not suggested in the UXON editor.
     * 
     * @return void
     */
    public function testGroupsHaveNoPorts() : void
    {
        $this->assertContains('ports', GenericGroupNode::getUxonPropertiesHidden());
        $this->expectException(NodeGraphValidationError::class);
        new GenericGroupNode($this->createGraph(), new UxonObject(['alias' => 'group', 'ports' => [['alias' => 'in', 'direction' => 'in']]]));
    }
    
    /**
     * What the editor sends back - including the read-only properties - is accepted and does not change the loop.
     * 
     * @return void
     */
    public function testEditorRoundTrip() : void
    {
        $graph = $this->createGraph();
        $loop = new GenericLoopNode($graph, new UxonObject(['alias' => 'loop', 'gates' => [['alias' => 'in', 'direction' => 'in'], ['alias' => 'result', 'direction' => 'out', 'collector' => 'count', 'value_if_empty' => null]]]));
        $copy = new GenericLoopNode($graph, $loop->exportUxonObject());
        
        $this->assertEquals($loop->exportUxonObject()->toArray(), $copy->exportUxonObject()->toArray());
        $this->assertEquals($loop->exportUxonConfig()->toArray(), $copy->exportUxonConfig()->toArray(), 'Defaults must not end up in the stored configuration');
    }
    
    /**
     * Edges may leave a loop's in-port and enter its out-port from inside - but only for nodes inside the loop.
     * 
     * @param array $edge
     * @param bool $valid
     * @return void
     */
    #[DataProvider('edgeProvider')]
    public function testInnerEdgesAreValidInsideTheLoopOnly(array $edge, bool $valid) : void
    {
        $graph = $this->createGraph();
        $graph->update(new UxonObject([
            'name' => 'Test',
            'nodes' => [
                ['class' => '\\' . GenericLoopNode::class, 'alias' => 'loop'],
                ['alias' => 'inside', 'group_parent_alias' => 'loop'],
                ['alias' => 'outside']
            ],
            'edges' => [array_merge(['from_port_alias' => 'out', 'to_port_alias' => 'in'], $edge)]
        ]));
        
        if (! $valid) {
            $this->expectException(NodeGraphValidationError::class);
        }
        $graph->validate();
        $this->addToAssertionCount(1);
    }
    
    /**
     * 
     * @return array
     */
    public static function edgeProvider() : array
    {
        return [
            'start of the loop to a member' => [['from_node_alias' => 'loop', 'from_port_alias' => 'in', 'to_node_alias' => 'inside'], true],
            'member to the result of the loop' => [['from_node_alias' => 'inside', 'to_node_alias' => 'loop', 'to_port_alias' => 'result'], true],
            'member to the failure gate' => [['from_node_alias' => 'inside', 'to_node_alias' => 'loop', 'to_port_alias' => 'failed'], true],
            'regular edge into the loop' => [['from_node_alias' => 'outside', 'to_node_alias' => 'loop'], true],
            'start of the loop to a node outside' => [['from_node_alias' => 'loop', 'from_port_alias' => 'in', 'to_node_alias' => 'outside'], false],
            'node outside to the result of the loop' => [['from_node_alias' => 'outside', 'to_node_alias' => 'loop', 'to_port_alias' => 'result'], false],
            'port of a simple node used backwards' => [['from_node_alias' => 'outside', 'from_port_alias' => 'in', 'to_node_alias' => 'inside'], false],
        ];
    }
    
    /**
     * Creates a graph without storage
     * 
     * @return GenericNodeGraph
     */
    private function createGraph() : GenericNodeGraph
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'LoopNodeTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        // The attribute syncing needs the metamodel: not relevant here
        return new class($workbench) extends GenericNodeGraph {
            protected function syncNodeAttributes(GraphNodeInterface $node) : GraphNodeInterface { return $node; }
            protected function syncEdgeAttributes(GraphEdgeInterface $edge) : GraphEdgeInterface { return $edge; }
            protected function syncGraphAttributes() : NodeGraphInterface { return $this; }
            protected function translate(string $key, array $placeholders = []) : string { return $key; }
        };
    }
}
