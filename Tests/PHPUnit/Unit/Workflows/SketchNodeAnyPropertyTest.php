<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\UxonMapError;
use exface\Core\Workflows\Edges\GenericEdge;
use exface\Core\Workflows\Edges\SketchEdge;
use exface\Core\Workflows\SketchGraph;
use exface\Core\Workflows\Nodes\SketchNode;
use exface\Core\Workflows\Nodes\GroupNode;
use PHPUnit\Framework\TestCase;

/**
 * Sketch nodes and edges are placeholders to sketch new prototypes, so they must accept and keep any UXON
 * property - even if they do not interpret it.
 */
class SketchNodeAnyPropertyTest extends TestCase
{
    /**
     * Unknown properties of a node survive the import and are exported with the prototype configuration,
     * while the known ones are still interpreted.
     * 
     * @return void
     */
    public function testNodeKeepsUnknownProperties() : void
    {
        $node = new SketchNode($this->createGraph(), new UxonObject([
            'class' => '\\' . SketchNode::class,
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
        $edge = new SketchEdge($this->createGraph(), new UxonObject([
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
     * The generic edge is a regular prototype: it rejects unknown properties, but code can still set its look.
     * 
     * @return void
     */
    public function testGenericEdgeRejectsUnknownProperties() : void
    {
        $edge = new GenericEdge($this->createGraph(), new UxonObject(['from_node_alias' => 'a', 'to_node_alias' => 'b']));
        $edge->setColor('#c0392b')->setLine('dotted');
        $this->assertSame('#c0392b', $edge->exportUxonConfig()->toArray()['color']);
        $this->assertSame('dotted', $edge->getLine());
        
        $this->expectException(UxonMapError::class);
        new GenericEdge($this->createGraph(), new UxonObject(['condition' => ['attribute_alias' => 'STATUS']]));
    }
    
    /**
     * Creates a graph without storage
     * 
     * @return SketchGraph
     */
    private function createGraph() : SketchGraph
    {
        return new SketchGraph(new Workbench([
            'SERVER.INSTALLATION_NAME' => 'SketchNodeAnyPropertyTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]));
    }
}
