<?php
namespace exface\Core\Workflows\Nodes;

use exface\Core\CommonLogic\Workflows\AbstractCollectorNode;

/**
 * Collector for loops: returns the number of iterations, that reached it - e.g. the number of tickets processed.
 * 
 * Pinned to the right edge of the loop and connected to the out-port given by `output_port_alias`.
 * Returns `0` if the loop did not run at all - unless `value_if_empty` says otherwise.
 * 
 * ## Example
 * 
 * ```json
 * {
 *     "name": "Processed tickets",
 *     "output_port_alias": "count"
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class CountNode extends AbstractCollectorNode
{
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getTypeName()
     */
    public function getTypeName() : string
    {
        return 'Count';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\GraphNodeInterface::getIcon()
     */
    public function getIcon() : ?string
    {
        return 'hashtag';
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractCollectorNode::getValueIfEmptyDefault()
     */
    protected function getValueIfEmptyDefault()
    {
        return 0;
    }
}
