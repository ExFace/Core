<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractCollectorNode;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Workflows\Ports\GenericPort;

/**
 * The start of every iteration of a loop - one data row (or item) enters the loop here.
 * 
 * Every loop has exactly one start node. It is pinned to the left edge of the loop and connected to
 * the in-port of the loop automatically, so users never add it themselves. Nodes inside the loop
 * connect to its out-port `item` to get the current item.
 * 
 * @author Andrej Kabachnik
 *
 */
class StartLoopNode extends AbstractGraphNode
{
    /**
     * Alias of the in-port of the loop, that the start node is connected to
     */
    const LOOP_PORT_IN = 'in';
    
    /**
     * The ports of the start node are fixed - the editor sends them back, but they are not imported
     */
    const READ_ONLY_PROPERTIES = [...AbstractGraphNode::READ_ONLY_PROPERTIES, 'ports', 'icon', 'icon_set', 'color'];
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getTypeName()
     */
    public function getTypeName() : string
    {
        return 'Start loop';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return 'play-circle-o';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getColor()
     */
    public function getColor() : ?string
    {
        return AbstractCollectorNode::COLOR;
    }
    
    /**
     * The start node has a single out-port: the in-port of the loop is connected to it automatically
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getPorts()
     */
    public function getPorts() : array
    {
        return [
            new GenericPort($this, new UxonObject([
                'alias' => 'item',
                'direction' => GraphPortInterface::DIRECTION_OUT,
                'position' => GraphPortInterface::POSITION_RIGHT
            ]))
        ];
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::isGroup()
     */
    public function isGroup() : bool
    {
        return false;
    }
    
    /**
     * The start node is just an icon: its meaning is given by the loop it belongs to
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::isIconOnly()
     */
    public function isIconOnly() : bool
    {
        return true;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getPinnedSide()
     */
    public function getPinnedSide() : ?string
    {
        return self::PINNED_LEFT;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getPinnedPortAlias()
     */
    public function getPinnedPortAlias() : ?string
    {
        return self::LOOP_PORT_IN;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        return new UxonObject();
    }
}
