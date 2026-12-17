<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\Workflows\AbstractCollectorNode;

/**
 * Default collector for loops: returns the result of the last iteration.
 * 
 * Pinned to the right edge of the loop and connected to the out-port given by `output_port_alias`.
 * Returns nothing (`null`) if the loop did not run at all - unless `value_if_empty` says otherwise.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Last ticket",
 *     "output_port_alias": "result",
 *     "value_if_empty": "no tickets"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class LastValueNode extends AbstractCollectorNode
{
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getTypeName()
     */
    public function getTypeName() : string
    {
        return 'Last value';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return 'step-forward';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractCollectorNode::getValueIfEmptyDefault()
     */
    protected function getValueIfEmptyDefault()
    {
        return null;
    }
}
