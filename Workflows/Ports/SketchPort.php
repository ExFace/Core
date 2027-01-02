<?php
namespace exface\Core\Workflows\Ports;

/**
 * A port of a simple sketch node: a small dot on the border of the node, that edges can connect to.
 * 
 * Each port has an `alias`, that must be unique within its node. Edges reference ports by this alias.
 * The `direction` defines, if edges can lead to the port (`in`) or start from it (`out`). The
 * `position` controls, on which side of the node the port is placed.
 * 
 * If a node has multiple ports on the same side, their names are shown next to them. Hovering a port
 * shows its name, alias and description.
 * 
 * ## Ports vs. gates
 * 
 * Ports belong to simple nodes, that do not contain other nodes. They can only be connected from the outside.
 * Groups and loops use gates instead (see `SketchGate`): big bubbles with an icon, that connect the outside 
 * with the nodes inside the group. 
 * 
 * | | Port | Gate |
 * | - | ---- | ---- |
 * | Used by | simple nodes (`ports`) | groups and loops (`gates`) |
 * | Looks like | small dot | big bubble with an icon |
 * | Connectable from | outside only | outside and inside |
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "alias": "approved",
 *     "name": "Approved",
 *     "description": "Continue here if the ticket was approved",
 *     "position": "right",
 *     "direction": "out"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchPort extends GenericPort
{
    /**
     * Identifier of the port - unique within its node. Edges reference ports by this alias.
     * 
     * @uxon-property alias
     * @uxon-type string
     * @uxon-required true
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\GenericPort::setAlias()
     */
    protected function setAlias(string $value) : GenericPort
    {
        return parent::setAlias($value);
    }
    
    /**
     * Human-readable name of the port shown next to it or as tooltip - defaults to the alias
     * 
     * @uxon-property name
     * @uxon-type string
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\GenericPort::setName()
     */
    protected function setName(string $value) : GenericPort
    {
        return parent::setName($value);
    }
    
    /**
     * Explains, what this port is used for
     * 
     * @uxon-property description
     * @uxon-type string
     * @uxon-translatable true
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\GenericPort::setDescription()
     */
    protected function setDescription(string $value) : GenericPort
    {
        return parent::setDescription($value);
    }
    
    /**
     * Side of the node to place the port on - defaults to `left` for in-ports and `right` for out-ports
     * 
     * @uxon-property position
     * @uxon-type [left,right,top,bottom]
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\GenericPort::setPosition()
     */
    protected function setPosition(string $value) : GenericPort
    {
        return parent::setPosition($value);
    }
    
    /**
     * Use `in` for ports, that edges can lead to, and `out` for ports, that edges can start from
     * 
     * @uxon-property direction
     * @uxon-type [in,out]
     * @uxon-default in
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Ports\GenericPort::setDirection()
     */
    protected function setDirection(string $value) : GenericPort
    {
        return parent::setDirection($value);
    }
}
