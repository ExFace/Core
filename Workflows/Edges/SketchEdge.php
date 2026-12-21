<?php
namespace exface\Core\Workflows\Edges;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AcceptsAnyUxonPropertyTrait;

/**
 * A freely configurable connection between an out-port and an in-port of two nodes - for sketching only.
 * 
 * Sketch edges do not have any logic. Customize their look via `line` (`solid`, `dashed` or `dotted`)
 * and `color`. The `name` is shown as label on the edge.
 * 
 * Sketch edges accept any other UXON property too, even if it has no effect. This allows to draft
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
class SketchEdge extends GenericEdge
{
    use AcceptsAnyUxonPropertyTrait;
    
    /**
     * Line style of the edge
     * 
     * @uxon-property line
     * @uxon-type [solid,dashed,dotted]
     * @uxon-default solid
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Edges\GenericEdge::setLine()
     */
    public function setLine(string $value) : GenericEdge
    {
        return parent::setLine($value);
    }
    
    /**
     * Color of the line - e.g. `#c0392b`
     * 
     * @uxon-property color
     * @uxon-type color
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Edges\GenericEdge::setColor()
     */
    public function setColor(?string $value) : GenericEdge
    {
        return parent::setColor($value);
    }
    
    /**
     * Adds the custom properties of the sketch to the regular configuration
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Edges\GenericEdge::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        return $this->exportCustomUxonProperties(parent::exportUxonConfig());
    }
}
