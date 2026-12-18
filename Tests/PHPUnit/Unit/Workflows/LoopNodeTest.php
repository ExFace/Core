<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Workflows\GenericNodeGraph;
use exface\Core\Workflows\Nodes\CountNode;
use exface\Core\Workflows\Nodes\GenericLoopNode;
use exface\Core\Workflows\Nodes\LastValueNode;
use exface\Core\Workflows\Nodes\StartLoopNode;
use PHPUnit\Framework\TestCase;

/**
 * Covers the built-in parts of loops: the start node, the collectors and what the loop tells the editor
 * about them.
 */
class LoopNodeTest extends TestCase
{
    /**
     * Without any configuration a loop needs a start node and a default collector for its result port - but 
     * none for the failure port.
     * 
     * @return void
     */
    public function testDefaultLoopRequiresStartAndOneCollector() : void
    {
        $export = (new GenericLoopNode($this->createGraph(), new UxonObject(['alias' => 'loop'])))->exportUxonObject()->toArray();
        
        $this->assertTrue($export['is_group']);
        $this->assertSame('loop', $export['group_kind']);
        $this->assertSame('repeat', $export['icon'], 'Loops have a default icon');
        $this->assertSame(['in', 'result', 'failed'], array_column($export['ports'], 'alias'));
        
        $members = $export['required_members'];
        $this->assertCount(2, $members);
        $this->assertSame('\\' . StartLoopNode::class, $members[0]['class']);
        $this->assertSame('\\' . LastValueNode::class, $members[1]['class']);
        $this->assertSame('result', $members[1]['output_port_alias']);
        $this->assertSame('Result', $members[1]['name']);
    }
    
    /**
     * A collector prototype can be selected per out-port. Only out-ports other than the failure port get one.
     * 
     * @return void
     */
    public function testConfiguredCollectorsAndFailurePort() : void
    {
        $loop = new GenericLoopNode($this->createGraph(), new UxonObject([
            'alias' => 'loop',
            'ports' => [
                ['alias' => 'in', 'direction' => 'in'],
                ['alias' => 'count', 'direction' => 'out'],
                ['alias' => 'rows', 'direction' => 'out'],
                ['alias' => 'errors', 'direction' => 'out', 'position' => 'bottom']
            ],
            'failure_port_alias' => 'errors',
            'collectors' => ['count' => ['class' => '\\' . CountNode::class, 'value_if_empty' => -1]]
        ]));
        
        $members = $loop->exportUxonObject()->toArray()['required_members'];
        $this->assertSame(['count', 'rows'], array_column(array_slice($members, 1), 'output_port_alias'));
        $this->assertSame('\\' . CountNode::class, $members[1]['class']);
        $this->assertSame(-1, $members[1]['value_if_empty']);
        $this->assertSame('\\' . LastValueNode::class, $members[2]['class']);
        
        // The loop configuration survives saving and loading
        $config = $loop->exportUxonConfig()->toArray();
        $this->assertSame('errors', $config['failure_port_alias']);
        $this->assertArrayHasKey('collectors', $config);
        $this->assertArrayNotHasKey('required_members', $config, 'Derived data is not part of the stored configuration');
        $this->assertArrayNotHasKey('group_kind', $config);
    }
    
    /**
     * The start node is pinned to the left, collectors to the right - both tell the editor to which
     * port of the loop they are connected. Read-only properties of the editor are ignored on import.
     * 
     * @return void
     */
    public function testPinnedNodes() : void
    {
        $graph = $this->createGraph();
        $start = (new StartLoopNode($graph, new UxonObject(['alias' => 's', 'pinned' => 'right', 'required_members' => []])))->exportUxonObject()->toArray();
        $this->assertSame('left', $start['pinned']);
        $this->assertTrue($start['icon_only'], 'The start node is only an icon');
        $this->assertSame('in', $start['pinned_port_alias']);
        $this->assertSame(['item'], array_column($start['ports'], 'alias'));
        
        $count = new CountNode($graph, new UxonObject(['alias' => 'c', 'output_port_alias' => 'total']));
        $export = $count->exportUxonObject()->toArray();
        $this->assertArrayNotHasKey('icon_only', $export, 'Collectors show their name and type');
        $this->assertSame('right', $export['pinned']);
        $this->assertSame('total', $export['pinned_port_alias']);
        $this->assertSame(['in'], array_column($export['ports'], 'alias'));
        $this->assertSame(0, $count->getValueIfEmpty(), 'A count of zero iterations is 0');
        $this->assertArrayNotHasKey('value_if_empty', $count->exportUxonConfig()->toArray(), 'Defaults are not stored');
        
        $this->assertNull((new LastValueNode($graph))->getValueIfEmpty());
        $configured = new LastValueNode($graph, new UxonObject(['value_if_empty' => 'nothing']));
        $this->assertSame('nothing', $configured->exportUxonConfig()->toArray()['value_if_empty']);
    }
    
    /**
     * What the editor sends back - including the read-only properties of the loop, its start node and
     * its collectors - must be accepted when the graph is updated and keep the built-in parts intact.
     * 
     * @return void
     */
    public function testEditorRoundTrip() : void
    {
        $graph = $this->createGraph();
        $loop = new GenericLoopNode($graph, new UxonObject(['alias' => 'loop', 'collectors' => ['result' => ['class' => '\\' . CountNode::class]]]));
        $start = new StartLoopNode($graph, new UxonObject(['alias' => 'start', 'group_parent_alias' => 'loop']));
        $count = new CountNode($graph, new UxonObject(['alias' => 'count', 'group_parent_alias' => 'loop', 'output_port_alias' => 'result', 'value_if_empty' => 5]));
        
        foreach ([$loop, $start, $count] as $node) {
            $class = get_class($node);
            $copy = new $class($graph, $node->exportUxonObject());
            $this->assertEquals($node->exportUxonObject()->toArray(), $copy->exportUxonObject()->toArray(), $class . ' changed on the way through the editor');
            $this->assertEquals($node->exportUxonConfig()->toArray(), $copy->exportUxonConfig()->toArray(), $class . ' stores different data after the editor');
        }
    }
    
    /**
     * Creates a graph without storage
     * 
     * @return GenericNodeGraph
     */
    private function createGraph() : GenericNodeGraph
    {
        return new GenericNodeGraph(new Workbench([
            'SERVER.INSTALLATION_NAME' => 'LoopNodeTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]));
    }
}
