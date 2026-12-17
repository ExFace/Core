<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;

/**
 * A freely configurable group node for visualization only - with any name, icon, color, type and ports.
 * 
 * Like the `GenericNode`, this prototype does not perform any logic. Use it as a placeholder for group 
 * nodes, that will be implemented later - e.g. a loop over data rows. When a real group node prototype 
 * is implemented, it should look like the generic group node used as its placeholder.
 * 
 * In contrast to the `GroupNode`, which can be used for visual grouping in regular workflows, the generic 
 * group is meant as a placeholder only. 
 * 
 * Place nodes into the group by setting their `group_parent_alias` to the alias of the generic group 
 * or simply drag them into the group in the NodeEditor. Generic groups can be nested.
 * 
 * Configure the look via `icon`, `color` and `type_name`. By default, a generic group has no ports. 
 * Use `ports` to define, where edges can connect to the group.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Process each ticket",
 *     "type_name": "For each data row",
 *     "icon": "repeat",
 *     "color": "#ff9800",
 *     "ports": [
 *         {"alias": "in", "direction": "in", "position": "left"},
 *         {"alias": "out", "direction": "out", "position": "right"}
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericGroupNode extends GenericNode
{
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getTypeNameDefault()
     */
    protected function getTypeNameDefault() : string
    {
        return 'Generic group';
    }
    
    /**
     * Generic groups have no ports by default - define `ports` explicitly if edges need to connect to the group
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::getPortsDefaultUxon()
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject();
    }
    
    /**
     * Generic groups are groups: they can contain other nodes
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::isGroup()
     */
    public function isGroup() : bool
    {
        return true;
    }
}
