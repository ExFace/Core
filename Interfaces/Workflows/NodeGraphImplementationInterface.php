<?php
namespace exface\Core\Interfaces\Workflows;

/**
 * Interface for model components, that can be visualized and edited as node graphs
 * 
 * Examples are state machines, action chains, data flows, etc. Their model is stored wherever it is
 * stored now, but they can supply a node graph prototype, that translates it into nodes and edges
 * for the NodeEditor.
 * 
 * @author Andrej Kabachnik
 *
 */
interface NodeGraphImplementationInterface
{
    /**
     * Returns the node graph prototype configured for this component
     * 
     * @return NodeGraphInterface
     */
    public function getNodeGraph() : NodeGraphInterface;
}
