<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\GraphGateInterface;
use exface\Core\Interfaces\Workflows\GraphPortInterface;
use exface\Core\Workflows\Ports\SketchLoopGate;

/**
 * A placeholder for a loop: runs the nodes inside of it once for every item of its input.
 * 
 * Like all sketch nodes, this prototype does not perform any logic and accepts any other UXON property. 
 * Use it to sketch the UXON model of a real loop prototype. Loops can be nested.
 * 
 * ## Gates of a loop
 * 
 * A loop is a group with `gates`: big bubbles on its border, that connect the workflow outside the loop with 
 * the nodes inside it (see `SketchGate`). The gates of a loop also define, what happens with the results
 * of the iterations (see `SketchLoopGate`):
 * 
 * - **Start** - every in-gate. Connect the previous step of the workflow to it from the outside and draw edges
 * from it to the first nodes inside the loop. They receive the current item in every iteration.
 * - **Collector** - every out-gate. Draw edges from the last nodes inside the loop to it. Its `collector` 
 * defines, how the results of all iterations are aggregated: e.g. `last_value` (default), `count` or 
 * `collect_rows`.
 * - **Failure** - an out-gate with `collector` = `failures`. It collects the failed iterations. Errors inside
 * the loop lead here automatically. Draw edges from nodes inside the loop to it to mark an iteration as failed.
 * 
 * By default, the loop has an in-gate `in`, an out-gate `result` and a failure gate `failed`.
 * 
 * The icon inside a gate depends on its purpose: a play icon for starts and the icon of the collector 
 * for out-gates. Set `icon` in a gate to use a different one.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "For each ticket",
 *     "gates": [
 *         {"alias": "in", "direction": "in", "position": "left"},
 *         {"alias": "count", "name": "Count", "direction": "out", "position": "right", "collector": "count"},
 *         {"alias": "failed", "name": "Failed", "direction": "out", "position": "bottom", "collector": "failures"}
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class SketchLoopNode extends SketchGroupNode
{
    const ICON = 'repeat';
    
    const COLOR = '#ff9800';
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchGroupNode::getTypeNameDefault()
     */
    protected function getTypeNameDefault() : string
    {
        return 'Loop';
    }
    
    /**
     * The loop gets a start, a gate for the result and a gate for failed iterations
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchGroupNode::getPortsDefaultUxon()
     */
    protected function getPortsDefaultUxon() : UxonObject
    {
        return new UxonObject([
            ['alias' => 'in', 'direction' => GraphPortInterface::DIRECTION_IN, 'position' => GraphPortInterface::POSITION_LEFT],
            ['alias' => 'result', 'name' => 'Result', 'direction' => GraphPortInterface::DIRECTION_OUT, 'position' => GraphPortInterface::POSITION_RIGHT],
            ['alias' => 'failed', 'name' => 'Failed', 'direction' => GraphPortInterface::DIRECTION_OUT, 'position' => GraphPortInterface::POSITION_BOTTOM, 'collector' => SketchLoopGate::COLLECTOR_FAILURES]
        ]);
    }
    
    /**
     * Loops use loop gates, that also define what to do with the results of the iterations
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchGroupNode::createPort()
     */
    protected function createPort(UxonObject $uxon) : GraphPortInterface
    {
        return new SketchLoopGate($this, $uxon);
    }
    
    /**
     * Gates of the loop: starts (in-gates), collectors and failure gates (out-gates)
     * 
     * - An in-gate starts every iteration: draw edges from it to the first nodes inside the loop.
     * - An out-gate aggregates the results of all iterations as defined in its `collector`: draw edges 
     * from the last nodes inside the loop to it.
     * - An out-gate with `collector` = `failures` receives failed iterations.
     * 
     * @uxon-property gates
     * @uxon-type \exface\Core\Workflows\Ports\SketchLoopGate[]
     * @uxon-template [{"alias": "in", "direction": "in", "position": "left"}, {"alias": "result", "name": "Result", "direction": "out", "position": "right", "collector": "last_value"}, {"alias": "failed", "name": "Failed", "direction": "out", "position": "bottom", "collector": "failures"}]
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchGroupNode::setGates()
     */
    public function setGates(?UxonObject $arrayOfGates) : SketchGroupNode
    {
        return parent::setGates($arrayOfGates);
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
     * Gates of loops get icons depending on their purpose: start or collector
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractGraphNode::getGateIcon()
     */
    public function getGateIcon(GraphGateInterface $gate) : ?string
    {
        if ($gate instanceof SketchLoopGate) {
            return $gate->getIconForPurpose();
        }
        return parent::getGateIcon($gate);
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
     * @see \exface\Core\Workflows\Nodes\SketchNode::setIcon()
     */
    public function setIcon(?string $value) : SketchNode
    {
        return parent::setIcon($value === self::ICON ? null : $value);
    }
    
    /**
     * The default color is not stored - the editor sends it back along with everything else
     * 
     * {@inheritDoc}
     * @see \exface\Core\Workflows\Nodes\SketchNode::setColor()
     */
    public function setColor(?string $value) : SketchNode
    {
        return parent::setColor($value === self::COLOR ? null : $value);
    }
}
