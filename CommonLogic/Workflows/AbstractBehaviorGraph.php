<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Selectors\BehaviorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Exceptions\Workflows\NodeGraphConcurrentWriteError;
use exface\Core\Exceptions\Workflows\NodeGraphRuntimeError;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Factories\ActionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\ExpressionFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\Selectors\SelectorInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Workflows\Edges\ActionEdge;

/**
 * Base class for node graphs, that visualize and edit the configuration of a behavior - e.g. a state machine.
 * 
 * The graph is stored in the configuration (`CONFIG_UXON`) of the behavior in `exface.Core.OBJECT_BEHAVIORS`.
 * Each prototype extending this class translates a part of the behavior configuration into nodes and edges 
 * and back (see `getGraphOwnedConfigProperties()`). Everything else in the configuration remains untouched.
 * The positions of nodes and the routes of edges are saved in the behavior configuration too - in the 
 * property `_diagram`.
 * 
 * Since nodes and edges are derived from the behavior configuration, the graph is rebuilt from scratch every 
 * time it is updated from the editor. The NodeEditor is told to let the server render the whole graph after 
 * every change (see `getEditorOptions()`). Nodes cannot be added or deleted and edges cannot be drawn or deleted 
 * in the editor by default - these things are part of the configuration of the nodes or the behavior.
 * 
 * ## Editors
 * 
 * - The graph properties are edited in the regular editor of the behavior with its complete configuration (without
 * `_diagram`). Changing the parts shown as nodes and edges there rebuilds the graph.
 * - Nodes are edited in a dialog with a UXON editor for their configuration (e.g. the configuration of a state).
 * - `ActionEdge`s are edited in the regular editor of the action if the action is part of the metamodel. Changes 
 * of these actions are saved together with the behavior. If an action is used by multiple edges, all of them 
 * show the changes immediately.
 * 
 * ## Graph selectors
 * 
 * Behavior graphs are identified by the UID of the behavior (see `BehaviorSelector`). The `WorkflowFactory` loads a 
 * graph by asking the behavior for its graph prototype (see `NodeGraphImplementationInterface`), so the NodeEditor 
 * can use this class as `graph_prototype` for all kinds of behavior graphs.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractBehaviorGraph extends AbstractNodeGraph
{
    const OBJECT_ALIAS_BEHAVIOR = 'exface.Core.OBJECT_BEHAVIORS';
    
    const OBJECT_ALIAS_ACTION = 'exface.Core.OBJECT_ACTION';
    
    /**
     * The property of the behavior configuration, that holds the diagram information (positions, routes, etc.)
     */
    const CONFIG_PROPERTY_DIAGRAM = '_diagram';
    
    /**
     * Columns of the behavior, that are part of the graph `attributes` in addition to the system attributes
     */
    const GRAPH_COLUMNS = ['NAME', 'DESCRIPTION', 'OBJECT', 'BEHAVIOR', 'APP', 'PRIORITY', 'DISABLED_FLAG', 'CONFIG_UXON'];
    
    /**
     * Columns of the behavior, that can be changed in the graph property dialog (the default editor of the behavior)
     */
    const GRAPH_EDITOR_COLUMNS = ['NAME', 'DESCRIPTION', 'OBJECT', 'BEHAVIOR', 'APP', 'PRIORITY', 'DISABLED_FLAG', 'CONFIG_UXON'];
    
    /**
     * Graph attribute with a hash of the graph-owned configuration (e.g. `states`) in `CONFIG_UXON`
     * 
     * The `CONFIG_UXON` in the graph attributes is the complete behavior configuration (without `_diagram`) as 
     * the graph property dialog is the regular behavior editor. The hash shows, if the graph-owned part was
     * changed in that dialog since the graph was built (the configuration wins) or not (nodes and edges win).
     */
    const GRAPH_ATTRIBUTE_CONFIG_HASH = 'GRAPH_CONFIG_HASH';
    
    /**
     * Columns of the action model, that are part of the `attributes` of action edges - everything the action editor shows
     */
    const ACTION_EDITOR_COLUMNS = ['NAME', 'ALIAS', 'APP', 'OBJECT', 'ACTION_PROTOTYPE', 'SHORT_DESCRIPTION', 'DOCS', 'USE_IN_OBJECT_BASKET_FLAG', 'CONFIG_UXON'];
    
    /**
     * Read-only column of the action model with the namespaced alias - used to detect renamed actions
     */
    const ACTION_ALIAS_WITH_NS = 'ALIAS_WITH_NS';
    
    /**
     * Node attributes for the node editor dialog: the node configuration, its UXON prototype and the object of the behavior
     */
    const NODE_ATTRIBUTE_CONFIG = 'NODE_CONFIG';
    
    const NODE_ATTRIBUTE_PROTOTYPE = 'NODE_CONFIG_PROTOTYPE';
    
    const NODE_ATTRIBUTE_OBJECT = 'OBJECT';
    
    private array $systemAttributeAliases = [];
    
    private array $actionCache = [];
    
    /**
     * 
     * @param WorkbenchInterface $workbench
     * @param SelectorInterface|NULL $selector
     */
    public function __construct(WorkbenchInterface $workbench, ?SelectorInterface $selector = null)
    {
        parent::__construct($workbench, $selector);
        if ($selector !== null) {
            $this->reload();
        }
    }
    
    /**
     * Returns the graph-owned properties of the behavior configuration built from the nodes and edges - e.g. `states`
     * 
     * @return UxonObject
     */
    abstract protected function buildConfigFromGraph() : UxonObject;
    
    /**
     * Builds the UXON of the graph (`nodes` and `edges`) from the configuration of the behavior
     * 
     * The previous model of the graph (e.g. from the editor) is passed to keep presentation data and
     * changes, that are not part of the behavior configuration - e.g. the `attributes` of edited action edges.
     * It is empty when the graph is loaded from the storage.
     * 
     * @param UxonObject $behaviorConfig
     * @param UxonObject $previousGraph
     * @return UxonObject
     */
    abstract protected function buildGraphUxon(UxonObject $behaviorConfig, UxonObject $previousGraph) : UxonObject;
    
    /**
     * Returns the properties of the behavior configuration, that are shown as nodes and edges - e.g. `states`
     * 
     * These properties are built from the nodes and edges by `buildConfigFromGraph()` - unless they were changed
     * in the graph property dialog. `_diagram` is always graph-owned.
     * 
     * @return string[]
     */
    abstract protected function getGraphOwnedConfigProperties() : array;
    
    /**
     * Returns the configuration of the node for the node editor dialog
     * 
     * @param GraphNodeInterface $node
     * @return UxonObject
     */
    abstract protected function getNodeEditorConfig(GraphNodeInterface $node) : UxonObject;
    
    /**
     * Returns the UXON prototype of the node configuration (class or path) for the UXON editor in the node dialog
     * 
     * @param GraphNodeInterface $node
     * @return string
     */
    abstract protected function getNodeEditorConfigPrototype(GraphNodeInterface $node) : string;
    
    /**
     * Applies the configuration from the node editor dialog to the UXON model of the node
     * 
     * @param UxonObject $nodeUxon
     * @param UxonObject $config
     * @return UxonObject
     */
    abstract protected function applyNodeEditorConfig(UxonObject $nodeUxon, UxonObject $config) : UxonObject;
    
    /**
     * Returns the UID of the behavior or NULL if not known yet
     * 
     * @return string|NULL
     */
    public function getUid() : ?string
    {
        $uid = $this->getAttributes()->getProperty('UID');
        if ($uid !== null && $uid !== '') {
            return $uid;
        }
        $selector = parent::getSelector();
        return ($selector instanceof BehaviorSelector && $selector->isUid()) ? $selector->toString() : null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getSelector()
     */
    public function getSelector() : ?SelectorInterface
    {
        $uid = $this->getUid();
        return $uid === null ? null : new BehaviorSelector($this->getWorkbench(), $uid);
    }
    
    /**
     * Behavior graphs cannot be created in the editor - they always belong to an existing behavior
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::isNew()
     */
    public function isNew() : bool
    {
        return $this->getUid() === null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getVersion()
     */
    public function getVersion() : ?string
    {
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getAliasWithNamespace()
     */
    public function getAliasWithNamespace() : ?string
    {
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getAliasWithNamespaceAndVersion()
     */
    public function getAliasWithNamespaceAndVersion() : ?string
    {
        return null;
    }
    
    /**
     * Behavior graphs only show what is configured in the behavior: nodes and edges cannot be added or removed
     * in the editor and the server renders the whole graph after every change.
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getEditorOptions()
     */
    public function getEditorOptions() : NodeEditorOptionsInterface
    {
        return new NodeEditorOptions(new UxonObject([
            'draw_edges' => false,
            'delete_edges' => false,
            'add_nodes' => false,
            'delete_nodes' => false,
            'render_graph_on_change' => true
        ]));
    }
    
    /**
     * Behavior graphs have no node library
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getNodeTemplateGroupsBuiltIn()
     */
    protected function getNodeTemplateGroupsBuiltIn() : array
    {
        return [];
    }
    
    /**
     * Rebuilds the graph from the behavior configuration resulting from the given model
     * 
     * The graph-level `attributes` (name, description and the behavior configuration) always win for everything
     * except for the graph-owned parts of the configuration (e.g. `states`): these are taken from the nodes and
     * edges unless they were changed in the graph property dialog (see `GRAPH_ATTRIBUTE_CONFIG_HASH`). Nodes and
     * edges are then rebuilt from the resulting configuration, keeping their presentation data.
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::update()
     */
    public function update(UxonObject $uxon) : NodeGraphInterface
    {
        $uxon = $this->applyGraphAttributes($uxon);
        // First take the model as it is to read the graph-owned configuration from its nodes and edges
        parent::update($uxon);
        $config = $this->buildBehaviorConfig();
        $canonical = $this->buildGraphUxon($config, $uxon);
        $props = [];
        foreach (['name', 'description', 'attributes', 'diagram'] as $prop) {
            if ($uxon->hasProperty($prop)) {
                $props[$prop] = $uxon->getProperty($prop);
            }
        }
        parent::update(static::prependProperties($canonical, $props));
        $this->syncConfigAttributes($config);
        return $this;
    }
    
    /**
     * Puts the complete behavior configuration (without `_diagram`) and the hash of its graph-owned part into the attributes
     * 
     * @param UxonObject $config
     * @return void
     */
    protected function syncConfigAttributes(UxonObject $config) : void
    {
        $config = $config->copy();
        $config->unsetProperty(self::CONFIG_PROPERTY_DIAGRAM);
        $attrs = $this->getAttributes()->copy();
        $attrs->setProperty('CONFIG_UXON', $this->encodeJson($config));
        $attrs->setProperty(self::GRAPH_ATTRIBUTE_CONFIG_HASH, $this->hashGraphOwnedProperties($config));
        $this->setAttributes($attrs);
    }
    
    /**
     * Returns a hash of the graph-owned properties of a behavior configuration - independent of the order of keys
     * 
     * @param UxonObject $config
     * @return string
     */
    protected function hashGraphOwnedProperties(UxonObject $config) : string
    {
        $owned = [];
        foreach ($this->getGraphOwnedConfigProperties() as $prop) {
            $val = $config->getProperty($prop);
            $owned[$prop] = $val instanceof UxonObject ? $val->toArray() : $val;
        }
        $sort = function(array $arr) use (&$sort) {
            ksort($arr);
            foreach ($arr as $key => $val) {
                if (is_array($val)) {
                    $arr[$key] = $sort($val);
                }
            }
            return $arr;
        };
        return md5(json_encode($sort($owned)));
    }
    
    /**
     * Returns a copy of the graph UXON with the given properties at the beginning
     * 
     * The graph-level properties (in particular `attributes`) must be imported before the nodes as nodes
     * may need them - e.g. the object of the behavior.
     * 
     * @param UxonObject $graphUxon
     * @param array $properties
     * @return UxonObject
     */
    protected static function prependProperties(UxonObject $graphUxon, array $properties) : UxonObject
    {
        $result = new UxonObject();
        foreach ($properties as $prop => $value) {
            $result->setProperty($prop, $value);
        }
        foreach ($graphUxon->getPropertiesAll() as $prop => $value) {
            if (! array_key_exists($prop, $properties)) {
                $result->setProperty($prop, $value);
            }
        }
        return $result;
    }
    
    /**
     * Makes the editor-owned graph attributes (name, description and configuration) win over the UXON properties
     * 
     * @param UxonObject $uxon
     * @return UxonObject
     */
    protected function applyGraphAttributes(UxonObject $uxon) : UxonObject
    {
        $attrs = $uxon->getProperty('attributes');
        if (! $attrs instanceof UxonObject || $attrs->isEmpty()) {
            return $uxon;
        }
        $uxon = $uxon->copy();
        if ($attrs->hasProperty('NAME')) {
            $uxon->setProperty('name', $attrs->getProperty('NAME'));
        }
        if ($attrs->hasProperty('DESCRIPTION')) {
            $uxon->setProperty('description', $attrs->getProperty('DESCRIPTION'));
        }
        return $uxon;
    }
    
    /**
     * Returns the full behavior configuration resulting from the current graph (without `_diagram`)
     * 
     * The graph-owned properties are built from the nodes and edges, everything else is taken from the
     * `CONFIG_UXON` in the graph attributes - unless the graph-owned properties were changed in the graph
     * property dialog: then the whole configuration is taken from the attributes.
     * 
     * @return UxonObject
     */
    protected function buildBehaviorConfig() : UxonObject
    {
        $attrConfig = $this->decodeJson($this->getAttributes()->getProperty('CONFIG_UXON'));
        $attrConfig->unsetProperty(self::CONFIG_PROPERTY_DIAGRAM);
        // If the graph-owned part was changed in the graph property dialog, the configuration from the dialog wins
        $hash = $this->getAttributes()->getProperty(self::GRAPH_ATTRIBUTE_CONFIG_HASH);
        if ($hash !== null && $hash !== '' && $hash !== $this->hashGraphOwnedProperties($attrConfig)) {
            return $attrConfig;
        }
        $config = $this->removeGraphOwnedProperties($attrConfig);
        foreach ($this->buildConfigFromGraph()->getPropertiesAll() as $prop => $value) {
            $config->setProperty($prop, $value);
        }
        return $config;
    }
    
    /**
     * 
     * @param UxonObject $config
     * @return UxonObject
     */
    protected function removeGraphOwnedProperties(UxonObject $config) : UxonObject
    {
        $config = $config->copy();
        foreach (array_merge($this->getGraphOwnedConfigProperties(), [self::CONFIG_PROPERTY_DIAGRAM]) as $prop) {
            $config->unsetProperty($prop);
        }
        return $config;
    }
    
    /**
     * Returns the diagram information of the graph, its nodes and edges for the `_diagram` property of the behavior
     * 
     * Nodes are identified by their alias, edges by their nodes and ports: `from:port>to:port`.
     * 
     * @return UxonObject
     */
    protected function buildDiagramConfig() : UxonObject
    {
        $diagram = new UxonObject();
        if (! $this->getDiagram()->isEmpty()) {
            $diagram->setProperty('graph', $this->getDiagram());
        }
        $nodes = [];
        foreach ($this->getNodes() as $node) {
            if (! $node->getDiagram()->isEmpty()) {
                $nodes[$node->getAlias()] = $node->getDiagram()->toArray();
            }
        }
        if (! empty($nodes)) {
            $diagram->setProperty('nodes', $nodes);
        }
        $edges = [];
        foreach ($this->getEdges() as $edge) {
            if (! $edge->getDiagram()->isEmpty()) {
                $edges[static::getEdgeKey($edge->getFromNodeAlias(), $edge->getFromPortAlias(), $edge->getToNodeAlias(), $edge->getToPortAlias())] = $edge->getDiagram()->toArray();
            }
        }
        if (! empty($edges)) {
            $diagram->setProperty('edges', $edges);
        }
        return $diagram;
    }
    
    /**
     * Applies the `_diagram` of a behavior configuration to a graph UXON built from it
     * 
     * @param UxonObject $graphUxon
     * @param UxonObject $diagramConfig
     * @return UxonObject
     */
    protected function applyDiagramConfig(UxonObject $graphUxon, UxonObject $diagramConfig) : UxonObject
    {
        $graph = $graphUxon->toArray();
        $diagram = $diagramConfig->toArray();
        if (is_array($diagram['graph'] ?? null) && ! empty($diagram['graph'])) {
            $graph['diagram'] = $diagram['graph'];
        }
        foreach (($graph['nodes'] ?? []) as $i => $node) {
            $nodeDiagram = $diagram['nodes'][$node['alias'] ?? ''] ?? null;
            if (is_array($nodeDiagram) && ! empty($nodeDiagram)) {
                $graph['nodes'][$i]['diagram'] = $nodeDiagram;
            }
        }
        foreach (($graph['edges'] ?? []) as $i => $edge) {
            $key = static::getEdgeKey($edge['from_node_alias'] ?? '', $edge['from_port_alias'] ?? '', $edge['to_node_alias'] ?? '', $edge['to_port_alias'] ?? '');
            $edgeDiagram = $diagram['edges'][$key] ?? null;
            if (is_array($edgeDiagram) && ! empty($edgeDiagram)) {
                $graph['edges'][$i]['diagram'] = $edgeDiagram;
            }
        }
        return new UxonObject($graph);
    }
    
    /**
     * Returns the key of an edge in the `_diagram` of the behavior: `from:port>to:port`
     * 
     * @param string $fromNode
     * @param string $fromPort
     * @param string $toNode
     * @param string $toPort
     * @return string
     */
    public static function getEdgeKey(string $fromNode, string $fromPort, string $toNode, string $toPort) : string
    {
        return $fromNode . ':' . $fromPort . '>' . $toNode . ':' . $toPort;
    }
    
    /**
     * Returns the previous models of nodes and edges indexed by node alias or edge key - to keep their presentation data
     * 
     * @param UxonObject $previousGraph
     * @return array[]
     */
    protected static function indexPreviousGraph(UxonObject $previousGraph) : array
    {
        $graph = $previousGraph->toArray();
        $nodes = [];
        foreach (($graph['nodes'] ?? []) as $node) {
            if (is_array($node) && isset($node['alias'])) {
                $nodes[$node['alias']] = $node;
            }
        }
        $edges = [];
        foreach (($graph['edges'] ?? []) as $edge) {
            if (is_array($edge)) {
                $edges[static::getEdgeKey($edge['from_node_alias'] ?? '', $edge['from_port_alias'] ?? '', $edge['to_node_alias'] ?? '', $edge['to_port_alias'] ?? '')] = $edge;
            }
        }
        return ['nodes' => $nodes, 'edges' => $edges];
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::reload()
     */
    public function reload() : NodeGraphInterface
    {
        $uid = $this->getUid();
        if ($uid === null) {
            return $this;
        }
        $row = $this->readBehaviorRow($uid);
        if ($row === null) {
            throw new NodeGraphRuntimeError($this, $this->translate('WORKFLOWS.ERROR.BEHAVIOR_NOT_FOUND', ['%behavior%' => $uid]));
        }
        $config = $this->decodeJson($row['CONFIG_UXON'] ?? null);
        $diagram = $config->getProperty(self::CONFIG_PROPERTY_DIAGRAM);
        
        $attrs = new UxonObject();
        foreach (array_merge($this->getSystemAttributeAliases(self::OBJECT_ALIAS_BEHAVIOR), self::GRAPH_COLUMNS) as $col) {
            $attrs->setProperty($col, $row[$col] ?? null);
        }
        // Set the attributes first - the graph needs the object of the behavior to build its nodes
        $this->setAttributes($attrs);
        $this->syncConfigAttributes($config);
        
        $uxon = $this->buildGraphUxon($config, new UxonObject());
        if ($diagram instanceof UxonObject) {
            $uxon = $this->applyDiagramConfig($uxon, $diagram);
        }
        parent::update(static::prependProperties($uxon, [
            'name' => $row['NAME'] ?? '',
            'description' => $row['DESCRIPTION'] ?? null,
            'attributes' => $this->getAttributes()
        ]));
        return $this;
    }
    
    /**
     * Reads the record of the behavior or returns NULL if it does not exist
     * 
     * @param string $uid
     * @return array|NULL
     */
    protected function readBehaviorRow(string $uid) : ?array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_BEHAVIOR);
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(self::GRAPH_COLUMNS);
        $ds->getFilters()->addConditionFromString('UID', $uid, ComparatorDataType::EQUALS);
        $ds->dataRead();
        return $ds->isEmpty() ? null : $ds->getRow(0);
    }
    
    /**
     * Saves the behavior configuration and all changed actions in a single transaction
     * 
     * The graph-owned parts of the configuration and the `_diagram` are replaced, everything else
     * is taken from the graph attributes. The order of the properties in the stored configuration is kept. 
     * Records are only updated if they really changed - using the original system attributes, so the 
     * `TimeStampingBehavior` detects concurrent changes.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::save()
     */
    public function save(?DataTransactionInterface $transaction = null) : NodeGraphInterface
    {
        $this->validate();
        $uid = $this->getUid();
        if ($uid === null) {
            throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.BEHAVIOR_NOT_FOUND', ['%behavior%' => $this->getName()]));
        }
        
        $ownTransaction = $transaction === null;
        $transaction = $transaction ?? $this->getWorkbench()->data()->startTransaction();
        try {
            $this->saveBehaviorRow($uid, $transaction);
            $this->saveActionEdges($transaction);
            if ($ownTransaction) {
                $transaction->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                try {
                    $transaction->rollback();
                } catch (\Throwable $eRollback) {
                    // Do not hide the original error behind a rollback error - just log the latter
                    $this->getWorkbench()->getLogger()->logException($eRollback);
                }
            }
            if ($e instanceof ExceptionInterface) {
                throw $e;
            }
            throw new NodeGraphRuntimeError($this, 'Cannot save graph of behavior "' . $this->getName() . '": ' . $e->getMessage(), null, $e);
        }
        
        $this->setAttributes($this->getAttributes()->copy()->setProperty('UID', $uid));
        $this->reload();
        return $this;
    }
    
    /**
     * Updates the record of the behavior if its name, description or configuration changed
     * 
     * @param string $uid
     * @param DataTransactionInterface $transaction
     * @return void
     */
    protected function saveBehaviorRow(string $uid, DataTransactionInterface $transaction) : void
    {
        $dbRow = $this->readBehaviorRow($uid);
        if ($dbRow === null) {
            throw new NodeGraphConcurrentWriteError($this, $this->translate('WORKFLOWS.ERROR.GRAPH_DELETED', [
                '%graph%' => $this->getName()
            ]));
        }
        $target = [
            'NAME' => $this->getName(),
            'DESCRIPTION' => $this->getDescription(),
            'CONFIG_UXON' => $this->encodeJson($this->buildConfigForStorage($this->decodeJson($dbRow['CONFIG_UXON'] ?? null)))
        ];
        // Other columns of the regular behavior editor (graph property dialog)
        $attrs = $this->getAttributes();
        foreach (array_diff(self::GRAPH_EDITOR_COLUMNS, array_keys($target)) as $col) {
            if ($attrs->hasProperty($col)) {
                $target[$col] = $attrs->getProperty($col);
            }
        }
        $target = static::normalizeRow($target);
        if (! AbstractCoreWorkflow::isRowChanged($target, $dbRow)) {
            return;
        }
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_BEHAVIOR);
        $ds->addRow(array_merge($this->getSystemValues(self::OBJECT_ALIAS_BEHAVIOR, $this->getAttributes(), $this->getName()), $target));
        $ds->dataUpdate(false, $transaction);
        return;
    }
    
    /**
     * Returns the behavior configuration to save: properties keep their position in the stored configuration
     * 
     * @param UxonObject $storedConfig
     * @return UxonObject
     */
    protected function buildConfigForStorage(UxonObject $storedConfig) : UxonObject
    {
        $target = $this->buildBehaviorConfig();
        $diagram = $this->buildDiagramConfig();
        if (! $diagram->isEmpty()) {
            $target->setProperty(self::CONFIG_PROPERTY_DIAGRAM, $diagram);
        }
        $result = new UxonObject();
        // Keep the order of the stored properties to avoid unnecessary changes in exported models
        foreach (array_keys($storedConfig->getPropertiesAll()) as $prop) {
            if ($target->hasProperty($prop)) {
                $result->setProperty($prop, $target->getProperty($prop));
            }
        }
        foreach ($target->getPropertiesAll() as $prop => $value) {
            if (! $result->hasProperty($prop)) {
                $result->setProperty($prop, $value);
            }
        }
        return $result;
    }
    
    /**
     * Updates the models of actions, that were changed in the editors of action edges
     * 
     * All edges of the same action share the same `attributes` (see `buildActionEdgeUxon()`), so each
     * action is updated once.
     * 
     * @param DataTransactionInterface $transaction
     * @return void
     */
    protected function saveActionEdges(DataTransactionInterface $transaction) : void
    {
        $edgesByUid = [];
        foreach ($this->getEdges() as $edge) {
            if ($edge instanceof ActionEdge && null !== $actionUid = $edge->getActionUid()) {
                $edgesByUid[$actionUid] = $edge;
            }
        }
        if (empty($edgesByUid)) {
            return;
        }
        $dbRows = $this->readActionRows([], array_keys($edgesByUid));
        $rowsToUpdate = [];
        foreach ($edgesByUid as $actionUid => $edge) {
            $dbRow = $dbRows['uids'][$actionUid] ?? null;
            if ($dbRow === null) {
                throw new NodeGraphConcurrentWriteError($this, $this->translate('WORKFLOWS.ERROR.EDGE_DELETED', [
                    '%from%' => $edge->getFromNodeAlias(),
                    '%to%' => $edge->getToNodeAlias()
                ]));
            }
            $target = [];
            foreach (self::ACTION_EDITOR_COLUMNS as $col) {
                $target[$col] = $edge->getAttributes()->getProperty($col);
            }
            $target = static::normalizeRow($target);
            if (AbstractCoreWorkflow::isRowChanged($target, $dbRow)) {
                $rowsToUpdate[] = array_merge($this->getSystemValues(self::OBJECT_ALIAS_ACTION, $edge->getAttributes(), $edge->getActionAlias() ?? $actionUid), $target);
            }
        }
        if (! empty($rowsToUpdate)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_ACTION);
            $ds->addRows($rowsToUpdate);
            $ds->dataUpdate(false, $transaction);
        }
        return;
    }
    
    /**
     * Reads action models by namespaced aliases and/or UIDs - indexed by lowercase alias (`aliases`) and UID (`uids`)
     * 
     * @param string[] $aliases
     * @param string[] $uids
     * @return array[]
     */
    protected function readActionRows(array $aliases, array $uids = []) : array
    {
        $result = ['aliases' => [], 'uids' => []];
        $aliases = array_values(array_unique(array_filter($aliases)));
        $uids = array_values(array_unique(array_filter($uids)));
        if (empty($aliases) && empty($uids)) {
            return $result;
        }
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_ACTION);
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(array_merge(self::ACTION_EDITOR_COLUMNS, [self::ACTION_ALIAS_WITH_NS]));
        $filters = $ds->getFilters()->addNestedOR();
        if (! empty($aliases)) {
            $filters->addConditionFromValueArray(self::ACTION_ALIAS_WITH_NS, $aliases);
        }
        if (! empty($uids)) {
            $filters->addConditionFromValueArray('UID', $uids);
        }
        $ds->dataRead();
        foreach ($ds->getRows() as $row) {
            $result['aliases'][mb_strtolower($row[self::ACTION_ALIAS_WITH_NS] ?? '')] = $row;
            $result['uids'][$row['UID']] = $row;
        }
        return $result;
    }
    
    /**
     * Builds the UXON models of action edges for the given transitions - sharing changes between edges of the same action
     * 
     * Each item of `$transitions` is an array with `from_node_alias`, `from_port_alias`, `to_node_alias`,
     * `to_port_alias` and `action_alias`. The `attributes` of the edges are the action model from the storage
     * unless the previous model of the edge has changes from the action editor dialog. Since all edges of
     * the same action share the same action model, changes of one of them are applied to all of them. If 
     * different edges contain different changes of the same action, an error is thrown.
     * 
     * @param array[] $transitions
     * @param array[] $previousEdges - previous models of edges indexed by `getEdgeKey()`
     * @throws NodeGraphValidationError
     * @return array[]
     */
    protected function buildActionEdgeUxons(array $transitions, array $previousEdges) : array
    {
        // Find the actions in the storage - via alias or via UID from the previous model (the alias might have changed)
        $aliases = [];
        $uids = [];
        foreach ($transitions as $key => $transition) {
            $aliases[] = $transition['action_alias'];
            $uid = $previousEdges[$key]['attributes']['UID'] ?? null;
            if ($uid !== null && $uid !== '') {
                $uids[] = $uid;
            }
        }
        $rows = $this->readActionRows($aliases, $uids);
        
        // Find changes made in action editor dialogs: previous attributes differing from the storage
        $edited = [];
        foreach ($transitions as $key => $transition) {
            $prevAttrs = $previousEdges[$key]['attributes'] ?? null;
            $uid = is_array($prevAttrs) ? ($prevAttrs['UID'] ?? null) : null;
            $dbRow = $uid !== null ? ($rows['uids'][$uid] ?? null) : null;
            if ($dbRow === null) {
                continue;
            }
            $target = static::normalizeRow(array_intersect_key($prevAttrs, array_flip(self::ACTION_EDITOR_COLUMNS)));
            if (! AbstractCoreWorkflow::isRowChanged($target, $dbRow)) {
                continue;
            }
            if (isset($edited[$uid]) && AbstractCoreWorkflow::isRowChanged($target, static::normalizeRow($edited[$uid]))) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.ACTION_CHANGE_CONFLICT', [
                    '%action%' => $transition['action_alias']
                ]));
            }
            $edited[$uid] = $prevAttrs;
        }
        
        $edges = [];
        foreach ($transitions as $key => $transition) {
            $prevAttrs = $previousEdges[$key]['attributes'] ?? null;
            $uid = is_array($prevAttrs) ? ($prevAttrs['UID'] ?? null) : null;
            $dbRow = ($uid !== null ? ($rows['uids'][$uid] ?? null) : null) ?? $rows['aliases'][mb_strtolower($transition['action_alias'])] ?? null;
            $attrs = null;
            if ($dbRow !== null) {
                // Keep the original system attributes from the editor to detect concurrent changes when saving
                $attrs = $edited[$dbRow['UID']] ?? (($uid === $dbRow['UID'] && is_array($prevAttrs)) ? $prevAttrs : $dbRow);
            }
            $edge = [
                'class' => '\\' . ActionEdge::class,
                'from_node_alias' => $transition['from_node_alias'],
                'from_port_alias' => $transition['from_port_alias'],
                'to_node_alias' => $transition['to_node_alias'],
                'to_port_alias' => $transition['to_port_alias'],
                'action_alias' => $transition['action_alias']
            ];
            $look = $this->getActionLook($transition['action_alias'], $attrs);
            if ($look['name'] !== null) {
                $edge['name'] = $look['name'];
            }
            if ($look['description'] !== null) {
                $edge['description'] = $look['description'];
            }
            if ($look['icon'] !== null) {
                $edge['icon'] = $look['icon'];
            }
            if ($look['icon_set'] !== null) {
                $edge['icon_set'] = $look['icon_set'];
            }
            if ($attrs !== null) {
                $edge['attributes'] = $attrs;
            }
            $prevDiagram = $previousEdges[$key]['diagram'] ?? null;
            if (is_array($prevDiagram) && ! empty($prevDiagram)) {
                $edge['diagram'] = $prevDiagram;
            }
            $edges[$key] = $edge;
        }
        return $edges;
    }
    
    /**
     * Makes values from editor dialogs comparable with values from the storage: booleans become 1 and 0
     * 
     * @param array $row
     * @return array
     */
    protected static function normalizeRow(array $row) : array
    {
        foreach ($row as $col => $value) {
            if (is_bool($value)) {
                $row[$col] = $value ? 1 : 0;
            }
        }
        return $row;
    }
    
    /**
     * Returns the namespaced alias of an action after editing it in the action dialog or NULL if not renamed
     * 
     * The namespace is taken from the original alias - changing the app of an action is not reflected here.
     * 
     * @param array $actionAttributes
     * @return string|NULL
     */
    protected static function findRenamedActionAlias(array $actionAttributes) : ?string
    {
        $original = $actionAttributes[self::ACTION_ALIAS_WITH_NS] ?? null;
        $alias = $actionAttributes['ALIAS'] ?? null;
        if (! is_string($original) || ! is_string($alias) || $alias === '' || ($pos = mb_strrpos($original, '.')) === false) {
            return null;
        }
        $renamed = mb_substr($original, 0, $pos) . '.' . $alias;
        return strcasecmp($renamed, $original) === 0 ? null : $renamed;
    }
    
    /**
     * Returns the name, description and icon of an action for an edge - from the (edited) action model or the action itself
     * 
     * @param string $actionAlias
     * @param array|NULL $actionAttributes
     * @return array
     */
    protected function getActionLook(string $actionAlias, ?array $actionAttributes) : array
    {
        $look = ['name' => null, 'description' => null, 'icon' => null, 'icon_set' => null];
        if ($actionAttributes !== null) {
            $look['name'] = $this->evaluateStaticFormula($actionAttributes['NAME'] ?? null);
            $look['description'] = $this->evaluateStaticFormula($actionAttributes['SHORT_DESCRIPTION'] ?? null);
            $config = $this->decodeJson($actionAttributes['CONFIG_UXON'] ?? null);
            $look['icon'] = $config->getProperty('icon');
            $look['icon_set'] = $config->getProperty('icon_set');
        }
        if ($look['name'] === null || $look['icon'] === null) {
            $action = $this->getAction($actionAlias);
            $look['name'] = $look['name'] ?? ($action !== null ? $action->getName() : null) ?? $actionAlias;
            if ($look['icon'] === null && $action !== null) {
                $look['icon'] = $action->getIcon();
                $look['icon_set'] = $action->getIconSet();
            }
        }
        foreach ($look as $key => $value) {
            $look[$key] = ($value === '' || ! is_string($value)) ? null : $value;
        }
        return $look;
    }
    
    /**
     * Returns the action with the given alias or NULL if it cannot be instantiated
     * 
     * @param string $actionAlias
     * @return \exface\Core\Interfaces\Actions\ActionInterface|NULL
     */
    protected function getAction(string $actionAlias)
    {
        $key = mb_strtolower($actionAlias);
        if (! array_key_exists($key, $this->actionCache)) {
            try {
                $this->actionCache[$key] = ActionFactory::createFromString($this->getWorkbench(), $actionAlias);
            } catch (\Throwable $e) {
                $this->getWorkbench()->getLogger()->logException($e, \exface\Core\Interfaces\Log\LoggerInterface::DEBUG);
                $this->actionCache[$key] = null;
            }
        }
        return $this->actionCache[$key];
    }
    
    /**
     * Evaluates static formulas like `=TRANSLATE()` and returns other values as they are
     * 
     * @param mixed $value
     * @return string|NULL
     */
    protected function evaluateStaticFormula($value) : ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (mb_substr($value, 0, 1) !== '=') {
            return $value;
        }
        try {
            $expr = ExpressionFactory::createFromString($this->getWorkbench(), $value);
            if ($expr->isStatic()) {
                return (string) $expr->evaluate();
            }
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e, \exface\Core\Interfaces\Log\LoggerInterface::DEBUG);
        }
        return $value;
    }
    
    /**
     * Applies the configuration from the node editor dialog and returns the resulting node
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::renderNode()
     */
    public function renderNode(UxonObject $nodeUxon) : GraphNodeInterface
    {
        $attrs = $nodeUxon->getProperty('attributes');
        if ($attrs instanceof UxonObject && $attrs->hasProperty(self::NODE_ATTRIBUTE_CONFIG)) {
            $nodeUxon = $this->applyNodeEditorConfig($nodeUxon->copy(), $this->decodeJson($attrs->getProperty(self::NODE_ATTRIBUTE_CONFIG)));
        }
        return parent::renderNode($nodeUxon);
    }
    
    /**
     * Applies changes from the action editor dialog to the name and icon of action edges
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::renderEdge()
     */
    public function renderEdge(UxonObject $edgeUxon) : GraphEdgeInterface
    {
        $edge = parent::renderEdge($edgeUxon);
        if ($edge instanceof ActionEdge && $edge->isEditable()) {
            $look = $this->getActionLook($edge->getActionAlias() ?? '', $edge->getAttributes()->toArray());
            $edge->setName($look['name']);
            $edge->setDescription($look['description']);
            $edge->setIcon($look['icon']);
            $edge->setIconSet($look['icon_set']);
        }
        return $edge;
    }
    
    /**
     * Fills the `attributes` of every node with the data for the node editor dialog
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::createNode()
     */
    protected function createNode(UxonObject $nodeUxon) : GraphNodeInterface
    {
        $node = parent::createNode($nodeUxon);
        $node->setAttributes(new UxonObject([
            self::NODE_ATTRIBUTE_CONFIG => $this->getNodeEditorConfig($node)->toJson(true),
            self::NODE_ATTRIBUTE_PROTOTYPE => $this->getNodeEditorConfigPrototype($node),
            self::NODE_ATTRIBUTE_OBJECT => $this->getAttributes()->getProperty('OBJECT')
        ]));
        return $node;
    }
    
    /**
     * Returns the meta object of the behavior
     * 
     * @return \exface\Core\Interfaces\Model\MetaObjectInterface
     */
    protected function getBehaviorObject()
    {
        return MetaObjectFactory::createFromString($this->getWorkbench(), $this->getAttributes()->getProperty('OBJECT'));
    }
    
    /**
     * The graph properties dialog is the regular editor of the behavior - with its complete configuration
     * 
     * The dialog shows the whole behavior configuration including the graph-owned properties (e.g. `states`),
     * but without the `_diagram`. Like all editors of the NodeEditor, it does not save anything, but sends its
     * data back to the editor. Changes of graph-owned properties rebuild the nodes and edges.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getButtonToEditGraph()
     */
    public function getButtonToEditGraph() : ?UxonObject
    {
        return new UxonObject([
            'caption' => $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.NODEEDITOR.EDIT_GRAPH'),
            'icon' => 'cog',
            'action' => [
                'alias' => 'exface.Core.ShowObjectEditDialog',
                'object_alias' => self::OBJECT_ALIAS_BEHAVIOR
            ]
        ]);
    }
    
    /**
     * Nodes are edited in a dialog with a UXON editor for their configuration
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getButtonToEditNode()
     */
    public function getButtonToEditNode() : ?UxonObject
    {
        $translator = $this->getWorkbench()->getCoreApp()->getTranslator();
        return new UxonObject([
            'caption' => $translator->translate('WIDGET.NODEEDITOR.EDIT'),
            'action' => [
                'alias' => 'exface.Core.ShowDialog',
                'object_alias' => self::OBJECT_ALIAS_BEHAVIOR,
                'dialog' => [
                    'caption' => $translator->translate('WIDGET.NODEEDITOR.EDIT'),
                    'width' => 2,
                    'widgets' => [
                        ['widget_type' => 'InputHidden', 'data_column_name' => self::NODE_ATTRIBUTE_PROTOTYPE, 'id' => 'ne_node_prototype'],
                        ['widget_type' => 'InputHidden', 'data_column_name' => self::NODE_ATTRIBUTE_OBJECT, 'id' => 'ne_node_object'],
                        [
                            'widget_type' => 'InputUxon',
                            'data_column_name' => self::NODE_ATTRIBUTE_CONFIG,
                            'hide_caption' => true,
                            'schema' => 'behavior',
                            'width' => 'max',
                            'height' => 'max',
                            'root_object' => '=ne_node_object',
                            'root_prototype' => '=ne_node_prototype'
                        ]
                    ]
                ]
            ]
        ]);
    }
    
    /**
     * Action edges are edited in the regular editor of the action
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getButtonToEditEdge()
     */
    public function getButtonToEditEdge() : ?UxonObject
    {
        return new UxonObject([
            'action' => [
                'alias' => 'exface.Core.ShowObjectEditDialog',
                'object_alias' => self::OBJECT_ALIAS_ACTION
            ]
        ]);
    }
    
    /**
     * Keeps the graph attributes in sync with its properties before exporting
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $attrs = $this->getAttributes()->copy();
        $attrs->setProperty('NAME', $this->getName());
        $attrs->setProperty('DESCRIPTION', $this->getDescription());
        $this->setAttributes($attrs);
        return parent::exportUxonObject();
    }
    
    /**
     * Returns the system attribute values from the given attributes - required to update a record
     * 
     * @param string $objectAlias
     * @param UxonObject $attributes
     * @param string $label
     * @throws NodeGraphValidationError
     * @return array
     */
    protected function getSystemValues(string $objectAlias, UxonObject $attributes, string $label) : array
    {
        $values = [];
        foreach ($this->getSystemAttributeAliases($objectAlias) as $alias) {
            $val = $attributes->getProperty($alias);
            if ($val === null || $val === '') {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.MISSING_SYSTEM_ATTRIBUTES', [
                    '%element%' => $label,
                    '%attribute%' => $alias
                ]));
            }
            $values[$alias] = $val;
        }
        return $values;
    }
    
    /**
     * 
     * @param string $objectAlias
     * @return string[]
     */
    protected function getSystemAttributeAliases(string $objectAlias) : array
    {
        if (! array_key_exists($objectAlias, $this->systemAttributeAliases)) {
            $aliases = [];
            foreach (MetaObjectFactory::createFromString($this->getWorkbench(), $objectAlias)->getAttributes()->getSystem() as $attr) {
                $aliases[] = $attr->getAlias();
            }
            $this->systemAttributeAliases[$objectAlias] = $aliases;
        }
        return $this->systemAttributeAliases[$objectAlias];
    }
    
    /**
     * Returns the JSON for a UXON column or NULL if the UXON is empty
     * 
     * @param UxonObject $uxon
     * @return string|NULL
     */
    protected function encodeJson(UxonObject $uxon) : ?string
    {
        return $uxon->isEmpty() ? null : $uxon->toJson();
    }
    
    /**
     * 
     * @param mixed $value
     * @return UxonObject
     */
    protected function decodeJson($value) : UxonObject
    {
        switch (true) {
            case $value instanceof UxonObject:
                return $value->copy();
            case is_array($value):
                return new UxonObject($value);
            case $value === null || $value === '':
                return new UxonObject();
        }
        return UxonObject::fromJson((string) $value);
    }
}
