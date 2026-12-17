<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\GraphPortInterface;

/**
 * A placeholder for a loop: runs the nodes inside of it once for every item of its input.
 * 
 * The loop is a group node with built-in parts, that the NodeEditor creates and places automatically:
 * 
 * - a `StartLoopNode` on the left edge, connected to the in-port of the loop. Every iteration starts here
 * - one collector node on the right edge for every out-port of the loop (except the failure port).
 * It aggregates the results of all iterations and is connected to its out-port. The default collector
 * is the `LastValueNode`, but any collector can be selected for a port in `collectors` - e.g. the `CountNode`.
 * - the failure port (`failure_port_alias`), that fires if an iteration failed. It has no collector.
 * 
 * Place the nodes of the loop body inside the loop and connect them between the start node and the
 * collectors. Loops can be nested.
 * 
 * By default, the loop has an in-port `in`, an out-port `result` and the failure port `failed`.
 * 
 * Like all generic nodes, this prototype does not perform any logic and accepts any other UXON property. 
 * Use it to sketch the UXON model of a real loop prototype.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "For each ticket",
 *     "ports": [
 *         {"alias": "in", "direction": "in", "position": "left"},
 *         {"alias": "count", "name": "Count", "direction": "out", "position": "right"},
 *         {"alias": "failed", "name": "Failed", "direction": "out", "position": "bottom"}
 *     ],
 *     "collectors": {
 *         "count": {"class": "exface/core/Workflows/Nodes/CountNode.php"}
 *     }
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericLoopNode extends GenericGroupNode
{
    const ICON = 'repeat';
    
    const COLOR = '#ff9800';
    
    const PORT_FAILED = 'failed';
    
    private ?UxonObject $collectorsUxon = null;
    
    private ?string $failurePortAlias = null;
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericGroupNode::getTypeNameDefault()
     */
    protected function getTypeNameDefault() : string
    {
        return 'Loop';
    }
    
    /**
     * The loop gets an in-port, an out-port for the result and a port for failed iterations
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericGroupNode::getPortsDefaultUxon()
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject([
            ['alias' => 'in', 'direction' => GraphPortInterface::DIRECTION_IN, 'position' => GraphPortInterface::POSITION_LEFT],
            ['alias' => 'result', 'name' => 'Result', 'direction' => GraphPortInterface::DIRECTION_OUT, 'position' => GraphPortInterface::POSITION_RIGHT],
            ['alias' => self::PORT_FAILED, 'name' => 'Failed', 'direction' => GraphPortInterface::DIRECTION_OUT, 'position' => GraphPortInterface::POSITION_BOTTOM]
        ]);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getGroupKind()
     */
    public function getGroupKind() : ?string
    {
        return self::GROUP_KIND_LOOP;
    }
    
    /**
     * Alias of the out-port, that fires if an iteration failed - it does not need a collector
     * 
     * @return string
     */
    public function getFailurePortAlias() : string
    {
        return $this->failurePortAlias ?? self::PORT_FAILED;
    }
    
    /**
     * Alias of the out-port, that fires if an iteration failed
     * 
     * This port does not have a collector. Other out-ports of the loop all do.
     * 
     * @uxon-property failure_port_alias
     * @uxon-type string
     * @uxon-default failed
     * 
     * @param string $value
     * @return GenericLoopNode
     */
    public function setFailurePortAlias(?string $value) : GenericLoopNode
    {
        $this->failurePortAlias = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * Selects the collector prototype and configures it for individual out-ports of the loop
     * 
     * Use the alias of an out-port as key and the UXON of a collector node as value. Out-ports without an entry
     * get a `LastValueNode`.
     * 
     * @uxon-property collectors
     * @uxon-type object
     * @uxon-template {"result": {"class": "exface/core/Workflows/Nodes/CountNode.php"}}
     * 
     * @param UxonObject $uxon
     * @return GenericLoopNode
     */
    public function setCollectors(?UxonObject $uxon) : GenericLoopNode
    {
        $this->collectorsUxon = $uxon;
        return $this;
    }
    
    /**
     * The loop requires a start node and a collector for every out-port except the failure port
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getRequiredMembers()
     */
    public function getRequiredMembers() : array
    {
        $members = [
            new UxonObject([
                'class' => '\\' . StartLoopNode::class,
                'pinned' => self::PINNED_LEFT,
                'pinned_port_alias' => StartLoopNode::LOOP_PORT_IN
            ])
        ];
        foreach ($this->getPorts() as $port) {
            if (! $port->isOut() || $port->getAlias() === $this->getFailurePortAlias()) {
                continue;
            }
            $collector = $this->collectorsUxon !== null ? $this->collectorsUxon->getProperty($port->getAlias()) : null;
            $template = $collector instanceof UxonObject ? $collector->copy() : new UxonObject();
            if (! $template->hasProperty('class')) {
                $template->setProperty('class', '\\' . LastValueNode::class);
            }
            if (! $template->hasProperty('name')) {
                $template->setProperty('name', $port->getName());
            }
            $template->setProperty('output_port_alias', $port->getAlias());
            // The editor matches existing pinned nodes with the required ones by their side and port
            $template->setProperty('pinned', self::PINNED_RIGHT);
            $template->setProperty('pinned_port_alias', $port->getAlias());
            $members[] = $template;
        }
        return $members;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::exportUxonConfig()
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = parent::exportUxonConfig();
        if ($this->collectorsUxon !== null) {
            $uxon->setProperty('collectors', $this->collectorsUxon);
        }
        if ($this->failurePortAlias !== null) {
            $uxon->setProperty('failure_port_alias', $this->failurePortAlias);
        }
        return $uxon;
    }
    
    /**
     * Adds the default icon and color of loops, if none are configured
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if (! $uxon->hasProperty('icon')) {
            $uxon->setProperty('icon', self::ICON);
        }
        if (! $uxon->hasProperty('color')) {
            $uxon->setProperty('color', self::COLOR);
        }
        return $uxon;
    }
    
    /**
     * The default icon is not stored - the editor sends it back along with everything else
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::setIcon()
     */
    public function setIcon(?string $value) : GenericNode
    {
        return parent::setIcon($value === self::ICON ? null : $value);
    }
    
    /**
     * The default color is not stored - the editor sends it back along with everything else
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\GenericNode::setColor()
     */
    public function setColor(?string $value) : GenericNode
    {
        return parent::setColor($value === self::COLOR ? null : $value);
    }
}
