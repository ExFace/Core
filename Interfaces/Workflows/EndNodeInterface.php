<?php
namespace exface\Core\Interfaces\Workflows;

/**
 * Marks nodes, that end a workflow - e.g. by showing a message or returning a result.
 * 
 * An end node has no successors: edges may only lead into it. The graph validation rejects edges
 * starting at an end node. The NodeEditor draws end nodes pointed to the left.
 * 
 * @author Andrej Kabachnik
 *
 */
interface EndNodeInterface extends GraphNodeInterface
{
    
}
