<?php
namespace exface\Core\Exceptions\Workflows;

use exface\Core\Exceptions\NotFoundError;
use exface\Core\Interfaces\Selectors\WorkflowSelectorInterface;

/**
 * Exception thrown if a workflow (or other node graph) cannot be found in its storage
 *
 * @author Andrej Kabachnik
 *        
 */
class WorkflowNotFoundError extends NotFoundError
{
    private ?WorkflowSelectorInterface $selector = null;
    
    /**
     * 
     * @param WorkflowSelectorInterface|NULL $selector
     * @param string $message
     * @param string|NULL $alias
     * @param \Throwable|NULL $previous
     */
    public function __construct(?WorkflowSelectorInterface $selector, $message, $alias = null, $previous = null)
    {
        parent::__construct($message, $alias, $previous);
        $this->selector = $selector;
    }
    
    /**
     * 
     * @return WorkflowSelectorInterface|NULL
     */
    public function getSelector() : ?WorkflowSelectorInterface
    {
        return $this->selector;
    }
}
