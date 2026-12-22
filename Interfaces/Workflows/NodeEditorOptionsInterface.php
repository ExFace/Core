<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\Interfaces\iCanBeConvertedToUxon;

/**
 * Options for the NodeEditor: what users can do with a graph
 * 
 * Each graph prototype returns its options via `NodeGraphInterface::getEditorOptions()`. They are exported for the
 * editor as `editor_options` in the graph model. By default, everything is allowed and the editor renders only the
 * changed node or edge. Restrict the editor if nodes and edges are derived from the configuration of another model 
 * component - e.g. the states of a state machine.
 * 
 * @author Andrej Kabachnik
 *
 */
interface NodeEditorOptionsInterface extends iCanBeConvertedToUxon
{
    /**
     * Returns TRUE if users can draw new edges between ports
     * 
     * @return bool
     */
    public function isDrawEdgesAllowed() : bool;
    
    /**
     * Returns TRUE if users can delete edges
     * 
     * @return bool
     */
    public function isDeleteEdgesAllowed() : bool;
    
    /**
     * Returns TRUE if users can add nodes (from the library or by cloning)
     * 
     * @return bool
     */
    public function isAddNodesAllowed() : bool;
    
    /**
     * Returns TRUE if users can delete nodes
     * 
     * @return bool
     */
    public function isDeleteNodesAllowed() : bool;
    
    /**
     * Returns TRUE if the server must render the whole graph after every change of a node, edge or the graph itself
     * 
     * This is needed if the edges are derived from the configuration of the nodes.
     * 
     * @return bool
     */
    public function isRenderGraphOnChange() : bool;
}
