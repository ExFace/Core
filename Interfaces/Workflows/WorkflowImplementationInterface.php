<?php
namespace exface\Core\Interfaces\Workflows;

/**
 * Interface for model components, that represent workflows - e.g. action chains or data flows.
 * 
 * @author Andrej Kabachnik
 *
 */
interface WorkflowImplementationInterface extends NodeGraphImplementationInterface
{
    /**
     * Returns the configured workflow prototype
     * 
     * @return WorkflowInterface
     */
    public function getWorkflow() : WorkflowInterface;
}
