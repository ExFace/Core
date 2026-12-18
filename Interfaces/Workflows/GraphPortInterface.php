<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\Interfaces\iCanBeConvertedToUxon;

/**
 * Common interface for ports - the points on the border of a node, that edges can connect to
 * 
 * Regular ports can only be connected from the outside of their node. Gates (see `GraphGateInterface`) are
 * special ports of groups, that can be connected from both sides of the border of the group.
 * 
 * @author Andrej Kabachnik
 *
 */
interface GraphPortInterface extends iCanBeConvertedToUxon
{
    const DIRECTION_IN = 'in';
    const DIRECTION_OUT = 'out';
    
    const POSITION_LEFT = 'left';
    const POSITION_RIGHT = 'right';
    const POSITION_TOP = 'top';
    const POSITION_BOTTOM = 'bottom';
    
    /**
     * @return GraphNodeInterface
     */
    public function getNode() : GraphNodeInterface;
    
    /**
     * Returns the alias of the port - unique within its node
     * 
     * @return string
     */
    public function getAlias() : string;
    
    /**
     * Returns the human-readable name of the port (shown as tooltip or label)
     * 
     * @return string
     */
    public function getName() : string;
    
    /**
     * @return string|NULL
     */
    public function getDescription() : ?string;
    
    /**
     * Returns the side of the node, the port is placed on: left, right, top or bottom
     * 
     * @return string
     */
    public function getPosition() : string;
    
    /**
     * Returns `in` for ports, that edges can lead to, or `out` for ports, that edges can start from
     * 
     * @return string
     */
    public function getDirection() : string;
    
    /**
     * @return bool
     */
    public function isIn() : bool;
    
    /**
     * @return bool
     */
    public function isOut() : bool;
}
