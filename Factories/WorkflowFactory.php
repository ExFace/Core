<?php
namespace exface\Core\Factories;

use exface\Core\CommonLogic\Selectors\BehaviorSelector;
use exface\Core\CommonLogic\Selectors\WorkflowSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workflows\AbstractBehaviorGraph;
use exface\Core\CommonLogic\Workflows\AbstractCoreWorkflow;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\DataTypes\SemanticVersionDataType;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Exceptions\Workflows\NodeGraphRuntimeError;
use exface\Core\Exceptions\Workflows\WorkflowNotFoundError;
use exface\Core\Interfaces\Selectors\WorkflowSelectorInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Interfaces\Workflows\GraphEdgeInterface;
use exface\Core\Interfaces\Workflows\GraphNodeInterface;
use exface\Core\Interfaces\Workflows\NodeGraphImplementationInterface;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\Interfaces\Workflows\WorkflowInterface;
use exface\Core\Workflows\Edges\SketchEdge;
use exface\Core\Workflows\GenericWorkflow;
use exface\Core\Workflows\Nodes\SketchNode;
use exface\Core\Workflows\StateMachineBehaviorGraph;

/**
 * Creates node graphs, workflows and their nodes and edges.
 * 
 * Prototypes can be selected by their PHP class (e.g. `\exface\Core\Workflows\GenericWorkflow`) or
 * by the path to the PHP file relative to the vendor folder (e.g. `exface/core/Workflows/GenericWorkflow.php`).
 * 
 * Graphs are stored in different places depending on their prototype, so there is no universal graph selector.
 * The factory knows, how to find a graph for each kind of prototype:
 * 
 * - Graphs stored in the generic workflow storage of the core (`exface.Core.WORKFLOW`) are selected via 
 * `WorkflowSelectorInterface`: by UID or by alias with an optional version constraint. The prototype is read from 
 * the storage in this case.
 * - Graphs of behaviors (`AbstractBehaviorGraph`) are selected by the UID of the behavior (`BehaviorSelector`). The
 * behavior decides, which graph prototype to use.
 * 
 * When a graph prototype is instantiated with a selector, it loads its nodes and edges itself because
 * only the prototype knows, where they are stored.
 * 
 * @author Andrej Kabachnik
 *
 */
abstract class WorkflowFactory extends AbstractStaticFactory
{
    const OBJECT_ALIAS_WORKFLOW = 'exface.Core.WORKFLOW';
    
    /**
     * Concrete prototypes to use for empty graphs of abstract prototypes - e.g. to get their editor buttons
     */
    const EMPTY_GRAPH_PROTOTYPES = [
        AbstractCoreWorkflow::class => GenericWorkflow::class,
        AbstractBehaviorGraph::class => StateMachineBehaviorGraph::class
    ];
    
    /**
     * Creates a graph of the given prototype - loading it from its storage if a graph selector is passed
     * 
     * The graph selector is interpreted depending on the prototype (see class description). The result may be a 
     * more specific prototype defined by the storage - e.g. the prototype saved for a core workflow or the graph 
     * prototype of a behavior. Without a graph selector, an empty graph is created.
     * 
     * @param WorkbenchInterface $workbench
     * @param string $prototypeSelector
     * @param string|NULL $graphSelector
     * @return NodeGraphInterface
     */
    public static function createNodeGraph(WorkbenchInterface $workbench, string $prototypeSelector, ?string $graphSelector = null) : NodeGraphInterface
    {
        $class = static::findPrototypeClass($workbench, $prototypeSelector, NodeGraphInterface::class);
        switch (true) {
            case $graphSelector === null || $graphSelector === '':
                return static::createEmptyNodeGraph($workbench, $class);
            case is_a($class, AbstractBehaviorGraph::class, true):
                return static::createFromBehavior($workbench, $graphSelector, $class);
            case is_a($class, AbstractCoreWorkflow::class, true):
                return static::createFromStorage($workbench, $graphSelector);
        }
        return new $class($workbench, new WorkflowSelector($workbench, $graphSelector));
    }
    
    /**
     * Creates an empty graph of the given prototype class - e.g. to get its editor buttons or node library
     * 
     * Abstract prototypes cannot be instantiated: an empty graph of a suitable concrete prototype is created instead
     * (see `EMPTY_GRAPH_PROTOTYPES`).
     * 
     * @param WorkbenchInterface $workbench
     * @param string $class
     * @return NodeGraphInterface
     */
    public static function createEmptyNodeGraph(WorkbenchInterface $workbench, string $class) : NodeGraphInterface
    {
        if ((new \ReflectionClass($class))->isAbstract()) {
            foreach (static::EMPTY_GRAPH_PROTOTYPES as $abstractClass => $concreteClass) {
                if (is_a($class, $abstractClass, true)) {
                    $class = $concreteClass;
                    break;
                }
            }
        }
        return new $class($workbench);
    }
    
    /**
     * Loads the graph of a behavior - the behavior defines the graph prototype
     * 
     * @param WorkbenchInterface $workbench
     * @param string $behaviorUid
     * @param string $requiredClass
     * @throws NodeGraphRuntimeError
     * @return NodeGraphInterface
     */
    public static function createFromBehavior(WorkbenchInterface $workbench, string $behaviorUid, string $requiredClass = AbstractBehaviorGraph::class) : NodeGraphInterface
    {
        $translator = $workbench->getCoreApp()->getTranslator();
        if (! (new BehaviorSelector($workbench, $behaviorUid))->isUid()) {
            throw new NodeGraphRuntimeError(null, 'Cannot load behavior graph "' . $behaviorUid . '": expecting the UID of a behavior!');
        }
        try {
            $behavior = BehaviorFactory::createFromModel($workbench, $behaviorUid);
        } catch (\Throwable $e) {
            throw new NodeGraphRuntimeError(null, $translator->translate('WORKFLOWS.ERROR.BEHAVIOR_NOT_FOUND', ['%behavior%' => $behaviorUid]), null, $e);
        }
        if (! $behavior instanceof NodeGraphImplementationInterface) {
            throw new NodeGraphRuntimeError(null, $translator->translate('WORKFLOWS.ERROR.BEHAVIOR_WITHOUT_GRAPH', ['%behavior%' => $behavior->getName()]));
        }
        $graph = $behavior->getNodeGraph();
        if (! $graph instanceof $requiredClass) {
            throw new NodeGraphRuntimeError($graph, 'Graph of behavior "' . $behavior->getName() . '" is a ' . get_class($graph) . ', but ' . $requiredClass . ' expected!');
        }
        return $graph;
    }
    
    /**
     * Loads a graph from the generic workflow storage of the core - the prototype is read from the storage too
     * 
     * @param WorkbenchInterface $workbench
     * @param string|WorkflowSelectorInterface $selectorOrString
     * @throws WorkflowNotFoundError
     * @return NodeGraphInterface
     */
    public static function createFromStorage(WorkbenchInterface $workbench, $selectorOrString) : NodeGraphInterface
    {
        $selector = $selectorOrString instanceof WorkflowSelectorInterface ? $selectorOrString : new WorkflowSelector($workbench, $selectorOrString);
        $row = static::findWorkflowRow($workbench, $selector);
        $class = static::findPrototypeClass($workbench, $row['PROTOTYPE_PATH'], NodeGraphInterface::class);
        // Use the UID to make sure, exactly the found version is loaded
        return new $class($workbench, new WorkflowSelector($workbench, $row['UID']));
    }
    
    /**
     * Loads a workflow from the generic workflow storage of the core
     * 
     * @param WorkbenchInterface $workbench
     * @param string|WorkflowSelectorInterface $selectorOrString
     * @throws WorkflowNotFoundError
     * @return WorkflowInterface
     */
    public static function createWorkflow(WorkbenchInterface $workbench, $selectorOrString) : WorkflowInterface
    {
        $graph = static::createFromStorage($workbench, $selectorOrString);
        if (! $graph instanceof WorkflowInterface) {
            throw new NodeGraphRuntimeError($graph, 'Node graph "' . $graph->getAliasWithNamespaceAndVersion() . '" is not a workflow!');
        }
        return $graph;
    }
    
    /**
     * Creates an empty graph of the given prototype - e.g. to create a new workflow
     * 
     * @param WorkbenchInterface $workbench
     * @param string $prototypeSelector
     * @return NodeGraphInterface
     */
    public static function createWorkflowFromPrototype(WorkbenchInterface $workbench, string $prototypeSelector = GenericWorkflow::class) : NodeGraphInterface
    {
        return static::createNodeGraph($workbench, $prototypeSelector);
    }
    
    /**
     * Creates a graph from its UXON model (e.g. sent by the NodeEditor) without loading anything from the storage
     * 
     * The prototype is taken from the `class` property of the UXON. If it is not set, the default prototype
     * will be used.
     * 
     * @param WorkbenchInterface $workbench
     * @param UxonObject $uxon
     * @param string $defaultPrototype
     * @return NodeGraphInterface
     */
    public static function createNodeGraphFromUxon(WorkbenchInterface $workbench, UxonObject $uxon, string $defaultPrototype = GenericWorkflow::class) : NodeGraphInterface
    {
        $class = static::findPrototypeClass($workbench, $uxon->getProperty('class') ?: $defaultPrototype, NodeGraphInterface::class);
        $graph = new $class($workbench);
        $graph->update($uxon);
        return $graph;
    }
    
    /**
     * Creates a node for the given graph from its UXON - using the prototype from the `class` property
     * 
     * @param NodeGraphInterface $graph
     * @param UxonObject $uxon
     * @param string $defaultPrototype
     * @return GraphNodeInterface
     */
    public static function createNodeFromUxon(NodeGraphInterface $graph, UxonObject $uxon, string $defaultPrototype = SketchNode::class) : GraphNodeInterface
    {
        $class = static::findPrototypeClass($graph->getWorkbench(), $uxon->getProperty('class') ?: $defaultPrototype, GraphNodeInterface::class);
        return new $class($graph, $uxon);
    }
    
    /**
     * Creates an edge for the given graph from its UXON - using the prototype from the `class` property
     * 
     * @param NodeGraphInterface $graph
     * @param UxonObject $uxon
     * @param string $defaultPrototype
     * @return GraphEdgeInterface
     */
    public static function createEdgeFromUxon(NodeGraphInterface $graph, UxonObject $uxon, string $defaultPrototype = SketchEdge::class) : GraphEdgeInterface
    {
        $class = static::findPrototypeClass($graph->getWorkbench(), $uxon->getProperty('class') ?: $defaultPrototype, GraphEdgeInterface::class);
        return new $class($graph, $uxon);
    }
    
    /**
     * Returns the qualified PHP class for a prototype selector (class name or vendor-relative file path)
     * 
     * @param WorkbenchInterface $workbench
     * @param string $selector
     * @param string $requiredInterface
     * @throws NodeGraphRuntimeError
     * @return string
     */
    public static function findPrototypeClass(WorkbenchInterface $workbench, string $selector, string $requiredInterface) : string
    {
        $selector = trim($selector);
        try {
            if (StringDataType::endsWith($selector, '.php', false)) {
                $class = PhpFilePathDataType::findClassInVendorFile($workbench, $selector);
            } else {
                $class = '\\' . ltrim($selector, '\\');
            }
        } catch (\Throwable $e) {
            throw new NodeGraphRuntimeError(null, 'Cannot find node graph prototype "' . $selector . '": ' . $e->getMessage(), null, $e);
        }
        if (! class_exists($class)) {
            throw new NodeGraphRuntimeError(null, 'Cannot find node graph prototype "' . $selector . '": class ' . $class . ' not found!');
        }
        if (! is_a($class, $requiredInterface, true)) {
            throw new NodeGraphRuntimeError(null, 'Invalid node graph prototype "' . $selector . '": ' . $class . ' does not implement ' . $requiredInterface . '!');
        }
        return $class;
    }
    
    /**
     * Returns the path to the PHP file of a prototype relative to the vendor folder - e.g. `exface/core/Workflows/GenericWorkflow.php`
     * 
     * The first two folders are the composer package name and are therefore lowercased.
     * 
     * @param string $class
     * @return string
     */
    public static function getPrototypePath(string $class) : string
    {
        $parts = explode('/', PhpFilePathDataType::findFileOfClass(ltrim($class, '\\')));
        for ($i = 0; $i < 2 && $i < count($parts) - 1; $i++) {
            $parts[$i] = mb_strtolower($parts[$i]);
        }
        return implode('/', $parts);
    }
    
    /**
     * Reads the storage record of a workflow from the generic workflow storage
     * 
     * If the selector is an alias without exact version, the best matching version is picked: the
     * latest version if there is no version constraint at all.
     * 
     * @param WorkbenchInterface $workbench
     * @param WorkflowSelectorInterface $selector
     * @param string[] $columns
     * @throws WorkflowNotFoundError
     * @return array
     */
    public static function findWorkflowRow(WorkbenchInterface $workbench, WorkflowSelectorInterface $selector, array $columns = []) : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($workbench, self::OBJECT_ALIAS_WORKFLOW);
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(array_unique(array_merge(['VERSION', 'PROTOTYPE_PATH', 'ALIAS_WITH_NS'], $columns)));
        if ($selector->isUid()) {
            $ds->getFilters()->addConditionFromString('UID', $selector->toString(), ComparatorDataType::EQUALS);
        } else {
            $ds->getFilters()->addConditionFromString('ALIAS_WITH_NS', $selector->getAliasWithNamespace(), ComparatorDataType::EQUALS);
        }
        $ds->dataRead();
        
        if ($ds->isEmpty()) {
            throw new WorkflowNotFoundError($selector, 'Workflow "' . $selector->toString() . '" not found!');
        }
        if ($selector->isUid()) {
            return $ds->getRow(0);
        }
        
        $versions = $ds->getColumns()->get('VERSION')->getValues(false);
        $constraint = $selector->getVersion();
        $rowIdx = array_search($constraint, $versions, true);
        if ($rowIdx === false) {
            try {
                $bestVersion = SemanticVersionDataType::findVersionBest($constraint, $versions);
            } catch (\Throwable $e) {
                throw new WorkflowNotFoundError($selector, 'Invalid version constraint in workflow selector "' . $selector->toString() . '": ' . $e->getMessage(), null, $e);
            }
            $rowIdx = $bestVersion === null ? false : array_search($bestVersion, $versions, true);
        }
        if ($rowIdx === false) {
            throw new WorkflowNotFoundError($selector, 'No version of workflow "' . $selector->getAliasWithNamespace() . '" matches "' . $constraint . '"!');
        }
        return $ds->getRow($rowIdx);
    }
}
