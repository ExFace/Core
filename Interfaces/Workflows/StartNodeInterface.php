<?php
namespace exface\Core\Interfaces\Workflows;

/**
 * Marks nodes, that start a workflow - e.g. triggered by an action, a schedule or an incoming request.
 * 
 * A start node has no predecessors: edges may only lead out of it. The graph validation rejects edges
 * leading into a start node. The NodeEditor draws start nodes pointed to the right like an arrow.
 * 
 * @author Andrej Kabachnik
 *
 */
interface StartNodeInterface extends GraphNodeInterface
{
    
}
