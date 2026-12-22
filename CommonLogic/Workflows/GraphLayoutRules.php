<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface;

/**
 * Rules for the automatic layout of node graphs - configurable via UXON
 * 
 * Without any configuration, the rules produce the default layout of the NodeEditor: a left-to-right flow
 * without special treatment of start and end nodes. Graph prototypes create their own rules in
 * `getLayoutRules()` - e.g. a state machine puts its start and end states in separate columns:
 * 
 * ```
 * {
 *     "direction": "LR",
 *     "start_nodes_first": true,
 *     "end_nodes_last": true,
 *     "port_order": "by_position",
 *     "avoid_edge_overlaps": true
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GraphLayoutRules implements GraphLayoutRulesInterface
{
    use ICanBeConvertedToUxonTrait;
    
    const DEFAULTS = [
        'direction' => self::DIRECTION_LEFT_TO_RIGHT,
        'start_nodes_first' => false,
        'end_nodes_last' => false,
        'port_order' => self::PORT_ORDER_FIXED,
        'avoid_edge_overlaps' => false,
        'node_spacing' => 50,
        'rank_spacing' => 100
    ];
    
    private string $direction = self::DIRECTION_LEFT_TO_RIGHT;
    
    private bool $startNodesFirst = false;
    
    private bool $endNodesLast = false;
    
    private string $portOrder = self::PORT_ORDER_FIXED;
    
    private bool $avoidEdgeOverlaps = false;
    
    private int $nodeSpacing = 50;
    
    private int $rankSpacing = 100;
    
    /**
     * 
     * @param UxonObject|NULL $uxon
     */
    public function __construct(?UxonObject $uxon = null)
    {
        if ($uxon !== null) {
            $this->importUxonObject($uxon);
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::getDirection()
     */
    public function getDirection() : string
    {
        return $this->direction;
    }
    
    /**
     * Direction of the flow: `LR` (left to right) or `TB` (top to bottom)
     * 
     * @uxon-property direction
     * @uxon-type [LR,TB]
     * @uxon-default LR
     * 
     * @param string $value
     * @throws UnexpectedValueException
     * @return GraphLayoutRules
     */
    public function setDirection(string $value) : GraphLayoutRules
    {
        $value = mb_strtoupper($value);
        if ($value !== self::DIRECTION_LEFT_TO_RIGHT && $value !== self::DIRECTION_TOP_TO_BOTTOM) {
            throw new UnexpectedValueException('Invalid layout direction "' . $value . '": expecting LR or TB!');
        }
        $this->direction = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::isStartNodesFirst()
     */
    public function isStartNodesFirst() : bool
    {
        return $this->startNodesFirst;
    }
    
    /**
     * Set to TRUE to place start nodes in a column of their own at the beginning of the flow
     * 
     * @uxon-property start_nodes_first
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return GraphLayoutRules
     */
    public function setStartNodesFirst(bool $value) : GraphLayoutRules
    {
        $this->startNodesFirst = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::isEndNodesLast()
     */
    public function isEndNodesLast() : bool
    {
        return $this->endNodesLast;
    }
    
    /**
     * Set to TRUE to place end nodes in a column of their own at the end of the flow
     * 
     * @uxon-property end_nodes_last
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return GraphLayoutRules
     */
    public function setEndNodesLast(bool $value) : GraphLayoutRules
    {
        $this->endNodesLast = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::getPortOrder()
     */
    public function getPortOrder() : string
    {
        return $this->portOrder;
    }
    
    /**
     * Order of the ports on each side of a node: `fixed` (as defined by the node) or `by_position`
     * 
     * `by_position` sorts the ports by the position of the nodes they are connected to, so edges do not cross
     * right next to the node.
     * 
     * @uxon-property port_order
     * @uxon-type [fixed,by_position]
     * @uxon-default fixed
     * 
     * @param string $value
     * @throws UnexpectedValueException
     * @return GraphLayoutRules
     */
    public function setPortOrder(string $value) : GraphLayoutRules
    {
        if ($value !== self::PORT_ORDER_FIXED && $value !== self::PORT_ORDER_BY_POSITION) {
            throw new UnexpectedValueException('Invalid port order "' . $value . '": expecting fixed or by_position!');
        }
        $this->portOrder = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::isAvoidingEdgeOverlaps()
     */
    public function isAvoidingEdgeOverlaps() : bool
    {
        return $this->avoidEdgeOverlaps;
    }
    
    /**
     * Set to TRUE to spread edges sharing segments to parallel lanes and to keep edge labels apart
     * 
     * @uxon-property avoid_edge_overlaps
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return GraphLayoutRules
     */
    public function setAvoidEdgeOverlaps(bool $value) : GraphLayoutRules
    {
        $this->avoidEdgeOverlaps = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::getNodeSpacing()
     */
    public function getNodeSpacing() : int
    {
        return $this->nodeSpacing;
    }
    
    /**
     * Space between nodes across the flow in pixels
     * 
     * @uxon-property node_spacing
     * @uxon-type integer
     * @uxon-default 50
     * 
     * @param int $value
     * @return GraphLayoutRules
     */
    public function setNodeSpacing(int $value) : GraphLayoutRules
    {
        $this->nodeSpacing = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface::getRankSpacing()
     */
    public function getRankSpacing() : int
    {
        return $this->rankSpacing;
    }
    
    /**
     * Space between the columns (ranks) of nodes along the flow in pixels
     * 
     * @uxon-property rank_spacing
     * @uxon-type integer
     * @uxon-default 100
     * 
     * @param int $value
     * @return GraphLayoutRules
     */
    public function setRankSpacing(int $value) : GraphLayoutRules
    {
        $this->rankSpacing = $value;
        return $this;
    }
    
    /**
     * Exports only the rules differing from the defaults
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $values = [
            'direction' => $this->direction,
            'start_nodes_first' => $this->startNodesFirst,
            'end_nodes_last' => $this->endNodesLast,
            'port_order' => $this->portOrder,
            'avoid_edge_overlaps' => $this->avoidEdgeOverlaps,
            'node_spacing' => $this->nodeSpacing,
            'rank_spacing' => $this->rankSpacing
        ];
        return new UxonObject(array_diff_assoc($values, self::DEFAULTS));
    }
}
