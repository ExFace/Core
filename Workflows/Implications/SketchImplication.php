<?php
namespace exface\Core\Workflows\Implications;

/**
 * A freely configurable implication of a sketch node - to plan, what a future node will cause.
 * 
 * Implications are small circles with an icon attached to their node. They show things, that the node 
 * causes besides the regular flow - e.g. notifications being sent or data being locked. They are secondary 
 * to the flow: they cannot be connected by edges, they move together with their node and are deleted with it. 
 * Drag an implication in the NodeEditor to place it somewhere else around its node. Hover over it to see its 
 * `name` and `description`. Double-click it to edit its node.
 * 
 * Use sketch implications in `SketchNode`s to plan implications of node prototypes, that are not 
 * implemented yet. Real node prototypes produce their implications from their own configuration.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "alias": "notify_customer",
 *     "name": "Notify customer",
 *     "description": "Sends an email to the customer, that the ticket was closed",
 *     "icon": "envelope"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchImplication extends GenericImplication
{
    /**
     * Identifier of the implication - unique within its node. Generated from the name if not set.
     * 
     * @uxon-property alias
     * @uxon-type string
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Implications\GenericImplication::setAlias()
     */
    protected function setAlias(string $value) : GenericImplication
    {
        return parent::setAlias($value);
    }
    
    /**
     * Human-readable name shown in the tooltip - defaults to the alias
     * 
     * @uxon-property name
     * @uxon-type string
     * @uxon-translatable true
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Implications\GenericImplication::setName()
     */
    protected function setName(string $value) : GenericImplication
    {
        return parent::setName($value);
    }
    
    /**
     * Details about the implication shown in the tooltip - e.g. who gets notified
     * 
     * @uxon-property description
     * @uxon-type string
     * @uxon-translatable true
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Implications\GenericImplication::setDescription()
     */
    protected function setDescription(string $value) : GenericImplication
    {
        return parent::setDescription($value);
    }
    
    /**
     * Icon shown inside the circle - e.g. `envelope` for notifications or `lock` for locked data
     * 
     * @uxon-property icon
     * @uxon-type icon
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Implications\GenericImplication::setIcon()
     */
    protected function setIcon(string $value) : GenericImplication
    {
        return parent::setIcon($value);
    }
    
    /**
     * Icon set of the `icon` if it is not from the default icon set - e.g. `svg` for SVG markup in `icon`
     * 
     * @uxon-property icon_set
     * @uxon-type string
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Implications\GenericImplication::setIconSet()
     */
    protected function setIconSet(string $value) : GenericImplication
    {
        return parent::setIconSet($value);
    }
    
    /**
     * Color of the icon - leave empty to keep the implication unobtrusive next to the colored nodes
     * 
     * @uxon-property color
     * @uxon-type color
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Implications\GenericImplication::setColor()
     */
    protected function setColor(string $value) : GenericImplication
    {
        return parent::setColor($value);
    }
}
