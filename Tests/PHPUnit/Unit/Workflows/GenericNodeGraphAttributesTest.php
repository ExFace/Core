<?php
namespace exface\Core\Tests\PHPUnit\Unit\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\WorkflowFactory;
use exface\Core\Workflows\GenericNodeGraph;
use exface\Core\Workflows\Nodes\GroupNode;
use PHPUnit\Framework\TestCase;

/**
 * Covers how the GenericNodeGraph merges editor `attributes` into node, edge and graph models and how it detects
 * real changes before saving.
 * 
 * The rules: editor-owned fields from `attributes` win, while diagram data, group membership and edge
 * connections always come from the model itself, so unrelated draft changes in the editor are preserved.
 * 
 * NOTE: the apply-methods are protected, so they are called via a local subclass. Loading and saving
 * via DataSheets needs the metamodel and is not covered here.
 */
class GenericNodeGraphAttributesTest extends TestCase
{
    /**
     * Editor fields from attributes win, while diagram and group membership of the model are kept.
     * 
     * @return void
     */
    public function testNodeAttributesWinButDiagramAndGroupAreKept() : void
    {
        $result = $this->createGraph()->applyNode(new UxonObject([
            'alias' => 'old',
            'name' => 'Old name',
            'group_parent_alias' => 'moved_into_group',
            'diagram' => ['x' => 300, 'y' => 40],
            'attributes' => [
                'UID' => '0x01',
                'ALIAS' => 'new',
                'NAME' => 'New name',
                'DESCRIPTION' => 'From editor',
                'PARENT_ALIAS' => 'stale_group',
                'DIAGRAM_UXON' => '{"x":0,"y":0}'
            ]
        ]))->toArray();
        $this->assertSame('new', $result['alias']);
        $this->assertSame('New name', $result['name']);
        $this->assertSame('From editor', $result['description']);
        $this->assertSame('moved_into_group', $result['group_parent_alias']);
        $this->assertSame(['x' => 300, 'y' => 40], $result['diagram']);
    }
    
    /**
     * The configuration from the editor replaces the prototype-specific properties completely - removed
     * properties disappear, nested properties like port aliases survive.
     * 
     * @return void
     */
    public function testNodeConfigFromAttributesReplacesPrototypeConfig() : void
    {
        $result = $this->createGraph()->applyNode(new UxonObject([
            'alias' => 'a',
            'icon' => 'user',
            'color' => '#ff0000',
            'attributes' => [
                'CONFIG_UXON' => '{"color":"#00ff00","ports":[{"alias":"in","direction":"in"}],"alias":"ignored"}',
                'PROTOTYPE_PATH' => 'exface/core/Workflows/Nodes/GroupNode.php'
            ]
        ]))->toArray();
        $this->assertArrayNotHasKey('icon', $result);
        $this->assertSame('#00ff00', $result['color']);
        $this->assertSame('in', $result['ports'][0]['alias']);
        $this->assertSame('a', $result['alias'], 'Common properties inside the configuration are ignored');
        $this->assertSame('exface/core/Workflows/Nodes/GroupNode.php', $result['class']);
    }
    
    /**
     * An empty alias in the attributes (e.g. of a cloned node) does not remove the alias of the model.
     * 
     * @return void
     */
    public function testEmptyAliasInAttributesKeepsModelAlias() : void
    {
        $result = $this->createGraph()->applyNode(new UxonObject([
            'alias' => 'keep_me',
            'attributes' => ['ALIAS' => '', 'NAME' => 'X']
        ]))->toArray();
        $this->assertSame('keep_me', $result['alias']);
    }
    
    /**
     * Edge attributes never change, which nodes and ports an edge connects.
     * 
     * @return void
     */
    public function testEdgeAttributesKeepConnections() : void
    {
        $result = $this->createGraph()->applyEdge(new UxonObject([
            'from_node_alias' => 'a',
            'from_port_alias' => 'out',
            'to_node_alias' => 'b',
            'to_port_alias' => 'in',
            'attributes' => ['NAME' => 'yes', 'CONFIG_UXON' => '{"line":"dotted"}', 'FROM_NODE' => '0x99']
        ]))->toArray();
        $this->assertSame('yes', $result['name']);
        $this->assertSame('dotted', $result['line']);
        $this->assertSame('a', $result['from_node_alias']);
        $this->assertSame('b', $result['to_node_alias']);
    }
    
    /**
     * The graph configuration from the editor replaces templates, but never the diagram of the editor.
     * 
     * @return void
     */
    public function testGraphConfigFromAttributesKeepsDiagram() : void
    {
        $result = $this->createGraph()->applyGraph(new UxonObject([
            'name' => 'Old',
            'diagram' => ['zoom' => 2],
            'templates_for_nodes' => [['group_name' => 'Old group', 'nodes' => []]],
            'nodes' => [['alias' => 'a']],
            'attributes' => [
                'NAME' => 'New',
                'CONFIG_UXON' => '{"diagram":{"zoom":1},"templates_for_nodes":[{"group_name":"New group","nodes":[{"name":"Tpl"}]}]}'
            ]
        ]))->toArray();
        $this->assertSame('New', $result['name']);
        $this->assertSame(['zoom' => 2], $result['diagram']);
        $this->assertSame('New group', $result['templates_for_nodes'][0]['group_name']);
        $this->assertSame('Tpl', $result['templates_for_nodes'][0]['nodes'][0]['name']);
        $this->assertSame([['alias' => 'a']], $result['nodes']);
    }
    
    /**
     * Only real changes count: JSON key order, NULL vs. empty strings and path case are no changes.
     * 
     * @return void
     */
    public function testRowChangeDetection() : void
    {
        $db = [
            'NAME' => 'A',
            'DESCRIPTION' => null,
            'CONFIG_UXON' => '{"icon":"user","ports":[{"alias":"in"}]}',
            'PROTOTYPE_PATH' => 'exface/core/Workflows/Nodes/GenericNode.php'
        ];
        $same = [
            'NAME' => 'A',
            'DESCRIPTION' => '',
            'CONFIG_UXON' => '{"ports":[{"alias":"in"}],"icon":"user"}',
            'PROTOTYPE_PATH' => 'exface/Core/Workflows/Nodes/GenericNode.php'
        ];
        $this->assertFalse(GenericNodeGraph::isRowChanged($same, $db));
        $this->assertTrue(GenericNodeGraph::isRowChanged(array_merge($same, ['NAME' => 'B']), $db));
        $this->assertTrue(GenericNodeGraph::isRowChanged(array_merge($same, ['DESCRIPTION' => 'x']), $db));
        $this->assertTrue(GenericNodeGraph::isRowChanged(array_merge($same, ['CONFIG_UXON' => '{"icon":"user","ports":[{"alias":"out"}]}']), $db));
        // The order of list items (e.g. ports) is meaningful, value types are compared strictly
        $twoPorts = ['CONFIG_UXON' => '{"ports":[{"alias":"in"},{"alias":"out"}]}'];
        $this->assertTrue(GenericNodeGraph::isRowChanged(['CONFIG_UXON' => '{"ports":[{"alias":"out"},{"alias":"in"}]}'], $twoPorts));
        $this->assertTrue(GenericNodeGraph::isRowChanged(['CONFIG_UXON' => '{"width":1}'], ['CONFIG_UXON' => '{"width":"1"}']));
        // Invalid JSON is compared as text instead of being treated as "no change"
        $this->assertTrue(GenericNodeGraph::isRowChanged(['CONFIG_UXON' => '{broken'], ['CONFIG_UXON' => '{other']));
    }
    
    /**
     * Prototype paths are vendor-relative with a lowercase composer package name.
     * 
     * @return void
     */
    public function testPrototypePath() : void
    {
        $this->assertSame('exface/core/Workflows/Nodes/GroupNode.php', WorkflowFactory::getPrototypePath('\\' . GroupNode::class));
    }
    
    /**
     * Creates a graph without storage, that exposes the attribute merging logic
     * 
     * @return GenericNodeGraph
     */
    private function createGraph() : GenericNodeGraph
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'GenericNodeGraphAttributesTest',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        return new class($workbench) extends GenericNodeGraph {
            public function applyNode(UxonObject $uxon) : UxonObject { return $this->applyNodeAttributes($uxon); }
            public function applyEdge(UxonObject $uxon) : UxonObject { return $this->applyEdgeAttributes($uxon); }
            public function applyGraph(UxonObject $uxon) : UxonObject { return $this->applyGraphAttributes($uxon); }
        };
    }
}
