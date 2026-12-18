<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;

/**
 * A frame to group other nodes visually - without any logic and without ports.
 * 
 * Place nodes into a group by setting their `group_parent_alias` to the alias of the group node - or
 * simply drag them into the group in the NodeEditor. Groups can be nested. Edges can connect nodes
 * across groups.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Ticket review",
 *     "description": "Steps performed by the review agent",
 *     "icon": "object-group",
 *     "color": "#e0e7ef"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GroupNode extends AbstractGraphNode
{
    private ?string $icon = null;
    
    private ?string $iconSet = null;
    
    private ?string $color = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getTypeName()
     */
    public function getTypeName() : string
    {
        return 'Group';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return $this->icon;
    }
    
    /**
     * Icon to show in the header of the group
     * 
     * @uxon-property icon
     * @uxon-type icon
     * 
     * @param string $value
     * @return GroupNode
     */
    public function setIcon(?string $value) : GroupNode
    {
        $this->icon = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIconSet()
     */
    public function getIconSet() : ?string
    {
        return $this->iconSet;
    }
    
    /**
     * Icon set of the `icon` if it is not from the default icon set
     * 
     * Use `svg` if the `icon` is SVG markup, that should take the color of the node, or `svg_colored` to
     * keep the colors of the SVG. SVG markup in `icon` is also detected without an icon set (monochrome).
     * 
     * @uxon-property icon_set
     * @uxon-type string
     * 
     * @param string $value
     * @return GroupNode
     */
    public function setIconSet(?string $value) : GroupNode
    {
        $this->iconSet = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getColor()
     */
    public function getColor() : ?string
    {
        return $this->color;
    }
    
    /**
     * Color of the group frame - e.g. `#e0e7ef`
     * 
     * @uxon-property color
     * @uxon-type color
     * 
     * @param string $value
     * @return GroupNode
     */
    public function setColor(?string $value) : GroupNode
    {
        $this->color = $value;
        return $this;
    }
    
    /**
     * Group nodes have no ports - connect the nodes inside the group instead
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getPorts()
     */
    public function getPorts() : array
    {
        return [];
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::isGroup()
     */
    public function isGroup() : bool
    {
        return true;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = new UxonObject();
        if ($this->icon !== null) {
            $uxon->setProperty('icon', $this->icon);
        }
        if ($this->iconSet !== null) {
            $uxon->setProperty('icon_set', $this->iconSet);
        }
        if ($this->color !== null) {
            $uxon->setProperty('color', $this->color);
        }
        return $uxon;
    }
}
