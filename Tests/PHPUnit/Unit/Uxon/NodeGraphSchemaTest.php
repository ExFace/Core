<?php

namespace exface\Core\Tests\PHPUnit\Unit\Uxon;

use exface\Core\CommonLogic\Workbench;
use exface\Core\CommonLogic\Workflows\AbstractGraphEdge;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;
use exface\Core\CommonLogic\Workflows\AbstractNodeGraph;
use exface\Core\Uxon\NodeGraphSchema;
use exface\Core\Uxon\UxonSchema;
use exface\Core\Workflows\Edges\GenericEdge;
use exface\Core\Workflows\GenericNodeGraph;
use exface\Core\Workflows\Nodes\GenericNode;
use exface\Core\Workflows\Nodes\GroupNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the schema of node graphs: properties managed by the NodeEditor must not be suggested.
 */
class NodeGraphSchemaTest extends TestCase
{
    /**
     * @return array<string, array{string, string[]}>
     */
    public static function prototypeProvider() : array
    {
        return [
            'node' => [GenericNode::class, AbstractGraphNode::COMMON_PROPERTIES],
            'group node' => [GroupNode::class, AbstractGraphNode::COMMON_PROPERTIES],
            'edge' => [GenericEdge::class, AbstractGraphEdge::COMMON_PROPERTIES],
            'graph' => [GenericNodeGraph::class, AbstractNodeGraph::COMMON_PROPERTIES],
        ];
    }
    
    /**
     * Nodes, edges and graphs must be handled by the node graph schema when found via the generic schema.
     */
    #[DataProvider('prototypeProvider')]
    public function testGenericSchemaDelegatesToNodeGraphSchema(string $prototypeClass) : void
    {
        $schema = (new UxonSchema(new Workbench()))->getSchemaForClass('\\' . $prototypeClass);
        
        self::assertInstanceOf(NodeGraphSchema::class, $schema);
    }
    
    /**
     * Name and description are separate inputs, the rest is managed by the NodeEditor.
     */
    #[DataProvider('prototypeProvider')]
    public function testHidesPropertiesManagedByNodeEditor(string $prototypeClass, array $expected) : void
    {
        $hidden = $this->createSchemaExposingHiddenProperties()->hidden('\\' . $prototypeClass);
        
        self::assertEqualsCanonicalizing($expected, $hidden);
        self::assertContains('name', $hidden);
        self::assertContains('description', $hidden);
        self::assertContains('attributes', $hidden);
        self::assertContains('diagram', $hidden);
    }
    
    /**
     * Other prototypes must not lose any suggestions.
     */
    public function testHidesNothingForOtherPrototypes() : void
    {
        self::assertSame([], $this->createSchemaExposingHiddenProperties()->hidden('\\' . \stdClass::class));
    }
    
    protected function createSchemaExposingHiddenProperties() : NodeGraphSchema
    {
        return new class(new Workbench()) extends NodeGraphSchema {
            public function hidden(string $prototypeClass) : array
            {
                return $this->getPropertiesHidden($prototypeClass);
            }
        };
    }
}
