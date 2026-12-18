<?php
namespace exface\Core\Uxon;

use exface\Core\CommonLogic\Workflows\AbstractGraphEdge;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;
use exface\Core\CommonLogic\Workflows\AbstractNodeGraph;

/**
 * UXON-schema class for node graphs, their nodes and edges - e.g. workflows edited in the NodeEditor.
 * 
 * The properties common to all graphs, nodes and edges (name, description, aliases, attributes, diagram, etc.)
 * are managed by the NodeEditor and its own inputs. They are not meant to be edited in the UXON editor,
 * so this schema does not suggest them. Only the prototype-specific configuration remains.
 * 
 * Hiding a property here only affects autosuggest. It is still documented, can be set in UXON of
 * code-defined graphs and is still imported.
 * 
 * @see UxonSchema for general information.
 * @see AbstractNodeGraph::COMMON_PROPERTIES
 * @see AbstractGraphNode::COMMON_PROPERTIES
 * @see AbstractGraphEdge::COMMON_PROPERTIES
 * 
 * @author Andrej Kabachnik
 *
 */
class NodeGraphSchema extends UxonSchema
{
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Uxon\UxonSchema::getPropertiesHidden()
     */
    protected function getPropertiesHidden(string $prototypeClass) : array
    {
        switch (true) {
            case is_a($prototypeClass, AbstractGraphNode::class, true):
                return $prototypeClass::getUxonPropertiesHidden();
            case is_a($prototypeClass, AbstractGraphEdge::class, true):
                return AbstractGraphEdge::COMMON_PROPERTIES;
            case is_a($prototypeClass, AbstractNodeGraph::class, true):
                return AbstractNodeGraph::COMMON_PROPERTIES;
        }
        return [];
    }
}
