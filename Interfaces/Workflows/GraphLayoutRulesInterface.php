<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\Interfaces\iCanBeConvertedToUxon;

/**
 * Rules for the automatic layout of a node graph in the NodeEditor
 * 
 * Each graph prototype returns its rules via `NodeGraphInterface::getLayoutRules()`. They are exported for the
 * editor as `layout` in the graph model and used whenever the editor arranges the graph automatically: when it is
 * opened without diagram information or when the user presses "Auto layout".
 * 
 * @author Andrej Kabachnik
 *
 */
interface GraphLayoutRulesInterface extends iCanBeConvertedToUxon
{
    const DIRECTION_LEFT_TO_RIGHT = 'LR';
    
    const DIRECTION_TOP_TO_BOTTOM = 'TB';
    
    const PORT_ORDER_FIXED = 'fixed';
    
    const PORT_ORDER_BY_POSITION = 'by_position';
    
    /**
     * Returns the direction of the flow: `LR` (left to right) or `TB` (top to bottom)
     * 
     * @return string
     */
    public function getDirection() : string;
    
    /**
     * Returns TRUE if start nodes are to be placed in a column of their own at the beginning of the flow
     * 
     * @return bool
     */
    public function isStartNodesFirst() : bool;
    
    /**
     * Returns TRUE if end nodes are to be placed in a column of their own at the end of the flow
     * 
     * @return bool
     */
    public function isEndNodesLast() : bool;
    
    /**
     * Returns how the ports on each side of a node are ordered: `fixed` (as defined by the node) or `by_position`
     * 
     * `by_position` sorts the ports by the position of the nodes they are connected to - this avoids crossing edges
     * right next to the node.
     * 
     * @return string
     */
    public function getPortOrder() : string;
    
    /**
     * Returns TRUE if edges sharing segments are to be spread to parallel lanes and labels are to avoid each other
     * 
     * @return bool
     */
    public function isAvoidingEdgeOverlaps() : bool;
    
    /**
     * Returns the space between nodes across the flow in pixels
     * 
     * @return int
     */
    public function getNodeSpacing() : int;
    
    /**
     * Returns the space between the columns (ranks) of nodes along the flow in pixels
     * 
     * @return int
     */
    public function getRankSpacing() : int;
}
