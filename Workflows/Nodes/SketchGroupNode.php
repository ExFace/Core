<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Workflows\Ports\SketchGate;

/**
 * A freely configurable group node for sketching only - with any name, icon, color, type and gates.
 * 
 * Like the `SketchNode`, this prototype does not perform any logic. Use it as a placeholder for group 
 * nodes, that will be implemented later - e.g. a sub-process. When a real group node prototype 
 * is implemented, it should look like the sketch group node used as its placeholder.
 * 
 * In contrast to the `GroupNode`, which can be used for visual grouping in regular workflows, the sketch 
 * group is meant as a placeholder only. 
 * 
 * Place nodes into the group by setting their `group_parent_alias` to the alias of the sketch group 
 * or simply drag them into the group in the NodeEditor. Sketch groups can be nested.
 * 
 * Configure the look via `icon`, `color` and `type_name`. 
 * 
 * ## Groups with and without gates
 * 
 * Groups do not have regular ports. Instead, they can have `gates`: big bubbles on the border, that can be
 * connected from both sides - see `SketchGate` for details.
 * 
 * - **Without gates** (default), the group is just a frame: edges cross its border and connect directly
 * to the nodes inside it.
 * - **With gates**, the group is a boundary with explicit inputs and outputs: edges from the outside connect 
 * to its gates, and the gates are connected with the nodes inside. An in-gate starts the nodes inside, an 
 * out-gate collects their results.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Process ticket",
 *     "type_name": "Sub-process",
 *     "icon": "sitemap",
 *     "color": "#8873a8",
 *     "gates": [
 *         {"alias": "in", "direction": "in", "position": "left", "icon": "sign-in"},
 *         {"alias": "done", "name": "Done", "direction": "out", "position": "right", "icon": "check"}
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchGroupNode extends SketchNode
{
    /**
     * Groups have gates instead of ports and always have the same shape - `ports` and `shape` are not suggested 
     * in the UXON editor
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getUxonPropertiesHidden()
     */
    public static function getUxonPropertiesHidden() : array
    {
        return array_merge(parent::getUxonPropertiesHidden(), ['ports', 'shape']);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchNode::getTypeNameDefault()
     */
    protected function getTypeNameDefault() : string
    {
        return 'Sketch group';
    }
    
    /**
     * Sketch groups have no gates by default - edges connect directly to the nodes inside
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchNode::getPortsDefaultUxon()
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject();
    }
    
    /**
     * Groups use gates instead of ports
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchNode::createPort()
     */
    protected function createPort(UxonObject $uxon) : GraphPortInterface
    {
        return new SketchGate($this, $uxon);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchNode::getPortsUxonPropertyName()
     */
    protected function getPortsUxonPropertyName() : string
    {
        return 'gates';
    }
    
    /**
     * Gates on the border of the group: big bubbles, that connect the outside with the nodes inside.
     * 
     * Each gate needs an `alias`, that is unique within this group. Use `direction` and `position` like for 
     * regular ports and `icon` to show an icon inside the bubble:
     * 
     * - An in-gate (`direction` = `in`) receives edges from the outside and starts edges to the nodes inside.
     * - An out-gate (`direction` = `out`) receives edges from the nodes inside and starts edges to the outside.
     * 
     * Without gates, edges connect directly to the nodes inside the group.
     * 
     * @uxon-property gates
     * @uxon-type \exface\Core\Workflows\Ports\SketchGate[]
     * @uxon-template [{"alias": "in", "direction": "in", "position": "left"}, {"alias": "out", "direction": "out", "position": "right"}]
     * 
     * @param UxonObject|NULL $arrayOfGates
     * @return SketchGroupNode
     */
    public function setGates(?UxonObject $arrayOfGates) : SketchGroupNode
    {
        $this->setPortsUxon($arrayOfGates);
        return $this;
    }
    
    /**
     * Groups have no ports - use `gates` instead
     * 
     * @see \exface\Core\Workflows\Nodes\SketchNode::setPorts()
     * 
     * @param UxonObject|NULL $arrayOfPorts
     * @throws NodeGraphValidationError
     * @return SketchNode
     */
    public function setPorts(?UxonObject $arrayOfPorts) : SketchNode
    {
        throw new NodeGraphValidationError($this->getGraph(), 'Group node "' . $this->getName() . '" cannot have ports: use gates instead!');
    }
    
    /**
     * Sketch groups are groups: they can contain other nodes
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchNode::isGroup()
     */
    public function isGroup() : bool
    {
        return true;
    }
}
