<?php
namespace exface\Core\Interfaces\Workflows;

/**
 * Interface for node graphs, that represent workflows
 * 
 * In workflows, edges are directed connectors. Work packages travel along the edges from node to node.
 * Nodes receive these work packages trough in-ports, process them and pass them on via out-ports.
 * 
 * NOTE: workflows are not necessarily runnable. Runnable workflows will implement additional interfaces.
 * 
 * @author Andrej Kabachnik
 *
 */
interface WorkflowInterface extends NodeGraphInterface
{
    
}
