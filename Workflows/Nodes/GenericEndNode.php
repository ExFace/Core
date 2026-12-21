<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\NodeShapeDataType;
use exface\Core\Interfaces\Workflows\EndNodeInterface;
use exface\Core\Interfaces\Workflows\GraphPortInterface;

/**
 * A placeholder for nodes, that end a workflow - e.g. by showing a message or returning a result.
 * 
 * End nodes are drawn pointed to the left. Edges may only lead into an end node: the graph validation 
 * rejects edges starting at it. By default, an end node has a single in-port `in` on the left.
 * 
 * Like all generic nodes, this prototype does not perform any logic and accepts any other UXON property.
 * Use it to sketch the UXON model of a real end node prototype.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Show result",
 *     "type_name": "EndWithMessage",
 *     "icon": "stop",
 *     "color": "#f44336",
 *     "message": "All tickets processed"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericEndNode extends GenericNode implements EndNodeInterface
{
    /**
     * The shape is defined by the node type - it is not suggested in the UXON editor
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getUxonPropertiesHidden()
     */
    public static function getUxonPropertiesHidden() : array
    {
        return array_merge(parent::getUxonPropertiesHidden(), ['shape']);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getTypeNameDefault()
     */
    protected function getTypeNameDefault() : string
    {
        return 'End';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getShapeDefault()
     */
    protected function getShapeDefault() : string
    {
        return NodeShapeDataType::END;
    }
    
    /**
     * End nodes only have an in-port by default
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getPortsDefaultUxon()
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject([
            ['alias' => 'in', 'direction' => GraphPortInterface::DIRECTION_IN, 'position' => GraphPortInterface::POSITION_LEFT]
        ]);
    }
}
