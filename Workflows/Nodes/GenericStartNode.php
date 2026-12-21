<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\NodeShapeDataType;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Interfaces\Workflows\StartNodeInterface;

/**
 * A placeholder for nodes, that start a workflow - e.g. triggered by an action, a schedule or an incoming request.
 * 
 * Start nodes are drawn pointed to the right like an arrow. Edges may only lead out of a start node: the 
 * graph validation rejects edges leading into it. By default, a start node has a single out-port `out` 
 * on the right.
 * 
 * Like all generic nodes, this prototype does not perform any logic and accepts any other UXON property.
 * Use it to sketch the UXON model of a real start node prototype.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Ticket created",
 *     "type_name": "OnDataCreated",
 *     "icon": "play",
 *     "color": "#4caf50",
 *     "object_alias": "my.App.TICKET"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericStartNode extends GenericNode implements StartNodeInterface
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
        return 'Start';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getShapeDefault()
     */
    protected function getShapeDefault() : string
    {
        return NodeShapeDataType::START;
    }
    
    /**
     * Start nodes only have an out-port by default
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getPortsDefaultUxon()
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject([
            ['alias' => 'out', 'direction' => GraphPortInterface::DIRECTION_OUT, 'position' => GraphPortInterface::POSITION_RIGHT]
        ]);
    }
}
