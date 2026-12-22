<?php
namespace exface\Core\Widgets;

use exface\Core\Actions\ShowDialog;
use exface\Core\Actions\ShowObjectEditDialog;
use exface\Core\CommonLogic\Selectors\WorkflowSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\WidgetVisibilityDataType;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Interfaces\Actions\iPrefillWidget;
use exface\Core\Exceptions\Widgets\WidgetConfigurationError;
use exface\Core\Factories\WorkflowFactory;
use exface\Core\Interfaces\Widgets\iContainOtherWidgets;
use exface\Core\Interfaces\Widgets\iFillEntireContainer;
use exface\Core\Interfaces\Workflows\NodeGraphInterface;
use exface\Core\CommonLogic\Workflows\AbstractCoreWorkflow;
use exface\Core\Workflows\GenericWorkflow;

/**
 * Interactive editor for node graphs and workflows: drag nodes from a library, connect their ports, group them, etc.
 * 
 * The NodeEditor shows a flow chart of a node graph and allows to edit it. All changes are kept in the
 * editor until the user explicitly saves the graph as a whole. Nodes and edges are edited in popup
 * dialogs provided by the graph prototype. The editor talks to the server via its own API, that is
 * shared by all UI facades. Saving, loading and rendering nodes is handled by the graph prototype.
 * 
 * Which graph to show is controlled by
 * 
 * - `graph_prototype` - the type of graph. Defaults to the `GenericWorkflow` from the core workflow storage.
 * - `attribute_alias` - an attribute containing the selector of the graph (e.g. the `UID` of an
 * `exface.Core.WORKFLOW`). The editor will get the selector from its prefill data.
 * - `graph` - a fixed selector of the graph to show (if not bound to an attribute).
 * 
 * Disable the editor to show the graph read-only. It will still be interactive (zoom, select, 
 * show details), but cannot change anything.
 * 
 * ## Editing nodes and edges
 * 
 * Double-click a node or a connection (or use the edit button) to open its editor dialog. The dialogs 
 * are provided by the graph prototype - for the core workflow storage these are the default editors of
 * `exface.Core.WORKFLOW_NODE` and `exface.Core.WORKFLOW_EDGE`. Pressing "Save" or "Apply" in these dialogs
 * only passes the changes to the editor - nothing is saved until the graph is saved via the save button
 * of the editor.
 * 
 * The editor needs a facade, that supports it. Currently this is the jEasyUI facade.
 * 
 * ## Examples
 * 
 * ### Edit a workflow from the core workflow storage
 * 
 * ```json
 * {
 *     "widget_type": "NodeEditor",
 *     "object_alias": "exface.Core.WORKFLOW",
 *     "attribute_alias": "UID",
 *     "graph_prototype": "exface/core/CommonLogic/Workflows/AbstractCoreWorkflow.php"
 * }
 *  
 * ```
 * 
 * ### Show a fixed workflow read-only
 * 
 * ```json
 * {
 *     "widget_type": "NodeEditor",
 *     "graph": "my.App.TicketProcessing",
 *     "disabled": true
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 *
 */
class NodeEditor extends Value implements iFillEntireContainer
{
    const EDIT_GRAPH = 'graph';
    
    const EDIT_NODE = 'node';
    
    const EDIT_EDGE = 'edge';
    
    private ?string $graphPrototype = null;
    
    private ?string $graphSelector = null;
    
    private ?NodeGraphInterface $emptyGraph = null;
    
    /**
     * @var Button[]|NULL[]|NULL
     */
    private ?array $editButtons = null;
    
    /**
     * Returns the buttons to open editor dialogs for nodes, edges and the graph itself - indexed by `EDIT_xxx` constants
     * 
     * The buttons are taken from the graph prototype (e.g. `getButtonToEditNode()`) and modified for use in
     * the editor: 
     * 
     * - their dialogs are prefilled only with the data from the editor - never refreshed from the data source,
     * so the user sees unsaved changes
     * - instead of saving data, the dialogs send it back to the editor via `SendToWidget` action
     * 
     * Elements without editor dialog are not included. The buttons are not visible - the editor triggers them
     * itself. They are children of the editor, so their lazy dialogs can be found on the page.
     * 
     * @return Button[]
     */
    public function getEditButtons() : array
    {
        if ($this->editButtons === null) {
            $this->editButtons = [];
            $prototype = $this->getNodeGraphPrototype();
            $uxons = [
                self::EDIT_NODE => $prototype->getButtonToEditNode(),
                self::EDIT_EDGE => $prototype->getButtonToEditEdge(),
                self::EDIT_GRAPH => $prototype->getButtonToEditGraph()
            ];
            foreach ($uxons as $kind => $uxon) {
                if ($uxon === null) {
                    continue;
                }
                $button = WidgetFactory::createFromUxonInParent($this, $uxon, 'Button');
                $button->setHidden(true);
                // The editor provides the input data - otherwise the button would look for it in the parents
                $button->setInputWidget($this);
                $this->prepareEditButton($button);
                $this->editButtons[$kind] = $button;
            }
        }
        return $this->editButtons;
    }
    
    /**
     * Returns the editor button for the given type of element (`node`, `edge` or `graph`) or NULL if not editable
     * 
     * @param string $kind
     * @return Button|NULL
     */
    public function getEditButton(string $kind) : ?Button
    {
        return $this->getEditButtons()[$kind] ?? null;
    }
    
    /**
     * Makes the dialog of an editor button send its data back to this widget instead of saving it
     * 
     * @param Button $button
     * @throws WidgetConfigurationError
     * @return Button
     */
    protected function prepareEditButton(Button $button) : Button
    {
        $action = $button->getAction();
        if ($action instanceof iPrefillWidget) {
            // Never refresh the prefill data from the data source as it would overwrite unsaved changes
            $action->setPrefillDataRefresh(iPrefillWidget::REFRESH_NEVER);
        }
        $sendUxon = new UxonObject([
            'alias' => 'exface.Core.SendToWidget',
            'target_widget_id' => $this->getId()
        ]);
        switch (true) {
            case $action instanceof ShowObjectEditDialog:
                $action->setSaveAction($sendUxon);
                break;
            case $action instanceof ShowDialog:
                $action->setDialogButtons(new UxonObject([
                    [
                        'caption' => $this->getWorkbench()->getCoreApp()->getTranslator()->translate('WIDGET.NODEEDITOR.APPLY'),
                        'visibility' => WidgetVisibilityDataType::PROMOTED,
                        'align' => EXF_ALIGN_OPPOSITE,
                        'action' => $sendUxon->toArray()
                    ]
                ]));
                break;
            default:
                throw new WidgetConfigurationError($this, 'Cannot use action "' . $action->getAliasWithNamespace() . '" as editor in NodeEditor "' . $this->getId() . '": only dialog actions are supported!');
        }
        return $button;
    }
    
    /**
     * The edit buttons are children of the editor - this way their lazy dialogs can be found on the page
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\AbstractWidget::getChildren()
     */
    public function getChildren() : \Iterator
    {
        yield from parent::getChildren();
        foreach ($this->getEditButtons() as $button) {
            yield $button;
        }
    }
    
    /**
     * Returns the selector of the graph prototype - a vendor-relative file path or a PHP class
     * 
     * @return string
     */
    public function getGraphPrototype() : string
    {
        return $this->graphPrototype ?? WorkflowFactory::getPrototypePath(GenericWorkflow::class);
    }
    
    /**
     * The type of graph to edit - path to the PHP file of the graph prototype or its class.
     * 
     * For graphs from the core workflow storage, the editor will use the prototype saved with each
     * graph as long as it is the same as this one or extends from it. Thus, use the `AbstractCoreWorkflow`
     * to edit any graphs from the core storage. If the prototype is abstract, empty graphs (e.g. to
     * get the node library or the editor buttons) are created from the `GenericWorkflow`.
     * 
     * @uxon-property graph_prototype
     * @uxon-type metamodel:exface.Core.WORKFLOW_PROTOTYPE:PATHNAME_RELATIVE
     * @uxon-default exface/core/Workflows/GenericWorkflow.php
     * 
     * @param string $value
     * @return NodeEditor
     */
    public function setGraphPrototype(string $value) : NodeEditor
    {
        $this->graphPrototype = $value;
        $this->emptyGraph = null;
        return $this;
    }
    
    /**
     * Returns the qualified PHP class of the graph prototype
     * 
     * @return string
     */
    public function getGraphPrototypeClass() : string
    {
        return WorkflowFactory::findPrototypeClass($this->getWorkbench(), $this->getGraphPrototype(), NodeGraphInterface::class);
    }
    
    /**
     * Returns the selector of a fixed graph or NULL if the graph is taken from the data
     * 
     * @return string|NULL
     */
    public function getGraph() : ?string
    {
        return $this->graphSelector;
    }
    
    /**
     * Selector of a fixed graph to show - e.g. the alias of a workflow like `my.App.TicketProcessing`.
     * 
     * Leave this empty if the graph is selected via `attribute_alias` from the prefill data. If a fixed
     * graph is set, the editor will refuse to load or save any other graph.
     * 
     * @uxon-property graph
     * @uxon-type metamodel:exface.Core.WORKFLOW:ALIAS_WITH_NS
     * 
     * @param string $selector
     * @return NodeEditor
     */
    public function setGraph(string $selector) : NodeEditor
    {
        $this->graphSelector = $selector;
        return $this;
    }
    
    /**
     * Returns TRUE if the editor must not change anything
     * 
     * @return bool
     */
    public function isReadOnly() : bool
    {
        return $this->isDisabled() === true;
    }
    
    /**
     * Loads the graph with the given selector or the fixed graph of the widget
     * 
     * Graphs from the core workflow storage are loaded with the prototype saved in the storage.
     * 
     * @param string|NULL $selector
     * @return NodeGraphInterface
     */
    public function loadNodeGraph(?string $selector = null) : NodeGraphInterface
    {
        $fixed = $this->getGraph();
        $selector = ($selector === null || $selector === '') ? $fixed : $selector;
        if ($selector === null || $selector === '') {
            return $this->createNodeGraphEmpty();
        }
        $class = $this->getGraphPrototypeClass();
        if (is_a($class, AbstractCoreWorkflow::class, true)) {
            // Check the stored prototype before instantiating anything
            $row = WorkflowFactory::findWorkflowRow($this->getWorkbench(), new WorkflowSelector($this->getWorkbench(), $selector));
            $this->checkGraphAllowed($row['UID']);
            $storedClass = WorkflowFactory::findPrototypeClass($this->getWorkbench(), $row['PROTOTYPE_PATH'], NodeGraphInterface::class);
            $this->checkPrototypeAllowed($storedClass);
            return WorkflowFactory::createNodeGraph($this->getWorkbench(), $storedClass, $row['UID']);
        }
        if ($fixed !== null && $selector !== $fixed) {
            throw new WidgetConfigurationError($this, 'NodeEditor "' . $this->getId() . '" can only show the graph "' . $fixed . '"!');
        }
        // The storage may define a more specific prototype (e.g. the graph of a behavior), so check the result
        $graph = WorkflowFactory::createNodeGraph($this->getWorkbench(), $class, $selector);
        $this->checkPrototypeAllowed(get_class($graph));
        return $graph;
    }
    
    /**
     * Instantiates a graph from the UXON model of the editor - e.g. to save it or to render parts of it
     * 
     * The `class` of the UXON must be the prototype of this widget or extend from it. If the widget
     * shows a fixed graph from the core workflow storage, the UXON must belong to that graph (or be a new one).
     * 
     * @param UxonObject $uxon
     * @return NodeGraphInterface
     */
    public function createNodeGraphFromUxon(UxonObject $uxon) : NodeGraphInterface
    {
        // Check the prototype before instantiating anything from the (untrusted) request data
        $class = WorkflowFactory::findPrototypeClass($this->getWorkbench(), $uxon->getProperty('class') ?: $this->getGraphPrototypeClass(), NodeGraphInterface::class);
        $this->checkPrototypeAllowed($class);
        $attrs = $uxon->getProperty('attributes');
        $uid = $attrs instanceof UxonObject ? $attrs->getProperty('UID') : null;
        if ($uid !== null && $uid !== '') {
            $this->checkGraphAllowed($uid);
        }
        return WorkflowFactory::createNodeGraphFromUxon($this->getWorkbench(), $uxon, $class);
    }
    
    /**
     * Makes sure, a widget with a fixed graph from the core workflow storage only works with that graph
     * 
     * @param string $graphUid
     * @throws WidgetConfigurationError
     * @return void
     */
    protected function checkGraphAllowed(string $graphUid) : void
    {
        $fixed = $this->getGraph();
        if ($fixed === null || ! is_a($this->getGraphPrototypeClass(), AbstractCoreWorkflow::class, true)) {
            return;
        }
        $fixedUid = WorkflowFactory::findWorkflowRow($this->getWorkbench(), new WorkflowSelector($this->getWorkbench(), $fixed))['UID'];
        if (strcasecmp($fixedUid, $graphUid) !== 0) {
            throw new WidgetConfigurationError($this, 'NodeEditor "' . $this->getId() . '" can only work with the graph "' . $fixed . '"!');
        }
        return;
    }
    
    /**
     * Creates a new empty graph of the prototype of this widget
     * 
     * Abstract prototypes (e.g. the base class of a storage) create an empty graph of a suitable concrete prototype.
     * 
     * @return NodeGraphInterface
     */
    public function createNodeGraphEmpty() : NodeGraphInterface
    {
        return WorkflowFactory::createEmptyNodeGraph($this->getWorkbench(), $this->getGraphPrototypeClass());
    }
    
    /**
     * Returns an empty instance of the graph prototype - e.g. to get its buttons or node library
     * 
     * @return NodeGraphInterface
     */
    public function getNodeGraphPrototype() : NodeGraphInterface
    {
        if ($this->emptyGraph === null) {
            $this->emptyGraph = $this->createNodeGraphEmpty();
        }
        return $this->emptyGraph;
    }
    
    /**
     * Makes sure, the editor only works with graphs of its prototype (or prototypes derived from it)
     * 
     * @param string $class
     * @throws WidgetConfigurationError
     * @return void
     */
    protected function checkPrototypeAllowed(string $class) : void
    {
        $allowed = $this->getGraphPrototypeClass();
        if (! is_a($class, $allowed, true)) {
            throw new WidgetConfigurationError($this, 'Cannot use node graph prototype "' . $class . '" in NodeEditor "' . $this->getId() . '": only ' . $allowed . ' or prototypes extending it are allowed!');
        }
        return;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Widgets\iFillEntireContainer::getAlternativeContainerForOrphanedSiblings()
     */
    public function getAlternativeContainerForOrphanedSiblings() : ?iContainOtherWidgets
    {
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Widgets\Value::exportUxonObject()
     */
    public function exportUxonObject()
    {
        $uxon = parent::exportUxonObject();
        if ($this->graphPrototype !== null) {
            $uxon->setProperty('graph_prototype', $this->graphPrototype);
        }
        if ($this->graphSelector !== null) {
            $uxon->setProperty('graph', $this->graphSelector);
        }
        return $uxon;
    }
}
