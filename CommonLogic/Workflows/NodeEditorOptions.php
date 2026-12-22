<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface;

/**
 * Options for the NodeEditor - what users can do with a graph. Configurable via UXON.
 * 
 * Without any configuration, everything is allowed. Graph prototypes create their own options in 
 * `getEditorOptions()` - e.g. the graph of a state machine does not let users add states or draw transitions,
 * because they are part of the configuration of the behavior:
 * 
 * ```
 * {
 *     "draw_edges": false,
 *     "delete_edges": false,
 *     "add_nodes": false,
 *     "delete_nodes": false,
 *     "render_graph_on_change": true
 * }
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class NodeEditorOptions implements NodeEditorOptionsInterface
{
    use ICanBeConvertedToUxonTrait;
    
    const DEFAULTS = [
        'draw_edges' => true,
        'delete_edges' => true,
        'add_nodes' => true,
        'delete_nodes' => true,
        'render_graph_on_change' => false
    ];
    
    private bool $drawEdges = true;
    
    private bool $deleteEdges = true;
    
    private bool $addNodes = true;
    
    private bool $deleteNodes = true;
    
    private bool $renderGraphOnChange = false;
    
    /**
     * 
     * @param UxonObject|NULL $uxon
     */
    public function __construct(?UxonObject $uxon = null)
    {
        if ($uxon !== null) {
            $this->importUxonObject($uxon);
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface::isDrawEdgesAllowed()
     */
    public function isDrawEdgesAllowed() : bool
    {
        return $this->drawEdges;
    }
    
    /**
     * Set to FALSE to prevent users from drawing new edges between ports
     * 
     * @uxon-property draw_edges
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return NodeEditorOptions
     */
    public function setDrawEdges(bool $value) : NodeEditorOptions
    {
        $this->drawEdges = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface::isDeleteEdgesAllowed()
     */
    public function isDeleteEdgesAllowed() : bool
    {
        return $this->deleteEdges;
    }
    
    /**
     * Set to FALSE to prevent users from deleting edges
     * 
     * @uxon-property delete_edges
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return NodeEditorOptions
     */
    public function setDeleteEdges(bool $value) : NodeEditorOptions
    {
        $this->deleteEdges = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface::isAddNodesAllowed()
     */
    public function isAddNodesAllowed() : bool
    {
        return $this->addNodes;
    }
    
    /**
     * Set to FALSE to prevent users from adding nodes (from the library or by cloning) - this hides the node library too
     * 
     * @uxon-property add_nodes
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return NodeEditorOptions
     */
    public function setAddNodes(bool $value) : NodeEditorOptions
    {
        $this->addNodes = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface::isDeleteNodesAllowed()
     */
    public function isDeleteNodesAllowed() : bool
    {
        return $this->deleteNodes;
    }
    
    /**
     * Set to FALSE to prevent users from deleting nodes
     * 
     * @uxon-property delete_nodes
     * @uxon-type boolean
     * @uxon-default true
     * 
     * @param bool $value
     * @return NodeEditorOptions
     */
    public function setDeleteNodes(bool $value) : NodeEditorOptions
    {
        $this->deleteNodes = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface::isRenderGraphOnChange()
     */
    public function isRenderGraphOnChange() : bool
    {
        return $this->renderGraphOnChange;
    }
    
    /**
     * Set to TRUE to let the server render the whole graph after every change of a node, edge or the graph itself
     * 
     * Use this if the edges are derived from the configuration of the nodes.
     * 
     * @uxon-property render_graph_on_change
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $value
     * @return NodeEditorOptions
     */
    public function setRenderGraphOnChange(bool $value) : NodeEditorOptions
    {
        $this->renderGraphOnChange = $value;
        return $this;
    }
    
    /**
     * Exports only the options differing from the defaults
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $values = [
            'draw_edges' => $this->drawEdges,
            'delete_edges' => $this->deleteEdges,
            'add_nodes' => $this->addNodes,
            'delete_nodes' => $this->deleteNodes,
            'render_graph_on_change' => $this->renderGraphOnChange
        ];
        return new UxonObject(array_diff_assoc($values, self::DEFAULTS));
    }
}
