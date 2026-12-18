<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\UxonMapError;
use exface\Core\Workflows\Edges\GenericEdge;
use exface\Core\Workflows\GenericNodeGraph;
use exface\Core\Workflows\Nodes\GenericNode;
use exface\Core\Workflows\Nodes\GroupNode;
use PHPUnit\Framework\TestCase;

/**
 * Generic nodes and edges are placeholders to sketch new prototypes, so they must accept and keep any UXON
 * property - even if they do not interpret it.
 */
class GenericNodeAnyPropertyTest extends TestCase
{
    /**
     * Unknown properties of a node survive the import and are exported with the prototype configuration,
     * while the known ones are still interpreted.
     * 
     * @return void
     */
    public function testNodeKeepsUnknownProperties() : void
    {
        $node = new GenericNode($this->createGraph(), new UxonObject([
            'class' => '\\' . GenericNode::class,
            'alias' => 'read_tickets',
            'type_name' => 'CallWebservice',
            'color' => '#9e9e9e',
            'url' => 'tickets/list',
            'method' => 'GET',
            'parameters' => ['' => '', 'limit' => 10],
            'is_group' => true
        ]));
        
        $this->assertSame('CallWebservice', $node->getTypeName());
        $this->assertSame('#9e9e9e', $node->getColor());
        
        $config = $node->exportUxonConfig()->toArray();
        $this->assertSame('tickets/list', $config['url']);
        $this->assertSame('GET', $config['method']);
        $this->assertSame(['' => '', 'limit' => 10], $config['parameters']);
        $this->assertSame('#9e9e9e', $config['color']);
        $this->assertArrayNotHasKey('is_group', $config, 'Read-only properties are not custom properties');
        $this->assertArrayNotHasKey('class', $config);
        
        $exported = $node->exportUxonObject()->toArray();
        $this->assertSame('tickets/list', $exported['url']);
        $this->assertSame('read_tickets', $exported['alias']);
    }
    
    /**
     * Unknown properties of an edge survive the import and are exported with the prototype configuration.
     * 
     * @return void
     */
    public function testEdgeKeepsUnknownProperties() : void
    {
        $edge = new GenericEdge($this->createGraph(), new UxonObject([
            'from_node_alias' => 'a',
            'to_node_alias' => 'b',
            'line' => 'dashed',
            'condition' => ['attribute_alias' => 'STATUS', 'value' => 'open']
        ]));
        
        $this->assertSame('dashed', $edge->getLine());
        $config = $edge->exportUxonConfig()->toArray();
        $this->assertSame('dashed', $config['line']);
        $this->assertSame(['attribute_alias' => 'STATUS', 'value' => 'open'], $config['condition']);
        $this->assertSame('b', $edge->exportUxonObject()->toArray()['to_node_alias']);
    }
    
    /**
     * Real prototypes stay strict - they must not silently ignore unknown properties.
     * 
     * @return void
     */
    public function testRealPrototypesRejectUnknownProperties() : void
    {
        $this->expectException(UxonMapError::class);
        new GroupNode($this->createGraph(), new UxonObject(['alias' => 'g', 'url' => 'tickets/list']));
    }
    
    /**
     * Creates a graph without storage
     * 
     * @return GenericNodeGraph
     */
    private function createGraph() : GenericNodeGraph
    {
        return new GenericNodeGraph(new Workbench([
            'SERVER.INSTALLATION_NAME' => 'GenericNodeAnyPropertyTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]));
    }
}
