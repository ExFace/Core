<?php
namespace exface\Core\Exceptions\Workflows;

/**
 * Exception thrown if a node graph cannot be saved because its storage was changed by someone else meanwhile
 * 
 * The message is meant for app designers working with the NodeEditor and is shown to them directly.
 *
 * @author Andrej Kabachnik
 *        
 */
class NodeGraphConcurrentWriteError extends NodeGraphRuntimeError
{
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\Workflows\NodeGraphRuntimeError::__construct()
     */
    public function __construct($graph, $message, $alias = null, $previous = null)
    {
        parent::__construct($graph, $message, $alias, $previous);
        $this->setUseExceptionMessageAsTitle(true);
        $this->setStatusCode(409);
    }
}
