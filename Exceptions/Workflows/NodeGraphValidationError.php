<?php
namespace exface\Core\Exceptions\Workflows;

/**
 * Exception thrown if a node graph is structurally invalid: duplicate aliases, dangling references, etc.
 * 
 * The message of this exception is meant for app designers working with the NodeEditor and is
 * shown to them directly. Therefore it must be translatable.
 *
 * @author Andrej Kabachnik
 *        
 */
class NodeGraphValidationError extends NodeGraphRuntimeError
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
        $this->setStatusCode(400);
    }
}
