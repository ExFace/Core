<?php
namespace exface\Core\Workflows;

use exface\Core\CommonLogic\Selectors\WorkflowSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractGraphEdge;
use exface\Core\CommonLogic\Workflows\AbstractGraphNode;
use exface\Core\CommonLogic\Workflows\AbstractNodeGraph;
use exface\Core\CommonLogic\Workflows\NodeTemplateGroup;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\SortingDirectionsDataType;
use exface\Core\Exceptions\Workflows\NodeGraphConcurrentWriteError;
use exface\Core\Exceptions\Workflows\NodeGraphRuntimeError;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\WorkflowFactory;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\Selectors\VersionedSelectorInterface;
use exface\Core\Interfaces\Selectors\WorkflowSelectorInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Workflows\Edges\GenericEdge;
use exface\Core\Workflows\Nodes\GenericNode;
use exface\Core\Workflows\Nodes\GroupNode;

/**
 * A freely definable node graph - not necessarily a workflow - stored in the generic workflow storage of the core.
 * 
 * Use generic node graphs for quick visualizations: e.g. to sketch a configurable flow of anything for a
 * client or to design node types for a new workflow prototype. Nodes can be any generic nodes or groups,
 * edges can connect any out-port to any in-port.
 * 
 * Graphs are edited in the NodeEditor. The graph itself, its nodes and edges are stored in the
 * objects `exface.Core.WORKFLOW`, `exface.Core.WORKFLOW_NODE` and `exface.Core.WORKFLOW_EDGE`.
 * If the graph belongs to an app, it is exported with the model of that app.
 * 
 * ## Node templates
 * 
 * This prototype has only a few built-in templates (generic node and group). Additional templates
 * can be created from nodes in the editor directly. They are saved in `templates_for_nodes` of the
 * graph configuration:
 * 
 * ```json
 * {
 *     "templates_for_nodes": [
 *         {
 *             "group_name": "Approvals",
 *             "nodes": [
 *                 {
 *                     "class": "\\exface\\Core\\Workflows\\Nodes\\GenericNode",
 *                     "name": "Review",
 *                     "icon": "user-check"
 *                 }
 *             ]
 *         }
 *     ]
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class GenericNodeGraph extends AbstractNodeGraph
{
    const OBJECT_ALIAS_GRAPH = 'exface.Core.WORKFLOW';
    
    const OBJECT_ALIAS_NODE = 'exface.Core.WORKFLOW_NODE';
    
    const OBJECT_ALIAS_EDGE = 'exface.Core.WORKFLOW_EDGE';
    
    /**
     * Columns edited in the editor dialogs. Their values in `attributes` win over the properties of the UXON model.
     */
    const EDITOR_COLUMNS_GRAPH = ['NAME', 'DESCRIPTION', 'ALIAS', 'APP', 'VERSION', 'CONFIG_UXON'];
    
    const EDITOR_COLUMNS_NODE = ['NAME', 'DESCRIPTION', 'ALIAS', 'PROTOTYPE_PATH', 'CONFIG_UXON'];
    
    const EDITOR_COLUMNS_EDGE = ['NAME', 'DESCRIPTION', 'PROTOTYPE_PATH', 'CONFIG_UXON'];
    
    /**
     * Columns, that contain JSON and need to be compared structurally
     */
    const JSON_COLUMNS = ['CONFIG_UXON', 'DIAGRAM_UXON'];
    
    const DEFAULT_VERSION = '1.0';
    
    private array $systemAttributeAliases = [];
    
    /**
     * 
     * @param WorkbenchInterface $workbench
     * @param WorkflowSelectorInterface|NULL $selector
     */
    public function __construct(WorkbenchInterface $workbench, ?WorkflowSelectorInterface $selector = null)
    {
        parent::__construct($workbench, $selector);
        if ($selector !== null) {
            $this->reload();
        }
    }
    
    /**
     * Returns the UID of the storage record of the graph or NULL if it was not saved yet
     * 
     * @return string|NULL
     */
    public function getUid() : ?string
    {
        $uid = $this->getAttributes()->getProperty('UID');
        return ($uid === null || $uid === '') ? null : $uid;
    }
    
    /**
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
        $version = $this->getAttributes()->getProperty('VERSION');
        return ($version === null || $version === '') ? null : $version;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getAliasWithNamespace()
     */
    public function getAliasWithNamespace() : ?string
    {
        $attrs = $this->getAttributes();
        $aliasWithNs = $attrs->getProperty('ALIAS_WITH_NS');
        if ($aliasWithNs !== null && $aliasWithNs !== '') {
            return $aliasWithNs;
        }
        $alias = $attrs->getProperty('ALIAS');
        $app = $attrs->getProperty('APP');
        if ($alias !== null && $alias !== '' && ($app === null || $app === '')) {
            return $alias;
        }
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getAliasWithNamespaceAndVersion()
     */
    public function getAliasWithNamespaceAndVersion() : ?string
    {
        $alias = $this->getAliasWithNamespace();
        if ($alias === null) {
            return null;
        }
        return $alias . VersionedSelectorInterface::VERSION_SEPARATOR . ($this->getVersion() ?? self::DEFAULT_VERSION);
    }
    
    /**
     * Returns `alias:version` if the alias is known, the UID if the graph is saved or the original selector
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getSelector()
     */
    public function getSelector() : ?WorkflowSelectorInterface
    {
        if (null !== $string = $this->getAliasWithNamespaceAndVersion()) {
            return new WorkflowSelector($this->getWorkbench(), $string);
        }
        if (null !== $uid = $this->getUid()) {
            return new WorkflowSelector($this->getWorkbench(), $uid);
        }
        return parent::getSelector();
    }
    
    /**
     * Applies the editor-owned `attributes` of the graph and replaces the inner model
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::update()
     */
    public function update(UxonObject $uxon) : NodeGraphInterface
    {
        return parent::update($this->applyGraphAttributes($uxon));
    }
    
    /**
     * Makes the imported properties win over the editor-owned columns of the current graph
     * 
     * The attributes of the current graph would overwrite the imported configuration (templates, etc.),
     * so only its storage-bound attributes (UID, alias, version, system attributes) are kept. The editor-owned
     * columns are rebuilt from the properties when the graph is exported.
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::buildUxonForReplaceContents()
     */
    protected function buildUxonForReplaceContents(UxonObject $imported) : UxonObject
    {
        $model = parent::buildUxonForReplaceContents($imported)->toArray();
        if (is_array($model['attributes'] ?? null)) {
            foreach (['NAME', 'DESCRIPTION', 'CONFIG_UXON'] as $col) {
                unset($model['attributes'][$col]);
            }
            if (empty($model['attributes'])) {
                unset($model['attributes']);
            }
        }
        return new UxonObject($model);
    }

    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::reload()
     */
    public function reload() : NodeGraphInterface
    {
        $uid = $this->getUid();
        $selector = $uid !== null ? new WorkflowSelector($this->getWorkbench(), $uid) : parent::getSelector();
        if ($selector === null) {
            // Nothing to reload for a graph, that was never saved
            return $this;
        }
        
        $graphRow = WorkflowFactory::findWorkflowRow($this->getWorkbench(), $selector, self::EDITOR_COLUMNS_GRAPH);
        $graphUid = $graphRow['UID'];
        
        $config = $this->decodeJson($graphRow['CONFIG_UXON'] ?? null);
        $diagram = $config->getProperty('diagram');
        $config->unsetProperty('diagram');
        $uxon = static::removeTopLevelProperties($config, self::COMMON_PROPERTIES);
        $uxon->setProperty('name', $graphRow['NAME']);
        $uxon->setProperty('description', $graphRow['DESCRIPTION']);
        if ($diagram instanceof UxonObject && ! $diagram->isEmpty()) {
            $uxon->setProperty('diagram', $diagram);
        }
        $uxon->setProperty('attributes', $this->buildGraphAttributesFromRow($graphRow, $config));
        
        $nodes = [];
        foreach ($this->readRows(self::OBJECT_ALIAS_NODE, $graphUid, ['WORKFLOW', 'PARENT_ALIAS', 'DIAGRAM_UXON']) as $row) {
            $nodeUxon = static::removeTopLevelProperties($this->decodeJson($row['CONFIG_UXON'] ?? null), AbstractGraphNode::COMMON_PROPERTIES);
            $nodeUxon->setProperty('class', $row['PROTOTYPE_PATH']);
            $nodeUxon->setProperty('alias', $row['ALIAS']);
            $nodeUxon->setProperty('name', $row['NAME']);
            $nodeUxon->setProperty('description', $row['DESCRIPTION']);
            $nodeUxon->setProperty('group_parent_alias', $row['PARENT_ALIAS']);
            $nodeUxon->setProperty('diagram', $this->decodeJson($row['DIAGRAM_UXON'] ?? null));
            $nodeUxon->setProperty('attributes', $this->extractAttributes(self::OBJECT_ALIAS_NODE, $row, self::EDITOR_COLUMNS_NODE));
            $nodes[] = $nodeUxon->toArray();
        }
        $uxon->setProperty('nodes', $nodes);
        
        $edges = [];
        foreach ($this->readRows(self::OBJECT_ALIAS_EDGE, $graphUid, ['WORKFLOW', 'FROM_NODE__ALIAS', 'FROM_PORT_ALIAS', 'TO_NODE__ALIAS', 'TO_PORT_ALIAS', 'DIAGRAM_UXON']) as $row) {
            $edgeUxon = static::removeTopLevelProperties($this->decodeJson($row['CONFIG_UXON'] ?? null), AbstractGraphEdge::COMMON_PROPERTIES);
            $edgeUxon->setProperty('class', $row['PROTOTYPE_PATH']);
            $edgeUxon->setProperty('name', $row['NAME']);
            $edgeUxon->setProperty('description', $row['DESCRIPTION']);
            $edgeUxon->setProperty('from_node_alias', $row['FROM_NODE__ALIAS']);
            $edgeUxon->setProperty('from_port_alias', $row['FROM_PORT_ALIAS']);
            $edgeUxon->setProperty('to_node_alias', $row['TO_NODE__ALIAS']);
            $edgeUxon->setProperty('to_port_alias', $row['TO_PORT_ALIAS']);
            $edgeUxon->setProperty('diagram', $this->decodeJson($row['DIAGRAM_UXON'] ?? null));
            $edgeUxon->setProperty('attributes', $this->extractAttributes(self::OBJECT_ALIAS_EDGE, $row, self::EDITOR_COLUMNS_EDGE));
            $edges[] = $edgeUxon->toArray();
        }
        $uxon->setProperty('edges', $edges);
        
        $this->update($uxon);
        return $this;
    }
    
    /**
     * Saves only really changed records of the graph, its nodes and edges in a single transaction.
     * 
     * - Records of nodes and edges, that are not part of the graph anymore, are deleted
     * - Changed records are updated using the original system attributes (e.g. `MODIFIED_ON`) from
     * their `attributes`. Thus, the regular `TimeStampingBehavior` detects concurrent changes.
     * - New nodes and edges (without UID) are created
     * - Unchanged records are not touched at all
     * 
     * After saving, the graph is reloaded from the storage to get the new UIDs and system attributes.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::save()
     */
    public function save(?DataTransactionInterface $transaction = null) : NodeGraphInterface
    {
        $this->validate();
        if ($this->getName() === '') {
            throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.GRAPH_WITHOUT_NAME'));
        }
        
        $ownTransaction = $transaction === null;
        $transaction = $transaction ?? $this->getWorkbench()->data()->startTransaction();
        try {
            $wasNew = $this->isNew();
            $graphUid = $this->saveGraphRow($transaction);
            $this->saveNodesAndEdges($graphUid, $wasNew, $transaction);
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
            throw new NodeGraphRuntimeError($this, 'Cannot save node graph "' . $this->getName() . '": ' . $e->getMessage(), null, $e);
        }
        
        // Reload the canonical graph with new UIDs and system attributes. NOTE: if an outer transaction
        // is used, the reloaded graph will only be persistent after that transaction is committed.
        $this->setAttributes($this->getAttributes()->setProperty('UID', $graphUid));
        $this->reload();
        return $this;
    }
    
    /**
     * Creates or updates the record of the graph itself and returns its UID
     * 
     * @param DataTransactionInterface $transaction
     * @return string
     */
    protected function saveGraphRow(DataTransactionInterface $transaction) : string
    {
        $attrs = $this->getAttributes();
        $config = $this->exportUxonConfig();
        if (! $this->getDiagram()->isEmpty()) {
            $config->setProperty('diagram', $this->getDiagram());
        }
        $target = [
            'NAME' => $this->getName(),
            'DESCRIPTION' => $this->getDescription(),
            'ALIAS' => $attrs->getProperty('ALIAS'),
            'APP' => $attrs->getProperty('APP'),
            'VERSION' => $this->getVersion() ?? self::DEFAULT_VERSION,
            'PROTOTYPE_PATH' => WorkflowFactory::getPrototypePath(get_class($this)),
            'CONFIG_UXON' => $this->encodeJson($config)
        ];
        
        if ($this->isNew()) {
            // Let the AliasGeneratingBehavior generate a missing alias - it needs an empty ALIAS column for that
            if ($target['ALIAS'] === null || $target['ALIAS'] === '') {
                $target['ALIAS'] = null;
            }
            if ($target['APP'] === null || $target['APP'] === '') {
                unset($target['APP']);
            }
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_GRAPH);
            $ds->addRow($target);
            $ds->dataCreate(false, $transaction);
            $uid = $ds->getUidColumn()->getValue(0);
            $this->checkGraphAliasUnique($uid);
            return $uid;
        }
        
        $uid = $this->getUid();
        $dbRows = $this->readRows(self::OBJECT_ALIAS_GRAPH, $uid, array_keys($target), 'UID');
        if (empty($dbRows)) {
            throw new NodeGraphConcurrentWriteError($this, $this->translate('WORKFLOWS.ERROR.GRAPH_DELETED', [
                '%graph%' => $this->getName()
            ]));
        }
        if ($this->isRowChanged($target, $dbRows[$uid])) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_GRAPH);
            $ds->addRow(array_merge($this->getSystemValues(self::OBJECT_ALIAS_GRAPH, $attrs, $this->getName()), $target));
            $ds->dataUpdate(false, $transaction);
            $this->checkGraphAliasUnique($uid);
        }
        return $uid;
    }
    
    /**
     * Makes sure, no other graph has the same alias and version in the same app
     * 
     * This is checked after writing because the alias may be generated by a behavior. The database
     * cannot check this reliably because most databases do not treat NULL values in unique keys as
     * equal - this would allow duplicates for graphs, that do not belong to an app.
     * 
     * @param string $uid
     * @throws NodeGraphValidationError
     * @return void
     */
    protected function checkGraphAliasUnique(string $uid) : void
    {
        $row = WorkflowFactory::findWorkflowRow($this->getWorkbench(), new WorkflowSelector($this->getWorkbench(), $uid), ['ALIAS']);
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), self::OBJECT_ALIAS_GRAPH);
        $ds->getColumns()->addFromUidAttribute();
        $ds->getFilters()->addConditionFromString('ALIAS_WITH_NS', $row['ALIAS_WITH_NS'], ComparatorDataType::EQUALS);
        $ds->getFilters()->addConditionFromString('VERSION', $row['VERSION'], ComparatorDataType::EQUALS);
        $ds->getFilters()->addConditionFromString('UID', $uid, ComparatorDataType::EQUALS_NOT);
        $ds->dataRead();
        if (! $ds->isEmpty()) {
            throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.DUPLICATE_GRAPH_ALIAS', [
                '%alias%' => $row['ALIAS_WITH_NS'],
                '%version%' => $row['VERSION']
            ]));
        }
        return;
    }
    
    /**
     * Deletes, updates and creates node and edge records as needed
     * 
     * @param string $graphUid
     * @param bool $graphIsNew
     * @param DataTransactionInterface $transaction
     * @return void
     */
    protected function saveNodesAndEdges(string $graphUid, bool $graphIsNew, DataTransactionInterface $transaction) : void
    {
        $wb = $this->getWorkbench();
        $dbNodes = $graphIsNew ? [] : $this->readRows(self::OBJECT_ALIAS_NODE, $graphUid, ['WORKFLOW', 'PARENT_ALIAS', 'DIAGRAM_UXON']);
        $dbEdges = $graphIsNew ? [] : $this->readRows(self::OBJECT_ALIAS_EDGE, $graphUid, ['WORKFLOW', 'FROM_NODE', 'FROM_PORT_ALIAS', 'TO_NODE', 'TO_PORT_ALIAS', 'DIAGRAM_UXON']);
        
        // Sort nodes into those to update (changed only) and those to create
        $nodeUidsByAlias = [];
        $nodeRowsToUpdate = [];
        $nodeRowsToCreate = [];
        $keptNodeUids = [];
        foreach ($this->getNodes() as $node) {
            $target = $this->buildNodeRow($node, $graphUid);
            $uid = $this->getUidFromAttributes($node->getAttributes());
            if ($uid === null) {
                $nodeRowsToCreate[] = $target;
                continue;
            }
            if (! array_key_exists($uid, $dbNodes)) {
                throw new NodeGraphConcurrentWriteError($this, $this->translate('WORKFLOWS.ERROR.NODE_DELETED', [
                    '%node%' => $node->getName()
                ]));
            }
            $keptNodeUids[$uid] = true;
            $nodeUidsByAlias[$node->getAlias()] = $uid;
            if ($this->isRowChanged($target, $dbNodes[$uid])) {
                $nodeRowsToUpdate[] = array_merge($this->getSystemValues(self::OBJECT_ALIAS_NODE, $node->getAttributes(), $node->getName()), $target);
            }
        }
        
        // Same for edges, except that node references can only be resolved after the nodes were created
        $keptEdgeUids = [];
        foreach ($this->getEdges() as $edge) {
            $uid = $this->getUidFromAttributes($edge->getAttributes());
            if ($uid === null) {
                continue;
            }
            if (! array_key_exists($uid, $dbEdges)) {
                throw new NodeGraphConcurrentWriteError($this, $this->translate('WORKFLOWS.ERROR.EDGE_DELETED', [
                    '%from%' => $edge->getFromNodeAlias(),
                    '%to%' => $edge->getToNodeAlias()
                ]));
            }
            $keptEdgeUids[$uid] = true;
        }
        
        // Delete edges first, then nodes - otherwise the edges would block deleting their nodes
        $this->deleteRows(self::OBJECT_ALIAS_EDGE, array_diff_key($dbEdges, $keptEdgeUids), $transaction);
        $this->deleteRows(self::OBJECT_ALIAS_NODE, array_diff_key($dbNodes, $keptNodeUids), $transaction);
        
        if (! empty($nodeRowsToUpdate)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($wb, self::OBJECT_ALIAS_NODE);
            $ds->addRows($nodeRowsToUpdate);
            $ds->dataUpdate(false, $transaction);
        }
        if (! empty($nodeRowsToCreate)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($wb, self::OBJECT_ALIAS_NODE);
            $ds->addRows($nodeRowsToCreate);
            $ds->dataCreate(false, $transaction);
            foreach ($ds->getRows() as $row) {
                $nodeUidsByAlias[$row['ALIAS']] = $row['UID'];
            }
        }
        
        $edgeRowsToUpdate = [];
        $edgeRowsToCreate = [];
        foreach ($this->getEdges() as $edge) {
            $target = $this->buildEdgeRow($edge, $graphUid, $nodeUidsByAlias);
            $uid = $this->getUidFromAttributes($edge->getAttributes());
            if ($uid === null) {
                $edgeRowsToCreate[] = $target;
            } elseif ($this->isRowChanged($target, $dbEdges[$uid])) {
                $edgeRowsToUpdate[] = array_merge($this->getSystemValues(self::OBJECT_ALIAS_EDGE, $edge->getAttributes(), $edge->getFromNodeAlias() . ' -> ' . $edge->getToNodeAlias()), $target);
            }
        }
        if (! empty($edgeRowsToUpdate)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($wb, self::OBJECT_ALIAS_EDGE);
            $ds->addRows($edgeRowsToUpdate);
            $ds->dataUpdate(false, $transaction);
        }
        if (! empty($edgeRowsToCreate)) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($wb, self::OBJECT_ALIAS_EDGE);
            $ds->addRows($edgeRowsToCreate);
            $ds->dataCreate(false, $transaction);
        }
        return;
    }
    
    /**
     * Returns the storage row for a node (without system attributes)
     * 
     * @param GraphNodeInterface $node
     * @param string $graphUid
     * @return array
     */
    protected function buildNodeRow(GraphNodeInterface $node, string $graphUid) : array
    {
        $diagram = $node->getDiagram();
        return [
            'WORKFLOW' => $graphUid,
            'NAME' => $node->getName(),
            'DESCRIPTION' => $node->getDescription(),
            'ALIAS' => $node->getAlias(),
            'PARENT_ALIAS' => $node->getGroupParentAlias(),
            'PROTOTYPE_PATH' => WorkflowFactory::getPrototypePath(get_class($node)),
            'CONFIG_UXON' => $this->encodeJson($node->exportUxonConfig()),
            'DIAGRAM_UXON' => $this->encodeJson($diagram)
        ];
    }
    
    /**
     * Returns the storage row for an edge (without system attributes)
     * 
     * @param GraphEdgeInterface $edge
     * @param string $graphUid
     * @param string[] $nodeUidsByAlias
     * @return array
     */
    protected function buildEdgeRow(GraphEdgeInterface $edge, string $graphUid, array $nodeUidsByAlias) : array
    {
        return [
            'WORKFLOW' => $graphUid,
            'NAME' => $edge->getName(),
            'DESCRIPTION' => $edge->getDescription(),
            'FROM_NODE' => $nodeUidsByAlias[$edge->getFromNodeAlias()],
            'FROM_PORT_ALIAS' => $edge->getFromPortAlias(),
            'TO_NODE' => $nodeUidsByAlias[$edge->getToNodeAlias()],
            'TO_PORT_ALIAS' => $edge->getToPortAlias(),
            'PROTOTYPE_PATH' => WorkflowFactory::getPrototypePath(get_class($edge)),
            'CONFIG_UXON' => $this->encodeJson($edge->exportUxonConfig()),
            'DIAGRAM_UXON' => $this->encodeJson($edge->getDiagram())
        ];
    }
    
    /**
     * Applies editor-owned graph attributes to the graph UXON: attributes win over the UXON properties
     * 
     * The `diagram` is never taken from the attributes as it is changed by the editor directly.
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
        if ($attrs->hasProperty('CONFIG_UXON')) {
            $config = static::removeTopLevelProperties($this->decodeJson($attrs->getProperty('CONFIG_UXON')), self::COMMON_PROPERTIES);
            $uxon = $this->replaceConfig($uxon, $config, self::COMMON_PROPERTIES);
        }
        return $uxon;
    }
    
    /**
     * Applies editor-owned node attributes to the node UXON: attributes win over the UXON properties
     * 
     * Diagram information and the group membership are never taken from the attributes as they are
     * changed by the editor directly. A missing alias in the attributes keeps the alias of the UXON.
     * 
     * @param UxonObject $uxon
     * @return UxonObject
     */
    protected function applyNodeAttributes(UxonObject $uxon) : UxonObject
    {
        $attrs = $uxon->getProperty('attributes');
        if (! $attrs instanceof UxonObject || $attrs->isEmpty()) {
            return $uxon;
        }
        $uxon = $uxon->copy();
        $proto = $attrs->getProperty('PROTOTYPE_PATH');
        if ($proto !== null && $proto !== '') {
            $uxon->setProperty('class', $proto);
        }
        $alias = $attrs->getProperty('ALIAS');
        if ($alias !== null && $alias !== '') {
            $uxon->setProperty('alias', $alias);
        }
        if ($attrs->hasProperty('NAME')) {
            $uxon->setProperty('name', $attrs->getProperty('NAME'));
        }
        if ($attrs->hasProperty('DESCRIPTION')) {
            $uxon->setProperty('description', $attrs->getProperty('DESCRIPTION'));
        }
        if ($attrs->hasProperty('CONFIG_UXON')) {
            $config = static::removeTopLevelProperties($this->decodeJson($attrs->getProperty('CONFIG_UXON')), AbstractGraphNode::COMMON_PROPERTIES);
            $uxon = $this->replaceConfig($uxon, $config, AbstractGraphNode::COMMON_PROPERTIES);
        }
        return $uxon;
    }
    
    /**
     * Applies editor-owned edge attributes to the edge UXON: attributes win over the UXON properties
     * 
     * The connected nodes and ports as well as diagram information are never taken from the attributes.
     * 
     * @param UxonObject $uxon
     * @return UxonObject
     */
    protected function applyEdgeAttributes(UxonObject $uxon) : UxonObject
    {
        $attrs = $uxon->getProperty('attributes');
        if (! $attrs instanceof UxonObject || $attrs->isEmpty()) {
            return $uxon;
        }
        $uxon = $uxon->copy();
        $proto = $attrs->getProperty('PROTOTYPE_PATH');
        if ($proto !== null && $proto !== '') {
            $uxon->setProperty('class', $proto);
        }
        if ($attrs->hasProperty('NAME')) {
            $uxon->setProperty('name', $attrs->getProperty('NAME'));
        }
        if ($attrs->hasProperty('DESCRIPTION')) {
            $uxon->setProperty('description', $attrs->getProperty('DESCRIPTION'));
        }
        if ($attrs->hasProperty('CONFIG_UXON')) {
            $config = static::removeTopLevelProperties($this->decodeJson($attrs->getProperty('CONFIG_UXON')), AbstractGraphEdge::COMMON_PROPERTIES);
            $uxon = $this->replaceConfig($uxon, $config, AbstractGraphEdge::COMMON_PROPERTIES);
        }
        return $uxon;
    }
    
    /**
     * Returns a copy of the UXON without the given properties - only on the top level, not in nested objects
     * 
     * In contrast to `UxonObject::withPropertiesRemoved()`, nested objects like ports or template nodes
     * keep their properties.
     * 
     * @param UxonObject $uxon
     * @param string[] $propertyNames
     * @return UxonObject
     */
    protected static function removeTopLevelProperties(UxonObject $uxon, array $propertyNames) : UxonObject
    {
        $result = $uxon->copy();
        foreach ($propertyNames as $prop) {
            $result->unsetProperty($prop);
        }
        return $result;
    }
    
    /**
     * Replaces all non-common properties of the given UXON by the given configuration
     * 
     * @param UxonObject $uxon
     * @param UxonObject $config
     * @param string[] $commonProperties
     * @return UxonObject
     */
    protected function replaceConfig(UxonObject $uxon, UxonObject $config, array $commonProperties) : UxonObject
    {
        $result = new UxonObject();
        foreach ($uxon->getPropertiesAll() as $prop => $val) {
            if (in_array($prop, $commonProperties, true)) {
                $result->setProperty($prop, $val);
            }
        }
        foreach ($config->getPropertiesAll() as $prop => $val) {
            $result->setProperty($prop, $val);
        }
        return $result;
    }
    
    /**
     * Instantiates a node from the editor model - the model properties are authoritative here
     * 
     * Editor attributes are only applied when rendering a node (see `renderNode()`). Thus, changes
     * made by the editor directly to the model (e.g. renaming a node inline) cannot be overwritten
     * by stale attributes when the graph is updated.
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::createNode()
     */
    protected function createNode(UxonObject $nodeUxon) : GraphNodeInterface
    {
        $node = parent::createNode($nodeUxon);
        $this->syncNodeAttributes($node);
        return $node;
    }
    
    /**
     * Instantiates an edge from the editor model - the model properties are authoritative here
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::createEdge()
     */
    protected function createEdge(UxonObject $edgeUxon) : GraphEdgeInterface
    {
        $edge = parent::createEdge($edgeUxon);
        $this->syncEdgeAttributes($edge);
        return $edge;
    }
    
    /**
     * Applies the editor-owned attributes (e.g. from the node editor dialog) and returns the resulting node
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::renderNode()
     */
    public function renderNode(UxonObject $nodeUxon) : GraphNodeInterface
    {
        $node = parent::renderNode($this->applyNodeAttributes($nodeUxon));
        // The alias might have been generated after the node was created
        $this->syncNodeAttributes($node);
        return $node;
    }
    
    /**
     * Applies the editor-owned attributes (e.g. from the edge editor dialog) and returns the resulting edge
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::renderEdge()
     */
    public function renderEdge(UxonObject $edgeUxon) : GraphEdgeInterface
    {
        return parent::renderEdge($this->applyEdgeAttributes($edgeUxon));
    }
    
    /**
     * Fills the `attributes` of the node with the editor-owned columns while preserving its system attributes
     * 
     * @param GraphNodeInterface $node
     * @return GraphNodeInterface
     */
    protected function syncNodeAttributes(GraphNodeInterface $node) : GraphNodeInterface
    {
        $attrs = $this->extractSystemAttributes(self::OBJECT_ALIAS_NODE, $node->getAttributes());
        $attrs->setProperty('NAME', $node->getName());
        $attrs->setProperty('DESCRIPTION', $node->getDescription());
        $attrs->setProperty('ALIAS', $node->getAlias());
        $attrs->setProperty('PROTOTYPE_PATH', WorkflowFactory::getPrototypePath(get_class($node)));
        $attrs->setProperty('CONFIG_UXON', $this->encodeJson($node->exportUxonConfig()));
        $node->setAttributes($attrs);
        return $node;
    }
    
    /**
     * Fills the `attributes` of the edge with the editor-owned columns while preserving its system attributes
     * 
     * @param GraphEdgeInterface $edge
     * @return GraphEdgeInterface
     */
    protected function syncEdgeAttributes(GraphEdgeInterface $edge) : GraphEdgeInterface
    {
        $attrs = $this->extractSystemAttributes(self::OBJECT_ALIAS_EDGE, $edge->getAttributes());
        $attrs->setProperty('NAME', $edge->getName());
        $attrs->setProperty('DESCRIPTION', $edge->getDescription());
        $attrs->setProperty('PROTOTYPE_PATH', WorkflowFactory::getPrototypePath(get_class($edge)));
        $attrs->setProperty('CONFIG_UXON', $this->encodeJson($edge->exportUxonConfig()));
        $edge->setAttributes($attrs);
        return $edge;
    }
    
    /**
     * Fills the `attributes` of the graph with the editor-owned columns while preserving system and storage-only attributes
     * 
     * @return NodeGraphInterface
     */
    protected function syncGraphAttributes() : NodeGraphInterface
    {
        $current = $this->getAttributes();
        $attrs = $this->extractSystemAttributes(self::OBJECT_ALIAS_GRAPH, $current);
        foreach (['ALIAS', 'APP', 'ALIAS_WITH_NS'] as $col) {
            if ($current->hasProperty($col)) {
                $attrs->setProperty($col, $current->getProperty($col));
            }
        }
        $attrs->setProperty('VERSION', $this->getVersion() ?? self::DEFAULT_VERSION);
        $attrs->setProperty('NAME', $this->getName());
        $attrs->setProperty('DESCRIPTION', $this->getDescription());
        $attrs->setProperty('PROTOTYPE_PATH', WorkflowFactory::getPrototypePath(get_class($this)));
        $attrs->setProperty('CONFIG_UXON', $this->encodeJson($this->exportUxonConfig()));
        $this->setAttributes($attrs);
        return $this;
    }
    
    /**
     * Makes sure the attributes of the graph, nodes and edges are in sync with their properties before exporting
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $this->syncGraphAttributes();
        foreach ($this->getNodes() as $node) {
            $this->syncNodeAttributes($node);
        }
        foreach ($this->getEdges() as $edge) {
            $this->syncEdgeAttributes($edge);
        }
        return parent::exportUxonObject();
    }
    
    /**
     * 
     * @param array $row
     * @param UxonObject $configWithoutDiagram
     * @return UxonObject
     */
    protected function buildGraphAttributesFromRow(array $row, UxonObject $configWithoutDiagram) : UxonObject
    {
        $attrs = $this->extractAttributes(self::OBJECT_ALIAS_GRAPH, $row, self::EDITOR_COLUMNS_GRAPH);
        $attrs->setProperty('ALIAS_WITH_NS', $row['ALIAS_WITH_NS'] ?? null);
        $attrs->setProperty('PROTOTYPE_PATH', $row['PROTOTYPE_PATH'] ?? null);
        $attrs->setProperty('CONFIG_UXON', $this->encodeJson($configWithoutDiagram));
        return $attrs;
    }
    
    /**
     * Returns the system attributes and the given columns of a storage row as `attributes` UXON
     * 
     * @param string $objectAlias
     * @param array $row
     * @param string[] $columns
     * @return UxonObject
     */
    protected function extractAttributes(string $objectAlias, array $row, array $columns) : UxonObject
    {
        $attrs = new UxonObject();
        foreach (array_merge($this->getSystemAttributeAliases($objectAlias), $columns) as $col) {
            $attrs->setProperty($col, $row[$col] ?? null);
        }
        return $attrs;
    }
    
    /**
     * Returns a UXON with only the system attributes (UID, MODIFIED_ON, etc.) from the given attributes
     * 
     * @param string $objectAlias
     * @param UxonObject $attributes
     * @return UxonObject
     */
    protected function extractSystemAttributes(string $objectAlias, UxonObject $attributes) : UxonObject
    {
        $result = new UxonObject();
        foreach ($this->getSystemAttributeAliases($objectAlias) as $alias) {
            if ($attributes->hasProperty($alias)) {
                $result->setProperty($alias, $attributes->getProperty($alias));
            }
        }
        return $result;
    }
    
    /**
     * Returns the system attribute values for an update: the original values from the editor
     * 
     * The system attributes from the editor are the original ones from the moment of loading. Passing
     * them unchanged allows the `TimeStampingBehavior` to detect concurrent changes. If they are missing,
     * the record cannot be checked for concurrent changes, so an error is thrown instead of silently
     * using the current values from the storage.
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
     * 
     * @param UxonObject $attributes
     * @return string|NULL
     */
    protected function getUidFromAttributes(UxonObject $attributes) : ?string
    {
        $uid = $attributes->getProperty('UID');
        return ($uid === null || $uid === '') ? null : $uid;
    }
    
    /**
     * Reads all rows of the given object belonging to a graph - indexed by UID
     * 
     * @param string $objectAlias
     * @param string $graphUid
     * @param string[] $extraColumns
     * @param string $filterAttributeAlias
     * @return array[]
     */
    protected function readRows(string $objectAlias, string $graphUid, array $extraColumns = [], string $filterAttributeAlias = 'WORKFLOW') : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), $objectAlias);
        $ds->getColumns()->addFromSystemAttributes();
        $columns = $objectAlias === self::OBJECT_ALIAS_GRAPH ? self::EDITOR_COLUMNS_GRAPH : ($objectAlias === self::OBJECT_ALIAS_NODE ? self::EDITOR_COLUMNS_NODE : self::EDITOR_COLUMNS_EDGE);
        $ds->getColumns()->addMultiple(array_unique(array_merge($columns, $extraColumns)));
        $ds->getFilters()->addConditionFromString($filterAttributeAlias, $graphUid, ComparatorDataType::EQUALS);
        $ds->getSorters()->addFromString('CREATED_ON', SortingDirectionsDataType::ASC);
        $ds->getSorters()->addFromString('UID', SortingDirectionsDataType::ASC);
        $ds->dataRead();
        $rows = [];
        foreach ($ds->getRows() as $row) {
            $rows[$row['UID']] = $row;
        }
        return $rows;
    }
    
    /**
     * 
     * @param string $objectAlias
     * @param array[] $dbRows
     * @param DataTransactionInterface $transaction
     * @return void
     */
    protected function deleteRows(string $objectAlias, array $dbRows, DataTransactionInterface $transaction) : void
    {
        if (empty($dbRows)) {
            return;
        }
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), $objectAlias);
        $sysAliases = $this->getSystemAttributeAliases($objectAlias);
        foreach ($dbRows as $row) {
            $ds->addRow(array_intersect_key($row, array_flip($sysAliases)));
        }
        $ds->dataDelete($transaction);
    }
    
    /**
     * Returns TRUE if any value of the target row differs from the current row in the storage
     * 
     * JSON values are compared structurally, empty values (NULL and '') are treated as equal and
     * prototype paths are compared case-insensitively.
     * 
     * @param array $targetRow
     * @param array $dbRow
     * @return bool
     */
    public static function isRowChanged(array $targetRow, array $dbRow) : bool
    {
        foreach ($targetRow as $col => $targetVal) {
            $dbVal = $dbRow[$col] ?? null;
            $targetEmpty = $targetVal === null || $targetVal === '';
            $dbEmpty = $dbVal === null || $dbVal === '';
            if ($targetEmpty || $dbEmpty) {
                if ($targetEmpty !== $dbEmpty) {
                    return true;
                }
                continue;
            }
            switch (true) {
                case in_array($col, self::JSON_COLUMNS, true):
                    $targetArr = is_array($targetVal) ? $targetVal : json_decode((string) $targetVal, true);
                    $dbArr = is_array($dbVal) ? $dbVal : json_decode((string) $dbVal, true);
                    // Compare raw strings if any of the values is not valid JSON
                    if (! is_array($targetArr) || ! is_array($dbArr)) {
                        if ((string) $targetVal !== (string) $dbVal) {
                            return true;
                        }
                        break;
                    }
                    if (static::normalizeJsonArray($targetArr) !== static::normalizeJsonArray($dbArr)) {
                        return true;
                    }
                    break;
                case $col === 'PROTOTYPE_PATH':
                    $normalize = function($path) {return mb_strtolower(trim(str_replace('\\', '/', $path), '/'));};
                    if ($normalize($targetVal) !== $normalize($dbVal)) {
                        return true;
                    }
                    break;
                default:
                    if ((string) $targetVal !== (string) $dbVal) {
                        return true;
                    }
            }
        }
        return false;
    }
    
    /**
     * Sorts the keys of JSON objects recursively, so that structurally equal JSON can be compared strictly
     * 
     * The order of list items is kept as it is meaningful (e.g. the order of ports).
     * 
     * @param array $array
     * @return array
     */
    protected static function normalizeJsonArray(array $array) : array
    {
        foreach ($array as $key => $val) {
            if (is_array($val)) {
                $array[$key] = static::normalizeJsonArray($val);
            }
        }
        if (! array_is_list($array)) {
            ksort($array);
        }
        return $array;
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
        try {
            return UxonObject::fromJson($value);
        } catch (\Throwable $e) {
            throw new NodeGraphValidationError($this, 'Invalid JSON configuration in node graph "' . $this->getName() . '": ' . $e->getMessage(), null, $e);
        }
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Workflows\AbstractNodeGraph::getNodeTemplateGroupsBuiltIn()
     */
    protected function getNodeTemplateGroupsBuiltIn() : array
    {
        return [
            new NodeTemplateGroup(new UxonObject([
                'group_name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_GENERIC'),
                'nodes' => [
                    [
                        'class' => '\\' . GenericNode::class,
                        'name' => $this->translate('WORKFLOWS.LIBRARY.GENERIC_NODE'),
                        'icon' => 'square-o'
                    ],
                    [
                        'class' => '\\' . GroupNode::class,
                        'name' => $this->translate('WORKFLOWS.LIBRARY.GROUP_NODE'),
                        'icon' => 'object-group',
                        'diagram' => ['width' => 320, 'height' => 180]
                    ]
                ]
            ]))
        ];
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getButtonToEditGraph()
     */
    public function getButtonToEditGraph() : ?UxonObject
    {
        // Do not use the default editor of the workflow object here: it contains tables with nodes and edges, 
        // that would save changes directly. Only edit the properties of the graph itself.
        return new UxonObject([
            'caption' => $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.NODEEDITOR.EDIT_GRAPH'),
            'icon' => 'cog',
            'action' => [
                'alias' => 'exface.Core.ShowDialog',
                'object_alias' => self::OBJECT_ALIAS_GRAPH,
                'dialog' => [
                    'widgets' => [
                        ['attribute_alias' => 'NAME'],
                        ['attribute_alias' => 'ALIAS'],
                        ['attribute_alias' => 'APP'],
                        ['attribute_alias' => 'VERSION'],
                        ['attribute_alias' => 'DESCRIPTION', 'height' => 3, 'width' => 'max'],
                        [
                            'attribute_alias' => 'CONFIG_UXON',
                            'widget_type' => 'InputUxon',
                            'hide_caption' => true,
                            'width' => 'max',
                            'height' => 'max',
                            'root_prototype' => WorkflowFactory::getPrototypePath(get_class($this))
                        ]
                    ]
                ]
            ]
        ]);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getButtonToEditNode()
     */
    public function getButtonToEditNode() : ?UxonObject
    {
        return new UxonObject([
            'action' => [
                'alias' => 'exface.Core.ShowObjectEditDialog',
                'object_alias' => self::OBJECT_ALIAS_NODE
            ]
        ]);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getButtonToEditEdge()
     */
    public function getButtonToEditEdge() : ?UxonObject
    {
        return new UxonObject([
            'action' => [
                'alias' => 'exface.Core.ShowObjectEditDialog',
                'object_alias' => self::OBJECT_ALIAS_EDGE
            ]
        ]);
    }
}
