<?php
namespace exface\Core\Interfaces\Workflows;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\iCanBeConvertedToUxon;
use exface\Core\Interfaces\Selectors\SelectorInterface;
use exface\Core\Interfaces\WorkbenchDependantInterface;

/**
 * Common interface for all node graph prototypes - the bridge between a graph implementation and the NodeEditor.
 * 
 * A node graph consists of nodes with ports, edges connecting these ports and diagram information
 * (positions, sizes, etc.) for the visualization. Node graphs are not necessarily workflows: nothing
 * travels along the edges by default. See `WorkflowInterface` for graphs, that represent workflows.
 * 
 * Each graph prototype knows how its graph is stored: e.g. the `AbstractCoreWorkflow` uses the core
 * workflow tables, while a graph for a state machine would read and write the configuration of the
 * behavior. This is why the prototype is responsible for loading (`reload()`) and saving (`save()`)
 * its data.
 * 
 * The UXON model of a graph (`exportUxonObject()`) is also the JSON model used by the NodeEditor in
 * the browser. It contains the following properties:
 * 
 * - `class` - the PHP class of the graph prototype
 * - `selector` - global selector of the graph (if it was saved already)
 * - `name`, `description`
 * - `attributes` - data of the storage record behind the graph including its system attributes
 * - `nodes` - complete list of nodes. Each item is the UXON of a node prototype + `class` and `attributes`
 * - `edges` - complete list of edges. Each item is the UXON of an edge prototype + `class` and `attributes`
 * - `diagram` - graph-level presentation data
 * - `editor_options` and `layout` - read-only options for the editor and its automatic layout (see `getLayoutRules()`)
 * 
 * Edges reference nodes and ports by their graph-local aliases - never by storage UIDs. This allows
 * to work with unsaved nodes. 
 * 
 * @author Andrej Kabachnik
 *
 */
interface NodeGraphInterface extends WorkbenchDependantInterface, iCanBeConvertedToUxon
{
    /**
     * Returns the global selector of this graph or NULL if it was not saved yet
     * 
     * The type of the selector depends on the prototype: e.g. a `WorkflowSelector` for core workflows or a `BehaviorSelector` for graphs of behaviors - see `WorkflowFactory::createNodeGraph()`.
     * 
     * @return SelectorInterface|NULL
     */
    public function getSelector() : ?SelectorInterface;
    
    /**
     * Returns TRUE if the graph was not saved to its storage yet
     * 
     * @return bool
     */
    public function isNew() : bool;
    
    /**
     * @return string
     */
    public function getName() : string;
    
    /**
     * @return string|NULL
     */
    public function getDescription() : ?string;
    
    /**
     * Returns the version of the graph or NULL if the prototype does not support versions
     * 
     * @return string|NULL
     */
    public function getVersion() : ?string;
    
    /**
     * Returns the alias with namespace (e.g. `my.App.MyWorkflow`) or NULL if not known yet
     * 
     * @return string|NULL
     */
    public function getAliasWithNamespace() : ?string;
    
    /**
     * Returns the alias with namespace and version (e.g. `my.App.MyWorkflow:1.0`) or NULL if not known yet
     * 
     * @return string|NULL
     */
    public function getAliasWithNamespaceAndVersion() : ?string;
    
    /**
     * Returns all nodes of the graph including those inside group nodes
     * 
     * @return GraphNodeInterface[]
     */
    public function getNodes() : array;
    
    /**
     * Returns the node with the given graph-local alias
     * 
     * @param string $alias
     * @throws \exface\Core\Exceptions\Workflows\NodeGraphValidationError
     * @return GraphNodeInterface
     */
    public function getNode(string $alias) : GraphNodeInterface;
    
    /**
     * Returns TRUE if the graph has a node with the given graph-local alias
     * 
     * @param string $alias
     * @return bool
     */
    public function hasNode(string $alias) : bool;
    
    /**
     * Returns all edges of the graph
     * 
     * @return GraphEdgeInterface[]
     */
    public function getEdges() : array;
    
    /**
     * Returns the groups of node templates to show in the node library of the editor
     * 
     * @return NodeTemplateGroupInterface[]
     */
    public function getNodeTemplateGroups() : array;
    
    /**
     * Adds a node to the templates of this graph (without saving the graph)
     * 
     * @param GraphNodeInterface $node
     * @param string $groupName
     * @return NodeGraphInterface
     */
    public function addNodeTemplate(GraphNodeInterface $node, string $groupName) : NodeGraphInterface;
    
    /**
     * Returns the UXON model of the button to edit the properties of the graph itself or NULL if not supported
     * 
     * @return UxonObject|NULL
     */
    public function getButtonToEditGraph() : ?UxonObject;
    
    /**
     * Returns the UXON model of the button to edit a node or NULL if nodes cannot be edited
     * 
     * @return UxonObject|NULL
     */
    public function getButtonToEditNode() : ?UxonObject;
    
    /**
     * Returns the UXON model of the button to edit an edge or NULL if edges cannot be edited
     * 
     * @return UxonObject|NULL
     */
    public function getButtonToEditEdge() : ?UxonObject;
    
    /**
     * Returns the options for the NodeEditor: what users can do with this graph
     * 
     * Exported for the editor as `editor_options` in the graph model. Graphs, whose nodes and edges are derived 
     * from the configuration of another model component, restrict the editor - e.g. to prevent users from 
     * drawing edges.
     * 
     * @return NodeEditorOptionsInterface
     */
    public function getEditorOptions() : NodeEditorOptionsInterface;
    
    /**
     * Returns the rules for the automatic layout of this graph in the NodeEditor
     * 
     * Exported for the editor as `layout` in the graph model. Different prototypes need different layouts - e.g.
     * a state machine puts its start and end states at the very beginning and end of the flow.
     * 
     * @return GraphLayoutRulesInterface
     */
    public function getLayoutRules() : GraphLayoutRulesInterface;
    
    /**
     * Replaces the inner model with the given UXON - without saving anything to the storage.
     * 
     * The UXON must be a complete graph model as produced by `exportUxonObject()`. Nodes and edges
     * not included in the UXON are removed from the graph. The properties of nodes and edges are
     * authoritative here - their `attributes` only provide the system attributes of the storage
     * records. Use `renderNode()` and `renderEdge()` to apply changes from editor dialogs.
     * 
     * @param UxonObject $uxon
     * @return NodeGraphInterface
     */
    public function update(UxonObject $uxon) : NodeGraphInterface;
    
    /**
     * Replaces the contents (nodes, edges, diagram and configuration) with those of another graph - without saving anything.
     * 
     * The UXON is the exported model of another graph - e.g. copied from a different installation. The
     * identity of this graph (storage record, alias, version, name) is kept, so saving it afterwards
     * replaces all nodes and edges of the stored graph by the imported ones. The storage-bound
     * `attributes` of the imported nodes and edges are dropped - they are always created as new records.
     * 
     * @param UxonObject $uxon
     * @throws \exface\Core\Exceptions\Workflows\NodeGraphValidationError
     * @return NodeGraphInterface
     */
    public function replaceContents(UxonObject $uxon) : NodeGraphInterface;
    
    /**
     * Applies the `attributes` (e.g. data from an editor dialog) of the given node model to its properties
     * 
     * This does not change the graph or the storage - it merely returns the node, that would result from
     * these attributes. Editor-owned values in the `attributes` win over the node properties. Diagram
     * information, the group membership and system attributes are preserved. Nodes without an alias
     * get a new alias, that is unique within the graph.
     * 
     * @param UxonObject $nodeUxon
     * @return GraphNodeInterface
     */
    public function renderNode(UxonObject $nodeUxon) : GraphNodeInterface;
    
    /**
     * Applies the `attributes` (e.g. data from an editor dialog) of the given edge model to its properties
     * 
     * Same as `renderNode()`, but for edges.
     * 
     * @param UxonObject $edgeUxon
     * @return GraphEdgeInterface
     */
    public function renderEdge(UxonObject $edgeUxon) : GraphEdgeInterface;
    
    /**
     * Validates the graph and saves all real changes to its storage in a single transaction
     * 
     * If a transaction is passed, it will be used and NOT committed. Otherwise the prototype starts
     * and commits its own transaction.
     * 
     * @param DataTransactionInterface|NULL $transaction
     * @throws \exface\Core\Exceptions\Workflows\NodeGraphValidationError
     * @return NodeGraphInterface
     */
    public function save(?DataTransactionInterface $transaction = null) : NodeGraphInterface;
    
    /**
     * Reloads the graph from its storage discarding all unsaved changes
     * 
     * @return NodeGraphInterface
     */
    public function reload() : NodeGraphInterface;
    
    /**
     * Checks the graph for structural errors: duplicate aliases, dangling references, etc.
     * 
     * @throws \exface\Core\Exceptions\Workflows\NodeGraphValidationError
     * @return NodeGraphInterface
     */
    public function validate() : NodeGraphInterface;
}
