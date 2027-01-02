<?php
namespace exface\Core\Workflows\Edges;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractGraphEdge;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;

/**
 * A regular connection between an out-port and an in-port of two nodes without any logic of its own.
 * 
 * Use this edge in graph prototypes, that do not need special edge logic. It only accepts the UXON properties
 * common to all edges (`name`, `description`, `from_node_alias`, `from_port_alias`, `to_node_alias`,
 * `to_port_alias`). The look of the edge (`line`, `color` and `icon`) and its editability are not configurable via 
 * UXON: they are set by the code, that creates the edge. For fully configurable edges use the `SketchEdge`.
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericEdge extends AbstractGraphEdge
{
    private string $line = self::LINE_SOLID;
    
    private ?string $color = null;
    
    private ?string $icon = null;
    
    private ?string $iconSet = null;
    
    private bool $editable = true;
    
    /**
     * Returns FALSE if the edge cannot be opened in an edge editor - e.g. because it is part of the configuration of a node
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphEdge::isEditable()
     */
    public function isEditable() : bool
    {
        return $this->editable;
    }
    
    /**
     * Tells the editor, if the edge can be opened in an edge editor (default: yes)
     * 
     * Use FALSE for edges, that merely visualize something configured elsewhere - e.g. a transition of a state
     * machine, which is part of the configuration of its state.
     * 
     * This is not a UXON property - it is meant to be set by the code creating the edge.
     * 
     * @param bool $value
     * @return GenericEdge
     */
    public function setEditable(bool $value) : GenericEdge
    {
        $this->editable = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return $this->icon;
    }
    
    /**
     * Sets the icon shown in the middle of the edge (next to its name)
     * 
     * This is not a UXON property - it is meant to be set by the code creating the edge.
     * 
     * @param string|NULL $value
     * @return GenericEdge
     */
    public function setIcon(?string $value) : GenericEdge
    {
        $this->icon = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphEdgeInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        return $this->iconSet;
    }
    
    /**
     * Sets the icon set of the `icon` if it is not from the default icon set
     * 
     * This is not a UXON property - it is meant to be set by the code creating the edge.
     * 
     * @param string|NULL $value
     * @return GenericEdge
     */
    public function setIconSet(?string $value) : GenericEdge
    {
        $this->iconSet = ($value === '' ? null : $value);
        return $this;
    }
    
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
     * Sets the line style of the edge: `solid`, `dashed` or `dotted`
     * 
     * This is not a UXON property - it is meant to be set by the code creating the edge.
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
     * Sets the color of the line - e.g. `#c0392b`
     * 
     * This is not a UXON property - it is meant to be set by the code creating the edge.
     * 
     * @param string|NULL $value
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
        if ($this->icon !== null) {
            $uxon->setProperty('icon', $this->icon);
        }
        if ($this->iconSet !== null) {
            $uxon->setProperty('icon_set', $this->iconSet);
        }
        return $uxon;
    }
}
