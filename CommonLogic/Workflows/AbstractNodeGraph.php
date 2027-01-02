<?php
namespace exface\Core\CommonLogic\Workflows;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Workflows\NodeGraphValidationError;
use exface\Core\Factories\WorkflowFactory;
use exface\Core\Interfaces\Selectors\SelectorInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Interfaces\Workflows\EndNodeInterface;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\GraphGateInterface;
use exface\Core\Interfaces\Workflows\GraphLayoutRulesInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\NodeEditorOptionsInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Interfaces\Workflows\StartNodeInterface;
use exface\Core\Uxon\NodeGraphSchema;

/**
 * Base class for node graph prototypes: holds nodes, edges and templates and validates their structure.
 * 
 * This class does not know anything about the storage of the graph - this is up to the concrete
 * prototypes, that need to implement `reload()` and `save()`.
 * 
 * ## Graph-local aliases
 * 
 * Nodes are referenced by their aliases - never by storage UIDs. Missing aliases are generated from
 * the node name automatically: e.g. `Review ticket` becomes `review_ticket` (or `review_ticket_2` if
 * that alias is already taken).
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class AbstractNodeGraph implements NodeGraphInterface
{
    use ICanBeConvertedToUxonTrait {
        importUxonObject as importUxonObjectViaTrait;
    }
    
    /**
     * UXON properties common to all graphs - everything else is the prototype-specific configuration
     */
    const COMMON_PROPERTIES = ['class', 'selector', 'name', 'description', 'attributes', 'nodes', 'edges', 'diagram'];
    
    /**
     * Read-only properties exported for the NodeEditor - they are ignored when importing UXON
     */
    const READ_ONLY_PROPERTIES = ['class', 'selector', 'editor_options', 'layout'];
    
    const ALIAS_MAX_LENGTH = 100;
    
    private WorkbenchInterface $workbench;
    
    private ?SelectorInterface $selector = null;
    
    private ?string $name = null;
    
    private ?string $description = null;
    
    /**
     * @var GraphNodeInterface[]
     */
    private array $nodes = [];
    
    /**
     * @var GraphEdgeInterface[]
     */
    private array $edges = [];
    
    private ?UxonObject $attributes = null;
    
    private ?UxonObject $diagram = null;
    
    /**
     * @var NodeTemplateGroup[]
     */
    private array $userTemplateGroups = [];
    
    private ?UxonObject $edgeTemplatesUxon = null;
    
    /**
     * 
     * @param WorkbenchInterface $workbench
     * @param SelectorInterface|NULL $selector
     */
    public function __construct(WorkbenchInterface $workbench, ?SelectorInterface $selector = null)
    {
        $this->workbench = $workbench;
        $this->selector = $selector;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::getUxonSchemaClass()
     */
    public static function getUxonSchemaClass() : ?string
    {
        return NodeGraphSchema::class;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait::importUxonObject()
     */
    public function importUxonObject(UxonObject $uxon, array $skip_property_names = array())
    {
        // The class is handled by the factory and the selector is managed by the prototype. Editor options
        // are defined by the prototype too.
        $skip_property_names = array_merge($skip_property_names, self::READ_ONLY_PROPERTIES);
        $this->importUxonObjectViaTrait($uxon, $skip_property_names);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->workbench;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getSelector()
     */
    public function getSelector() : ?SelectorInterface
    {
        return $this->selector;
    }
    
    /**
     * 
     * @param SelectorInterface|NULL $selector
     * @return AbstractNodeGraph
     */
    protected function setSelector(?SelectorInterface $selector) : AbstractNodeGraph
    {
        $this->selector = $selector;
        return $this;
    }
    
    /**
     * Returns the options for the NodeEditor: what users can do with the graph
     * 
     * The options are exported as read-only `editor_options` for the editor - only those differing from the
     * defaults. By default, everything is allowed and the editor renders only the changed node or edge. Override 
     * this method to restrict the editor - e.g. if nodes and edges are derived from the configuration of another 
     * model component.
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getEditorOptions()
     */
    public function getEditorOptions() : NodeEditorOptionsInterface
    {
        return new NodeEditorOptions();
    }
    
    /**
     * Returns the default layout: a left-to-right flow without special rules - override to adjust it to the prototype
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getLayoutRules()
     */
    public function getLayoutRules() : GraphLayoutRulesInterface
    {
        return new GraphLayoutRules();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::update()
     */
    public function update(UxonObject $uxon) : NodeGraphInterface
    {
        $this->name = null;
        $this->description = null;
        $this->nodes = [];
        $this->edges = [];
        $this->attributes = null;
        $this->diagram = null;
        $this->userTemplateGroups = [];
        $this->edgeTemplatesUxon = null;
        $this->importUxonObject($uxon);
        $this->generateMissingNodeAliases();
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::replaceContents()
     */
    public function replaceContents(UxonObject $uxon) : NodeGraphInterface
    {
        return $this->update($this->buildUxonForReplaceContents($uxon));
    }
    
    /**
     * Turns the exported model of another graph into a model, that can replace the contents of this graph
     * 
     * - the identity of this graph is kept: `attributes` and - if already set - name and description
     * - the `attributes` of the imported nodes and edges belong to the storage records of the other
     * graph, so they are dropped. Nodes and edges are created as new records on the next save.
     * - the graph prototype of the imported model must be this prototype or one of its parents
     * 
     * Override this method to handle storage-specific attributes of the graph.
     * 
     * @param UxonObject $imported
     * @throws NodeGraphValidationError
     * @return UxonObject
     */
    protected function buildUxonForReplaceContents(UxonObject $imported) : UxonObject
    {
        $model = $imported->toArray();
        if (! is_array($model['nodes'] ?? null) || (isset($model['edges']) && ! is_array($model['edges']))) {
            throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.IMPORT_INVALID'));
        }
        
        $class = $model['class'] ?? null;
        if (is_string($class) && $class !== '') {
            $importedClass = WorkflowFactory::findPrototypeClass($this->getWorkbench(), $class, NodeGraphInterface::class);
            if (! is_a($this, $importedClass)) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.IMPORT_PROTOTYPE', [
                    '%imported%' => $importedClass,
                    '%current%' => '\\' . get_class($this)
                ]));
            }
        }
        unset($model['selector']);
        
        foreach (['nodes', 'edges'] as $key) {
            $items = [];
            foreach (($model[$key] ?? []) as $item) {
                if (! is_array($item)) {
                    throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.IMPORT_INVALID'));
                }
                unset($item['attributes']);
                $items[] = $item;
            }
            $model[$key] = $items;
        }
        
        if ($this->getName() !== '') {
            $model['name'] = $this->getName();
        }
        if ($this->getDescription() !== null) {
            $model['description'] = $this->getDescription();
        }
        
        unset($model['attributes']);
        $attributes = $this->getAttributes();
        if (! $attributes->isEmpty()) {
            $model['attributes'] = $attributes->toArray();
        }
        return new UxonObject($model);
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getName()
     */
    public function getName() : string
    {
        return $this->name ?? '';
    }
    
    /**
     * Name of the graph
     * 
     * @uxon-property name
     * @uxon-type string
     * @uxon-translatable true
     * 
     * @param string|NULL $value
     * @return NodeGraphInterface
     */
    public function setName(?string $value) : NodeGraphInterface
    {
        $this->name = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getDescription()
     */
    public function getDescription() : ?string
    {
        return $this->description;
    }
    
    /**
     * Description of the graph
     * 
     * @uxon-property description
     * @uxon-type string
     * @uxon-translatable true
     * 
     * @param string|NULL $value
     * @return NodeGraphInterface
     */
    public function setDescription(?string $value) : NodeGraphInterface
    {
        $this->description = ($value === '' ? null : $value);
        return $this;
    }
    
    /**
     * Data of the storage record behind the graph - managed by the graph prototype and the NodeEditor
     * 
     * @uxon-property attributes
     * @uxon-type object
     * 
     * @param UxonObject $data
     * @return NodeGraphInterface
     */
    public function setAttributes(?UxonObject $data) : NodeGraphInterface
    {
        $this->attributes = $data;
        return $this;
    }
    
    /**
     * 
     * @return UxonObject
     */
    public function getAttributes() : UxonObject
    {
        return $this->attributes ?? new UxonObject();
    }
    
    /**
     * Graph-level presentation information - managed by the NodeEditor
     * 
     * @uxon-property diagram
     * @uxon-type object
     * 
     * @param UxonObject $value
     * @return NodeGraphInterface
     */
    public function setDiagram(?UxonObject $value) : NodeGraphInterface
    {
        $this->diagram = $value;
        return $this;
    }
    
    /**
     * 
     * @return UxonObject
     */
    public function getDiagram() : UxonObject
    {
        return $this->diagram ?? new UxonObject();
    }
    
    /**
     * Complete list of nodes of the graph including those inside group nodes
     * 
     * @uxon-property nodes
     * @uxon-type \exface\Core\CommonLogic\Workflows\AbstractGraphNode[]
     * @uxon-template [{"class": "", "name": ""}]
     * 
     * @param UxonObject $arrayOfNodes
     * @return NodeGraphInterface
     */
    public function setNodes(?UxonObject $arrayOfNodes) : NodeGraphInterface
    {
        $this->nodes = [];
        foreach (($arrayOfNodes ?? new UxonObject())->getPropertiesAll() as $nodeUxon) {
            $this->addNode($this->createNode($nodeUxon));
        }
        return $this;
    }
    
    /**
     * Instantiates a node from a UXON model of the editor
     * 
     * Override this method to translate storage-specific data in the `attributes` of the node.
     * 
     * @param UxonObject $nodeUxon
     * @return GraphNodeInterface
     */
    protected function createNode(UxonObject $nodeUxon) : GraphNodeInterface
    {
        return WorkflowFactory::createNodeFromUxon($this, $nodeUxon);
    }
    
    /**
     * 
     * @param GraphNodeInterface $node
     * @return NodeGraphInterface
     */
    protected function addNode(GraphNodeInterface $node) : NodeGraphInterface
    {
        $this->nodes[] = $node;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getNodes()
     */
    public function getNodes() : array
    {
        return $this->nodes;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::hasNode()
     */
    public function hasNode(string $alias) : bool
    {
        foreach ($this->nodes as $node) {
            if ($node->getAlias() === $alias) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getNode()
     */
    public function getNode(string $alias) : GraphNodeInterface
    {
        foreach ($this->nodes as $node) {
            if ($node->getAlias() === $alias) {
                return $node;
            }
        }
        throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.NODE_NOT_FOUND', [
            '%alias%' => $alias,
            '%graph%' => $this->getName()
        ]));
    }
    
    /**
     * Complete list of edges of the graph
     * 
     * @uxon-property edges
     * @uxon-type \exface\Core\Workflows\Edges\GenericEdge[]
     * @uxon-template [{"from_node_alias": "", "from_port_alias": "out", "to_node_alias": "", "to_port_alias": "in"}]
     * 
     * @param UxonObject $arrayOfEdges
     * @return NodeGraphInterface
     */
    public function setEdges(?UxonObject $arrayOfEdges) : NodeGraphInterface
    {
        $this->edges = [];
        foreach (($arrayOfEdges ?? new UxonObject())->getPropertiesAll() as $edgeUxon) {
            $this->edges[] = $this->createEdge($edgeUxon);
        }
        return $this;
    }
    
    /**
     * Instantiates an edge from a UXON model of the editor
     * 
     * Override this method to translate storage-specific data in the `attributes` of the edge.
     * 
     * @param UxonObject $edgeUxon
     * @return GraphEdgeInterface
     */
    protected function createEdge(UxonObject $edgeUxon) : GraphEdgeInterface
    {
        return WorkflowFactory::createEdgeFromUxon($this, $edgeUxon);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getEdges()
     */
    public function getEdges() : array
    {
        return $this->edges;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::renderNode()
     */
    public function renderNode(UxonObject $nodeUxon) : GraphNodeInterface
    {
        $node = $this->createNode($nodeUxon);
        if ($node->getAlias() === null) {
            $node->setAlias($this->generateNodeAlias($node, $this->getNodeAliases()));
        }
        return $node;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::renderEdge()
     */
    public function renderEdge(UxonObject $edgeUxon) : GraphEdgeInterface
    {
        return $this->createEdge($edgeUxon);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::validate()
     */
    public function validate() : NodeGraphInterface
    {
        $this->generateMissingNodeAliases();
        
        // Node aliases must be unique (case-insensitive like most SQL collations) and valid
        $nodesByAlias = [];
        $aliasesLowercase = [];
        foreach ($this->nodes as $node) {
            $alias = $node->getAlias();
            if (array_key_exists(mb_strtolower($alias), $aliasesLowercase)) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.DUPLICATE_NODE_ALIAS', [
                    '%alias%' => $alias,
                    '%graph%' => $this->getName()
                ]));
            }
            $aliasesLowercase[mb_strtolower($alias)] = true;
            if (! static::isValidNodeAlias($alias)) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.INVALID_NODE_ALIAS', [
                    '%alias%' => $alias,
                    '%node%' => $node->getName()
                ]));
            }
            // Instantiate the ports to validate them too
            $node->getPorts();
            $nodesByAlias[$alias] = $node;
        }
        
        // Group parents must exist, be groups and must not produce cycles
        foreach ($this->nodes as $node) {
            $parentAlias = $node->getGroupParentAlias();
            $visited = [$node->getAlias()];
            while ($parentAlias !== null) {
                $parent = $nodesByAlias[$parentAlias] ?? null;
                switch (true) {
                    case $parent === null:
                        $reason = $this->translate('WORKFLOWS.ERROR.INVALID_GROUP_NOT_FOUND');
                        break;
                    case ! $parent->isGroup():
                        $reason = $this->translate('WORKFLOWS.ERROR.INVALID_GROUP_NOT_A_GROUP');
                        break;
                    case in_array($parentAlias, $visited, true):
                        $reason = $this->translate('WORKFLOWS.ERROR.INVALID_GROUP_CYCLE');
                        break;
                    default:
                        $reason = null;
                }
                if ($reason !== null) {
                    throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.INVALID_GROUP', [
                        '%node%' => $node->getName(),
                        '%group%' => $parentAlias,
                        '%reason%' => $reason
                    ]));
                }
                $visited[] = $parentAlias;
                $parentAlias = $parent->getGroupParentAlias();
            }
        }
        
        // Edges must connect an existing out-port to an existing in-port
        foreach ($this->edges as $edge) {
            $fromNode = $nodesByAlias[$edge->getFromNodeAlias()] ?? null;
            $toNode = $nodesByAlias[$edge->getToNodeAlias()] ?? null;
            foreach ([$edge->getFromNodeAlias() => $fromNode, $edge->getToNodeAlias() => $toNode] as $alias => $edgeNode) {
                if ($edgeNode === null) {
                    throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.EDGE_NODE_NOT_FOUND', [
                        '%alias%' => $alias,
                        '%graph%' => $this->getName()
                    ]));
                }
            }
            $fromPort = $fromNode->getPort($edge->getFromPortAlias());
            $toPort = $toNode->getPort($edge->getToPortAlias());
            // Nothing can lead into the start of a workflow and nothing can follow its end
            if ($toNode instanceof StartNodeInterface) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.EDGE_INTO_START_NODE', [
                    '%from%' => $fromNode->getName(),
                    '%to%' => $toNode->getName()
                ]));
            }
            if ($fromNode instanceof EndNodeInterface) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.EDGE_FROM_END_NODE', [
                    '%from%' => $fromNode->getName(),
                    '%to%' => $toNode->getName()
                ]));
            }
            // Gates of groups are also connectable from inside the group (see `GraphGateInterface`):
            // an in-gate is a start for the members, an out-gate is an end for them. Regular ports are not.
            $fromOk = $fromPort->isOut() || ($fromPort->isIn() && $fromPort instanceof GraphGateInterface && static::isInsideGroup($toNode, $fromNode, $nodesByAlias));
            $toOk = $toPort->isIn() || ($toPort->isOut() && $toPort instanceof GraphGateInterface && static::isInsideGroup($fromNode, $toNode, $nodesByAlias));
            if (! $fromOk || ! $toOk) {
                throw new NodeGraphValidationError($this, $this->translate('WORKFLOWS.ERROR.EDGE_PORT_DIRECTION', [
                    '%from%' => $fromNode->getName() . ':' . $fromPort->getAlias(),
                    '%to%' => $toNode->getName() . ':' . $toPort->getAlias()
                ]));
            }
        }
        
        return $this;
    }
    
    /**
     * Returns TRUE if the node is a (direct or indirect) member of the given group
     * 
     * @param GraphNodeInterface $node
     * @param GraphNodeInterface $group
     * @param GraphNodeInterface[] $nodesByAlias
     * @return bool
     */
    protected static function isInsideGroup(GraphNodeInterface $node, GraphNodeInterface $group, array $nodesByAlias) : bool
    {
        if (! $group->isGroup()) {
            return false;
        }
        $parentAlias = $node->getGroupParentAlias();
        $guard = 0;
        while ($parentAlias !== null && $guard++ < 100) {
            if ($parentAlias === $group->getAlias()) {
                return true;
            }
            $parent = $nodesByAlias[$parentAlias] ?? null;
            $parentAlias = $parent !== null ? $parent->getGroupParentAlias() : null;
        }
        return false;
    }
    
    /**
     * Returns TRUE if the given string can be used as graph-local alias of a node
     * 
     * Aliases may contain latin letters, digits, underscores and hyphens.
     * 
     * @param string|NULL $alias
     * @return bool
     */
    public static function isValidNodeAlias(?string $alias) : bool
    {
        return $alias !== null 
            && $alias !== '' 
            && mb_strlen($alias) <= self::ALIAS_MAX_LENGTH 
            && preg_match('/^[A-Za-z0-9_\-]+$/', $alias) === 1;
    }
    
    /**
     * Generates a unique graph-local alias for the given node from its name
     * 
     * @param GraphNodeInterface $node
     * @param string[] $takenAliases
     * @return string
     */
    public static function generateNodeAlias(GraphNodeInterface $node, array $takenAliases) : string
    {
        return static::generateAlias($node->getName(), $takenAliases);
    }
    
    /**
     * Generates a unique alias from the given name: lowercase latin letters, digits and underscores
     * 
     * Examples:
     * 
     * - `Review ticket` -> `review_ticket`
     * - `Prüfen` -> `prufen`
     * - `Review ticket` -> `review_ticket_2` if `review_ticket` is already taken
     * - `42` -> `node_42`
     * 
     * @param string $name
     * @param string[] $takenAliases
     * @return string
     */
    public static function generateAlias(string $name, array $takenAliases) : string
    {
        $alias = StringDataType::transliterate($name);
        $alias = mb_strtolower($alias);
        $alias = preg_replace('/[^a-z0-9_]+/', '_', $alias);
        $alias = trim(preg_replace('/_+/', '_', $alias), '_');
        if ($alias === '') {
            $alias = 'node';
        } elseif (is_numeric(mb_substr($alias, 0, 1))) {
            $alias = 'node_' . $alias;
        }
        // Reserve some space for the suffix
        $alias = mb_substr($alias, 0, self::ALIAS_MAX_LENGTH - 5);
        
        $taken = array_map('mb_strtolower', array_filter($takenAliases));
        $candidate = $alias;
        $i = 2;
        while (in_array(mb_strtolower($candidate), $taken, true)) {
            $candidate = $alias . '_' . $i;
            $i++;
        }
        return $candidate;
    }
    
    /**
     * Generates aliases for all nodes, that do not have one
     * 
     * @return NodeGraphInterface
     */
    protected function generateMissingNodeAliases() : NodeGraphInterface
    {
        $taken = $this->getNodeAliases();
        foreach ($this->nodes as $node) {
            if ($node->getAlias() === null) {
                $alias = $this->generateNodeAlias($node, $taken);
                $node->setAlias($alias);
                $taken[] = $alias;
            }
        }
        return $this;
    }
    
    /**
     * 
     * @return string[]
     */
    protected function getNodeAliases() : array
    {
        $aliases = [];
        foreach ($this->nodes as $node) {
            if (null !== $alias = $node->getAlias()) {
                $aliases[] = $alias;
            }
        }
        return $aliases;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::getNodeTemplateGroups()
     */
    public function getNodeTemplateGroups() : array
    {
        return array_merge($this->getNodeTemplateGroupsBuiltIn(), $this->userTemplateGroups);
    }
    
    /**
     * Returns the template groups, that come with the prototype (in contrast to user-defined ones)
     * 
     * @return NodeTemplateGroup[]
     */
    abstract protected function getNodeTemplateGroupsBuiltIn() : array;
    
    /**
     * Custom node templates created by users, organized in groups
     * 
     * Templates are full or partial node configurations including the `class` of the node prototype.
     * They are shown in the node library of the editor in addition to the templates of the prototype.
     * 
     * @uxon-property templates_for_nodes
     * @uxon-type \exface\Core\CommonLogic\Workflows\NodeTemplateGroup[]
     * @uxon-template [{"group_name": "", "nodes": [{"class": "", "name": ""}]}]
     * 
     * @param UxonObject $arrayOfGroups
     * @return NodeGraphInterface
     */
    public function setTemplatesForNodes(?UxonObject $arrayOfGroups) : NodeGraphInterface
    {
        $this->userTemplateGroups = [];
        foreach (($arrayOfGroups ?? new UxonObject())->getPropertiesAll() as $groupUxon) {
            if ($groupUxon instanceof UxonObject) {
                $this->userTemplateGroups[] = new NodeTemplateGroup($groupUxon, true);
            }
        }
        return $this;
    }
    
    /**
     * Custom edge templates - reserved for future use
     * 
     * @uxon-property templates_for_edges
     * @uxon-type object[]
     * 
     * @param UxonObject $arrayOfTemplates
     * @return NodeGraphInterface
     */
    public function setTemplatesForEdges(?UxonObject $arrayOfTemplates) : NodeGraphInterface
    {
        $this->edgeTemplatesUxon = $arrayOfTemplates;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Workflows\NodeGraphInterface::addNodeTemplate()
     */
    public function addNodeTemplate(GraphNodeInterface $node, string $groupName) : NodeGraphInterface
    {
        $template = $node->exportUxonObject();
        // Templates must not carry any instance-specific data
        foreach (['alias', 'attributes', 'group_parent_alias'] as $prop) {
            $template->unsetProperty($prop);
        }
        // Keep the size of the node, but not its position
        $diagram = $node->getDiagram()->extract(['width', 'height']);
        $template->unsetProperty('diagram');
        if (! $diagram->isEmpty()) {
            $template->setProperty('diagram', $diagram);
        }
        
        foreach ($this->userTemplateGroups as $group) {
            if (strcasecmp($group->getGroupName(), $groupName) === 0) {
                $group->addNode($template);
                return $this;
            }
        }
        $this->userTemplateGroups[] = new NodeTemplateGroup(new UxonObject([
            'group_name' => $groupName,
            'nodes' => [$template->toArray()]
        ]), true);
        return $this;
    }
    
    /**
     * Returns the prototype-specific configuration of the graph (without nodes, edges and common properties)
     * 
     * @return UxonObject
     */
    public function exportUxonConfig() : UxonObject
    {
        $uxon = new UxonObject();
        if (! empty($this->userTemplateGroups)) {
            $groups = [];
            foreach ($this->userTemplateGroups as $group) {
                $groups[] = $group->exportUxonObject()->toArray();
            }
            $uxon->setProperty('templates_for_nodes', $groups);
        }
        if ($this->edgeTemplatesUxon !== null && ! $this->edgeTemplatesUxon->isEmpty()) {
            $uxon->setProperty('templates_for_edges', $this->edgeTemplatesUxon);
        }
        return $uxon;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = new UxonObject([
            'class' => '\\' . get_class($this)
        ]);
        if (null !== $selector = $this->getSelector()) {
            $uxon->setProperty('selector', $selector->toString());
        }
        $uxon->setProperty('name', $this->getName());
        if ($this->description !== null) {
            $uxon->setProperty('description', $this->description);
        }
        // Only options differing from the defaults are exported for the editor
        $editorOptions = $this->getEditorOptions()->exportUxonObject();
        if (! $editorOptions->isEmpty()) {
            $uxon->setProperty('editor_options', $editorOptions);
        }
        // Only rules differing from the defaults are exported
        $layout = $this->getLayoutRules()->exportUxonObject();
        if (! $layout->isEmpty()) {
            $uxon->setProperty('layout', $layout);
        }
        foreach ($this->exportUxonConfig()->getPropertiesAll() as $prop => $val) {
            $uxon->setProperty($prop, $val);
        }
        // Omit empty objects as they would be exported as empty JSON arrays
        if (! $this->getAttributes()->isEmpty()) {
            $uxon->setProperty('attributes', $this->getAttributes());
        }
        $nodes = [];
        foreach ($this->getNodes() as $node) {
            $nodes[] = $node->exportUxonObject()->toArray();
        }
        $uxon->setProperty('nodes', $nodes);
        $edges = [];
        foreach ($this->getEdges() as $edge) {
            $edges[] = $edge->exportUxonObject()->toArray();
        }
        $uxon->setProperty('edges', $edges);
        if (! $this->getDiagram()->isEmpty()) {
            $uxon->setProperty('diagram', $this->getDiagram());
        }
        return $uxon;
    }
    
    /**
     * 
     * @param string $key
     * @param array $placeholders
     * @return string
     */
    protected function translate(string $key, array $placeholders = []) : string
    {
        return $this->getWorkbench()->getCoreApp()->getTranslator()->translate($key, $placeholders);
    }
}