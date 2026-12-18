<?php
namespace exface\Core\Workflows\Edges;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractGraphEdge;
use exface\Core\CommonLogic\Workflows\AcceptsAnyUxonPropertyTrait;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;

/**
 * A freely configurable connection between an out-port and an in-port of two nodes - for visualization only.
 * 
 * Generic edges do not have any logic. Customize their look via `line` (`solid`, `dashed` or `dotted`)
 * and `color`. The `name` is shown as label on the edge.
 * 
 * Generic edges accept any other UXON property too, even if it has no effect. This allows to draft
 * the UXON model of a future edge prototype right in the placeholder: unknown properties are kept
 * and saved, but not interpreted.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "rejected",
 *     "from_node_alias": "review",
 *     "from_port_alias": "rejected",
 *     "to_node_alias": "rework",
 *     "to_port_alias": "in",
 *     "line": "dashed",
 *     "color": "#c0392b"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericEdge extends AbstractGraphEdge
{
    use AcceptsAnyUxonPropertyTrait;
    
    private string $line = self::LINE_SOLID;
    
    private ?string $color = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getLine()
     */
    public function getLine() : string
    {
        return $this->line;
    }
    
    /**
     * Line style of the edge
     * 
     * @uxon-property line
     * @uxon-type [solid,dashed,dotted]
     * @uxon-default solid
     * 
     * @param string $value
     * @return GenericEdge
     */
    public function setLine(string $value) : GenericEdge
    {
        $value = mb_strtolower($value);
        if (! in_array($value, [self::LINE_SOLID, self::LINE_DASHED, self::LINE_DOTTED], true)) {
            throw new NodeGraphValidationError($this->getGraph(), 'Invalid line style "' . $value . '" for edge from "' . $this->getFromNodeAlias() . '" to "' . $this->getToNodeAlias() . '": expecting solid, dashed or dotted.');
        }
        $this->line = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getColor()
     */
    public function getColor() : ?string
    {
        return $this->color;
    }
    
    /**
     * Color of the line - e.g. `#c0392b`
     * 
     * @uxon-property color
     * @uxon-type color
     * 
     * @param string $value
     * @return GenericEdge
     */
    public function setColor(?string $value) : GenericEdge
    {
        $this->color = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = new UxonObject();
        if ($this->line !== self::LINE_SOLID) {
            $uxon->setProperty('line', $this->line);
        }
        if ($this->color !== null) {
            $uxon->setProperty('color', $this->color);
        }
        return $this->exportCustomUxonProperties($uxon);
    }
}
